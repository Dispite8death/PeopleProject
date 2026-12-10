"""Локальный Windows named pipe: точный bootstrap endpoint и проверка реального server process."""

import hashlib
import ntpath
import re
import time
from pathlib import Path


PIPE = re.compile(r"\\\\\.\\pipe\\codex-app-tools-[0-9a-fA-F]{8}(?:-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}\Z")
MAX_IO = 8 * 1024 * 1024 + 4


def validate_endpoint(path):
    """Разрешает только локальный штатный UUID endpoint; UNC/другой pipe/суффикс не принимаются."""
    if not isinstance(path, str) or PIPE.fullmatch(path) is None:
        raise OSError("unexpected_windows_pipe_path")


def _digest(path):
    """Потоковый SHA256 публичного executable; ничего не пишет и не читает конфиги."""
    digest = hashlib.sha256()
    with Path(path).open("rb") as source:
        for block in iter(lambda: source.read(1024 * 1024), b""):
            digest.update(block)
    return digest.hexdigest()


def _path_equal(first, second):
    """Сравнивает полные Windows-пути, учитывая нечувствительность регистра файловой системы."""
    return isinstance(first, str) and isinstance(second, str) and ntpath.normcase(ntpath.normpath(first)) == ntpath.normcase(ntpath.normpath(second))


def capture_identity(path, app_path, api=None):
    """Только bootstrap: открывает точный endpoint, проверяет SID/exe, фиксирует PID/time/hash.

    Вызывающий код обязан уже получить pipe/caller из настоящего executor, не из UI.
    Отправки RPC нет. API допускается подменить исключительно синтетическим тестом.
    """
    with WindowsPipe(None, api=api) as pipe:
        pipe.settimeout(5)
        pipe.connect(path)
        peer = pipe.identity
        if not _path_equal(peer["exePath"], app_path):
            raise OSError("windows_pipe_server_executable_mismatch")
        return peer


class WindowsPipe:
    """Socket-подобный одноразовый transport с общим дедлайном; сам не повторяет запросы."""

    def __init__(self, expected, api=None):
        if api is None:
            from windows_pipe_api import NativePipeApi
            api = NativePipeApi()
        self.api, self.expected = api, expected
        self.handle, self.identity = None, None
        self.timeout, self.deadline = 30.0, None

    def __enter__(self):
        return self

    def __exit__(self, *_args):
        if self.handle is not None:
            self.api.close(self.handle)
            self.handle = None

    def settimeout(self, value):
        """Ограничение одного connect+RPC, не бесконечное ожидание очередной части ответа."""
        if type(value) not in (int, float) or not 0 < value <= 30:
            raise OSError("invalid_windows_pipe_timeout")
        self.timeout = float(value)

    def connect(self, path):
        """Проверяет peer ДО первого записанного байта; новый server/пользователь — отказ."""
        validate_endpoint(path)
        self.deadline = time.monotonic() + self.timeout
        self.handle = self.api.open_pipe(path, self._remaining())
        peer = self.api.peer(self.handle)
        if (not isinstance(peer, dict) or type(peer.get("pid")) is not int or peer["pid"] <= 0
                or type(peer.get("created")) is not int or peer["created"] <= 0
                or not isinstance(peer.get("sid"), str) or not peer["sid"]
                or peer.get("sid") != self.api.current_sid() or not isinstance(peer.get("exePath"), str)):
            raise OSError("windows_pipe_server_identity_invalid")
        peer = {**peer, "exeSha256": _digest(peer["exePath"])}
        if self.expected is not None:
            if (set(self.expected) != set(peer) or not _path_equal(peer["exePath"], self.expected.get("exePath"))
                    or any(peer.get(k) != self.expected.get(k) for k in ("pid", "created", "sid", "exeSha256"))):
                raise OSError("windows_pipe_server_changed")
        self.identity = peer

    def _remaining(self):
        remaining = self.deadline - time.monotonic()
        if remaining <= 0:
            raise OSError("windows_pipe_timeout")
        return remaining

    def sendall(self, data):
        """Отправляет не более одного bounded frame, учитывает partial writes без replay."""
        if not isinstance(data, bytes) or not 0 < len(data) <= MAX_IO:
            raise OSError("windows_pipe_frame_invalid")
        offset = 0
        while offset < len(data):
            block = data[offset:offset + 65536]
            count = self.api.write(self.handle, block, self._remaining())
            if type(count) is not int or not 0 < count <= len(block):
                raise OSError("windows_pipe_write_failed")
            offset += count

    def recv(self, size):
        """Читает очередную часть; EOF остаётся EOF для штатной проверки framing."""
        if type(size) is not int or not 0 < size <= MAX_IO:
            raise OSError("windows_pipe_frame_invalid")
        data = self.api.read(self.handle, size, self._remaining())
        if not isinstance(data, bytes) or len(data) > size:
            raise OSError("windows_pipe_read_failed")
        return data
