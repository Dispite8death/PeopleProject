"""Fake Win32 API: проверка bounded I/O/cleanup на Linux, не замена Windows smoke."""

import ctypes
import sys
import unittest
from types import SimpleNamespace
from unittest.mock import patch

from windows_pipe_api import NativePipeApi


class Function:
    def __init__(self, callback): self.callback = callback
    def __call__(self, *args): return self.callback(*args)


class Kernel:
    def __init__(self):
        self.closed, self.cancelled, self.opens, self.waits = [], [], [], []
        self.wait_results, self.pending, self.event, self.file = [], False, 37, 77
        names = ["WaitNamedPipeW", "CreateFileW", "CloseHandle", "GetNamedPipeServerProcessId",
                 "OpenProcess", "QueryFullProcessImageNameW", "GetProcessTimes", "CreateEventW",
                 "ReadFile", "WriteFile", "WaitForSingleObject", "CancelIoEx", "GetOverlappedResult"]
        for name in names:
            setattr(self, name, Function(getattr(self, "do_" + name)))

    def do_WaitNamedPipeW(self, path, milliseconds):
        self.waits.append(milliseconds)
        return True
    def do_CreateFileW(self, *args):
        self.opens.append(args)
        return self.file
    def do_CloseHandle(self, handle):
        self.closed.append(handle)
        return True
    def do_GetNamedPipeServerProcessId(self, handle, pid):
        pid._obj.value = 123
        return True
    def do_OpenProcess(self, access, inherit, pid): return 88
    def do_QueryFullProcessImageNameW(self, process, flags, buffer, length):
        buffer.value = r"C:\App\Codex.exe"
        length._obj.value = len(buffer.value)
        return True
    def do_GetProcessTimes(self, process, created, *others):
        created._obj.dwLowDateTime = 7
        created._obj.dwHighDateTime = 2
        return True
    def do_CreateEventW(self, *args): return self.event
    def do_ReadFile(self, handle, buffer, size, count, overlap):
        ctypes.memmove(buffer, b"abc", min(size, 3))
        self.transfer_count = min(size, 3)
        return not self.pending
    def do_WriteFile(self, handle, buffer, size, count, overlap):
        self.transfer_count = min(size, 2)
        return not self.pending
    def do_WaitForSingleObject(self, event, milliseconds):
        return self.wait_results.pop(0) if self.wait_results else 258
    def do_CancelIoEx(self, handle, overlap):
        self.cancelled.append(handle)
        return True
    def do_GetOverlappedResult(self, handle, overlap, count, wait):
        count._obj.value = self.transfer_count
        return True


class NativePipeApiTests(unittest.TestCase):
    def setUp(self):
        NativePipeApi._pending = []
        self.kernel = Kernel()
        self.api = NativePipeApi(self.kernel)

    def tearDown(self): NativePipeApi._pending = []

    def test_bindings_have_explicit_pointer_sized_handle_types(self):
        self.assertTrue(self.kernel.CreateFileW.argtypes)
        self.assertIs(self.kernel.CreateFileW.restype, ctypes.wintypes.HANDLE)
        self.assertTrue(self.kernel.GetNamedPipeServerProcessId.argtypes)

    def test_open_uses_bounded_wait_overlapped_anonymous_qos_and_no_create_instance(self):
        self.assertEqual(self.api.open_pipe("SYNTHETIC_PIPE", 1.25), 77)
        self.assertEqual(self.kernel.waits, [1250])
        arguments = self.kernel.opens[0]
        self.assertEqual(arguments[1] & 0x4, 0)
        self.assertEqual(arguments[4], 3)
        self.assertTrue(arguments[5] & 0x40000000)
        self.assertTrue(arguments[5] & 0x00100000)

    def test_timeout_cannot_be_infinite_zero_nan_boolean_or_remote_value(self):
        for value in (0, -1, 31, float("nan"), True, None, "30"):
            with self.subTest(value=value), self.assertRaisesRegex(OSError, "invalid_windows_pipe_timeout"):
                self.api._milliseconds(value)

    def test_sync_partial_write_and_read_count_are_honoured(self):
        self.assertEqual(self.api.write(77, b"abcde", 1), 2)
        self.assertEqual(self.api.read(77, 5, 1), b"abc")
        self.assertEqual(self.kernel.closed, [37, 37])

    def test_pending_read_waits_then_collects_result_without_reissuing_read(self):
        self.kernel.pending, self.kernel.wait_results = True, [0]
        with patch("ctypes.get_last_error", return_value=997, create=True):
            self.assertEqual(self.api.read(77, 5, 1), b"abc")
        self.assertEqual(self.kernel.cancelled, [])
        self.assertEqual(self.kernel.closed, [37])

    def test_timeout_cancels_target_io_and_closes_completed_event(self):
        self.kernel.pending, self.kernel.wait_results = True, [258, 0]
        with patch("ctypes.get_last_error", return_value=997, create=True):
            with self.assertRaisesRegex(OSError, "windows_pipe_timeout"):
                self.api.read(77, 5, 1)
        self.assertEqual(self.kernel.cancelled, [77])
        self.assertEqual(self.kernel.closed, [37])
        self.assertEqual(NativePipeApi._pending, [])

    def test_unfinished_cancel_keeps_kernel_buffers_and_blocks_further_io(self):
        self.kernel.pending, self.kernel.wait_results = True, [258, 258]
        with patch("ctypes.get_last_error", return_value=997, create=True):
            with self.assertRaisesRegex(OSError, "windows_pipe_timeout"):
                self.api.read(77, 5, 1)
        self.assertEqual(len(NativePipeApi._pending), 1)
        self.assertEqual(self.kernel.closed, [])
        with self.assertRaisesRegex(OSError, "windows_pipe_cancel_pending"):
            self.api.open_pipe("SYNTHETIC_PIPE", 1)
        self.assertEqual(self.kernel.opens, [])
        self.kernel.wait_results = [0]
        self.assertEqual(self.api.open_pipe("SYNTHETIC_PIPE", 1), 77)
        self.assertEqual(self.kernel.closed, [37])
        self.assertEqual(NativePipeApi._pending, [])

    def test_broken_pipe_eof_does_not_expose_native_error(self):
        self.kernel.pending = True
        with patch("ctypes.get_last_error", return_value=109, create=True):
            self.assertEqual(self.api.read(77, 5, 1), b"")
        self.assertEqual(self.kernel.closed, [37])

    def test_peer_contains_real_server_pid_time_executable_and_token_sid(self):
        module = SimpleNamespace(process_user_sid=lambda handle: "S-1-synthetic",
                                 current_user_sid=lambda: "S-1-synthetic")
        with patch.dict(sys.modules, {"windows_security": module}):
            peer = self.api.peer(77)
            self.assertEqual(self.api.current_sid(), "S-1-synthetic")
        self.assertEqual(peer, {"pid": 123, "created": 7 | 2 << 32,
                                "sid": "S-1-synthetic", "exePath": r"C:\App\Codex.exe"})
        self.assertEqual(self.kernel.closed, [88])

    def test_invalid_file_handle_fails_without_creating_server_or_process(self):
        self.kernel.file = ctypes.c_void_p(-1).value
        with self.assertRaisesRegex(OSError, "windows_pipe_open_failed"):
            self.api.open_pipe("SYNTHETIC_PIPE", 1)


if __name__ == "__main__": unittest.main()
