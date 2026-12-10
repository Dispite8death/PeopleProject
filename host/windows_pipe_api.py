"""Win32 ctypes backend для overlapped named-pipe I/O; ленивый импорт безопасен на Linux."""

import ctypes
import os
from ctypes import wintypes as w


class Overlapped(ctypes.Structure):
    _fields_ = [("Internal", ctypes.c_size_t), ("InternalHigh", ctypes.c_size_t),
                ("Offset", w.DWORD), ("OffsetHigh", w.DWORD), ("hEvent", w.HANDLE)]


class NativePipeApi:
    """Без Node/pywin32. Никакого доступа к истории приложения или запуска его процессов."""

    _pending = []

    def __init__(self, kernel=None):
        if kernel is None:
            if os.name != "nt":
                raise OSError("windows_pipe_unavailable")
            kernel = ctypes.WinDLL("kernel32", use_last_error=True)
        self.kernel = kernel
        self._bind()

    def _bind(self):
        """Явные размеры HANDLE/ULONG_PTR позволяют работать на 64-битной Windows без усечения."""
        signatures = {
            "WaitNamedPipeW": ([w.LPCWSTR, w.DWORD], w.BOOL),
            "CreateFileW": ([w.LPCWSTR, w.DWORD, w.DWORD, w.LPVOID, w.DWORD, w.DWORD, w.HANDLE], w.HANDLE),
            "CloseHandle": ([w.HANDLE], w.BOOL),
            "GetNamedPipeServerProcessId": ([w.HANDLE, ctypes.POINTER(w.ULONG)], w.BOOL),
            "OpenProcess": ([w.DWORD, w.BOOL, w.DWORD], w.HANDLE),
            "QueryFullProcessImageNameW": ([w.HANDLE, w.DWORD, w.LPWSTR, ctypes.POINTER(w.DWORD)], w.BOOL),
            "GetProcessTimes": ([w.HANDLE] + [ctypes.POINTER(w.FILETIME)] * 4, w.BOOL),
            "CreateEventW": ([w.LPVOID, w.BOOL, w.BOOL, w.LPCWSTR], w.HANDLE),
            "ReadFile": ([w.HANDLE, w.LPVOID, w.DWORD, ctypes.POINTER(w.DWORD), ctypes.POINTER(Overlapped)], w.BOOL),
            "WriteFile": ([w.HANDLE, w.LPCVOID, w.DWORD, ctypes.POINTER(w.DWORD), ctypes.POINTER(Overlapped)], w.BOOL),
            "WaitForSingleObject": ([w.HANDLE, w.DWORD], w.DWORD),
            "CancelIoEx": ([w.HANDLE, ctypes.POINTER(Overlapped)], w.BOOL),
            "GetOverlappedResult": ([w.HANDLE, ctypes.POINTER(Overlapped), ctypes.POINTER(w.DWORD), w.BOOL], w.BOOL),
        }
        for name, (arguments, result) in signatures.items():
            function = getattr(self.kernel, name)
            function.argtypes, function.restype = arguments, result

    @staticmethod
    def _milliseconds(timeout):
        """Ни одна native wait не получает INFINITE или значение из удалённой команды."""
        if type(timeout) not in (int, float) or not 0 < timeout <= 30:
            raise OSError("invalid_windows_pipe_timeout")
        return max(1, int(timeout * 1000))

    def open_pipe(self, path, timeout):
        """Открывает только уже существующий endpoint; overlapped позволяет ограничить I/O."""
        self._reap_pending()
        if self._pending:
            raise OSError("windows_pipe_cancel_pending")
        if not self.kernel.WaitNamedPipeW(path, self._milliseconds(timeout)):
            raise OSError("windows_pipe_unavailable")
        # Только data/attributes/read-control; не FILE_CREATE_PIPE_INSTANCE (0x4).
        access = 0x1 | 0x2 | 0x80 | 0x100 | 0x20000 | 0x100000
        handle = self.kernel.CreateFileW(path, access, 0, None, 3, 0x40000000 | 0x00100000, None)
        if handle in (None, 0, ctypes.c_void_p(-1).value):
            raise OSError("windows_pipe_open_failed")
        return handle

    def close(self, handle):
        """Закрывает только наш handle; приложение Codex и его pipe server не останавливает."""
        if handle not in (None, 0, ctypes.c_void_p(-1).value):
            self.kernel.CloseHandle(handle)

    @staticmethod
    def current_sid():
        """SID берёт из настоящего process token через общий security adapter."""
        from windows_security import current_user_sid
        return current_user_sid()

    def peer(self, handle):
        """Читает PID, creation FILETIME, SID и путь executable реального сервера handle."""
        pid = w.ULONG()
        if not self.kernel.GetNamedPipeServerProcessId(handle, ctypes.byref(pid)):
            raise OSError("windows_pipe_peer_unavailable")
        process = self.kernel.OpenProcess(0x1000, False, pid.value)
        if not process:
            raise OSError("windows_pipe_process_unavailable")
        try:
            from windows_security import process_user_sid
            times = [w.FILETIME() for _ in range(4)]
            if not self.kernel.GetProcessTimes(process, *(ctypes.byref(value) for value in times)):
                raise OSError("windows_pipe_process_time_failed")
            path, length = ctypes.create_unicode_buffer(32768), w.DWORD(32768)
            if not self.kernel.QueryFullProcessImageNameW(process, 0, path, ctypes.byref(length)):
                raise OSError("windows_pipe_process_path_failed")
            return {"pid": pid.value, "created": times[0].dwLowDateTime | times[0].dwHighDateTime << 32,
                    "sid": process_user_sid(process), "exePath": path.value}
        finally:
            self.close(process)

    def read(self, handle, size, timeout):
        """Overlapped read: возвращает не более size байтов; EOF — пустая строка bytes."""
        buffer = ctypes.create_string_buffer(size)
        count = self._transfer(handle, buffer, size, False, timeout)
        return buffer.raw[:count]

    def write(self, handle, data, timeout):
        """Overlapped write возвращает число реально записанных байтов без повторной отправки."""
        buffer = ctypes.create_string_buffer(data)
        return self._transfer(handle, buffer, len(data), True, timeout)

    def _transfer(self, handle, buffer, size, writing, timeout):
        """Ждёт bounded event; при отмене не освобождает ещё используемую kernel память."""
        event = self.kernel.CreateEventW(None, True, False, None)
        if not event:
            raise OSError("windows_pipe_event_failed")
        overlap, count = Overlapped(hEvent=event), w.DWORD()
        retained = False
        try:
            function = self.kernel.WriteFile if writing else self.kernel.ReadFile
            if not function(handle, buffer, size, None, ctypes.byref(overlap)):
                error = ctypes.get_last_error()
                if error in (109, 232) and not writing:
                    return 0
                if error != 997:
                    raise OSError("windows_pipe_io_failed")
                if self.kernel.WaitForSingleObject(event, self._milliseconds(timeout)) != 0:
                    self.kernel.CancelIoEx(handle, ctypes.byref(overlap))
                    if self.kernel.WaitForSingleObject(event, 1000) != 0:
                        self._pending.append((self.kernel, event, overlap, buffer))
                        retained = True
                    raise OSError("windows_pipe_timeout")
            if not self.kernel.GetOverlappedResult(handle, ctypes.byref(overlap), ctypes.byref(count), False):
                if ctypes.get_last_error() in (109, 232) and not writing:
                    return 0
                raise OSError("windows_pipe_io_failed")
            if count.value > size:
                raise OSError("windows_pipe_io_failed")
            return count.value
        finally:
            if not retained:
                self.close(event)

    @classmethod
    def _reap_pending(cls):
        """CancelIoEx не обещает завершение: максимум один pending buffer, новые I/O fail-closed.

        Сохраняем ссылки до сигнала, чтобы kernel не обращался к освобождённой памяти.
        Ожидания нет. Живые записи/автоматические повторы здесь не выполняются.
        """
        waiting = []
        for kernel, event, overlap, buffer in cls._pending:
            if kernel.WaitForSingleObject(event, 0) == 0:
                kernel.CloseHandle(event)
            else:
                waiting.append((kernel, event, overlap, buffer))
        cls._pending = waiting
