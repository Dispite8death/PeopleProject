"""Локальный клиент штатного app-tools pipe; без запуска daemon и чтения истории с диска."""

from __future__ import annotations

import hashlib
import json
import os
import socket
import stat
import struct
import subprocess
import sys
import uuid
from pathlib import Path


class DesktopError(RuntimeError):
    """Безопасная ошибка: наружу передаётся код, а не сырое сообщение/секреты Codex."""

    def __init__(self, code: str):
        self.code = code
        super().__init__(code)


class NativeDesktop:
    """Версионный мост к уже работающему приложению, а не второй app-server."""

    VERSION = "codex-cli 0.166.0-alpha.5.1"
    LINUX_VERSION = "codex-cli 0.177.1"
    MAX_FRAME = 8 * 1024 * 1024
    HISTORY_TOO_LARGE = ("Tool response exceeds the size limit. Request fewer turns or omit outputs. "
                         "A single oversized turn cannot be returned by this tool.")
    READ_TOOLS = frozenset(("list_projects", "list_threads", "read_thread"))
    WRITE_TOOLS = frozenset(("send_message_to_thread", "create_thread"))

    def __init__(self, context: dict, allow_mutations: bool = False):
        """Принимает приватный bootstrap-контекст реального executor; запись выключена."""
        self.context = context
        self.allow_mutations = allow_mutations
        self.verified = False

    @classmethod
    def from_environment(cls, allow_mutations: bool = False, layout: dict | None = None) -> "NativeDesktop":
        """Только реальный executor pipe/ID плюс явное размещение public файлов; auth не читает.

        layout задаёт appRoot/cliPath/pluginPath/appPath/appAsarPath, но не caller/pipe.
        Windows bootstrap фиксирует SID/PID/creation/exe сервера. Никаких RPC writes.
        """
        from desktop_paths import resolve_layout
        context = {"platform": sys.platform, "socketPath": os.environ.get("CODEX_APP_TOOLS_PIPE_PATH"),
                   "callerThreadId": os.environ.get("CODEX_THREAD_ID"),
                   "callerHostId": os.environ.get("CODEX_APP_TOOLS_CALLER_HOST_ID")}
        if not context["socketPath"] or not context["callerThreadId"]:
            raise DesktopError("missing_executor_context")
        try:
            context.update(resolve_layout(layout))
            for label in ("cli", "plugin", "app", "appAsar"):
                file = Path(context[label + "Path"])
                context[label + "Identity"] = cls._file_identity(file)
                context[label + "Sha256"] = cls._digest(file)
            if sys.platform == "win32":
                from windows_pipe import capture_identity
                context["windowsPeer"] = capture_identity(context["socketPath"], context["appPath"])
            else:
                info = Path(context["socketPath"]).lstat()
                context["socketIdentity"] = [info.st_dev, info.st_ino]
        except OSError:
            raise DesktopError("desktop_bootstrap_layout_or_peer_invalid") from None
        return cls(context, allow_mutations)

    @staticmethod
    def _digest(path):
        """Хеширует публичный binary/bundle потоком, не читая целиком крупные файлы в RAM."""
        digest = hashlib.sha256()
        with Path(path).open("rb") as source:
            for block in iter(lambda: source.read(1024 * 1024), b""):
                digest.update(block)
        return digest.hexdigest()

    @staticmethod
    def _file_identity(path: Path) -> list:
        """Фиксирует inode/размер/mtime публичного файла для проверки между запросами."""
        info = path.stat()
        return [info.st_dev, info.st_ino, info.st_size, info.st_mtime_ns]

    def verify(self) -> None:
        """Проверяет точный platform/version/files; Windows peer сверяется при каждом connect."""
        platform = self.context.get("platform", "linux")
        if platform != sys.platform or platform not in ("linux", "win32"):
            raise DesktopError("desktop_platform_mismatch")
        self._verify_endpoint(platform)
        full_pin = platform == "win32" or "appAsarIdentity" in self.context
        labels = ("cli", "plugin", "app", "appAsar") if full_pin else ("cli", "plugin")
        for label in labels:
            file = Path(self.context[label + "Path"])
            if self._file_identity(file) != self.context.get(label + "Identity"):
                raise DesktopError("desktop_" + label + "_changed")
            if not self.verified and self._digest(file) != self.context.get(label + "Sha256"):
                raise DesktopError("desktop_" + label + "_changed")
        if self.verified:
            return
        version = subprocess.run([self.context["cliPath"], "--version"], capture_output=True,
                                 text=True, timeout=5, check=False,
                                 creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0))
        self.version = version.stdout.strip()
        allowed = {self.VERSION}
        if platform == "linux" and type(self) is NativeDesktop:
            allowed.add(self.LINUX_VERSION)
        if self.version == self.LINUX_VERSION and not full_pin:
            raise DesktopError("desktop_app_pin_missing")
        if version.returncode or self.version not in allowed:
            raise DesktopError("unsupported_desktop_version")
        self.verified = True

    def _verify_endpoint(self, platform):
        """Старые Linux uid/mode/inode сохраняются; Windows принимает лишь pin из bootstrap."""
        if platform == "win32":
            from windows_pipe import validate_endpoint
            try:
                validate_endpoint(self.context["socketPath"])
            except OSError:
                raise DesktopError("unexpected_windows_pipe_path") from None
            if not isinstance(self.context.get("windowsPeer"), dict):
                raise DesktopError("windows_pipe_peer_pin_missing")
            return
        path = Path(self.context["socketPath"])
        if ".." in path.parts or not path.is_absolute() or path.resolve() != path:
            raise DesktopError("unexpected_socket_path")
        if path.parent == Path(f"/tmp/codex-app-tools-{os.getuid()}"):
            directory = path.parent.lstat()
            if directory.st_uid != os.getuid() or stat.S_IMODE(directory.st_mode) != 0o700:
                raise DesktopError("unsafe_socket_directory")
            try:
                if path.name != f"{uuid.UUID(path.stem)}.sock":
                    raise ValueError()
            except ValueError:
                raise DesktopError("unexpected_socket_path") from None
        elif not str(path).startswith("/tmp/codex-app-tools/"):
            raise DesktopError("unexpected_socket_path")
        info = path.lstat()
        if not stat.S_ISSOCK(info.st_mode) or info.st_uid != os.getuid():
            raise DesktopError("socket_owner_mismatch")
        if stat.S_IMODE(info.st_mode) != 0o600:
            raise DesktopError("unsafe_socket_permissions")
        if [info.st_dev, info.st_ino] != self.context.get("socketIdentity"):
            raise DesktopError("desktop_socket_changed")

    def verify_app(self):
        """Перед регистрацией проекта дополнительно сверяет primary executable и исследованный ASAR."""
        if not self.allow_mutations:
            raise DesktopError("mutation_disabled")
        self.verify()
        for label in ("app", "appAsar"):
            path = self.context.get(label + "Path")
            if not path:
                raise DesktopError("desktop_app_pin_missing")
            file = Path(path)
            if self._file_identity(file) != self.context.get(label + "Identity"):
                raise DesktopError("desktop_app_changed")
            if self._digest(file) != self.context.get(label + "Sha256"):
                raise DesktopError("desktop_app_changed")

    def call(self, tool: str, arguments: dict, request_id: str | None = None) -> dict:
        """Вызывает только allowlist-команду. Запись требует явного допуска и request ID."""
        writing = tool in self.WRITE_TOOLS
        if tool not in self.READ_TOOLS and not writing:
            raise DesktopError("tool_not_allowed")
        if writing and (not self.allow_mutations or not request_id):
            raise DesktopError("mutation_disabled")
        self.verify()
        params = {"arguments": arguments, "callerSource": "codex",
                  "callId": "remote-" + (request_id or str(uuid.uuid4())),
                  "namespace": "codex_app", "threadId": self.context["callerThreadId"],
                  "tool": tool, "turnId": "remote-human-interface"}
        if self.context.get("callerHostId"):
            params["hostId"] = self.context["callerHostId"]
        result = self._rpc("tools/call", params, writing)
        if result.get("success") is not True:
            if tool == "read_thread" and self._history_too_large(result):
                raise DesktopError("native_history_too_large")
            # Штатный handler может вернуть false после фактической отправки.
            raise DesktopError("delivery_uncertain" if writing else "desktop_tool_failed")
        texts = [i["text"] for i in result.get("contentItems", [])
                 if i.get("type") == "inputText" and isinstance(i.get("text"), str)]
        if len(texts) != 1:
            raise DesktopError("delivery_uncertain" if writing else "unexpected_tool_result")
        try:
            value = json.loads(texts[0])
        except json.JSONDecodeError:
            raise DesktopError("delivery_uncertain" if writing else "unexpected_tool_result") from None
        if not isinstance(value, dict):
            raise DesktopError("delivery_uncertain" if writing else "unexpected_tool_result")
        return value

    @classmethod
    def _history_too_large(cls, result: dict) -> bool:
        """Опознаёт только точный публичный отказ read-format лимита, без отражения текста ошибки."""
        content = result.get("contentItems")
        return (isinstance(content, list) and len(content) == 1 and isinstance(content[0], dict)
                and content[0].get("type") == "inputText"
                and content[0].get("text") == cls.HISTORY_TOO_LARGE)

    def _rpc(self, method: str, params: dict, writing: bool) -> dict:
        """Один запрос на одно подключение. После отправки записи нет повторных попыток."""
        request = {"id": 1, "jsonrpc": "2.0", "method": method, "params": params}
        payload = json.dumps(request, ensure_ascii=False, separators=(",", ":")).encode()
        if len(payload) > self.MAX_FRAME:
            raise DesktopError("request_too_large")
        attempted = False
        try:
            with self._connection() as sock:
                sock.settimeout(30)
                sock.connect(self.context["socketPath"])
                if sys.platform == "linux" and getattr(self, "version", None) == self.LINUX_VERSION:
                    peer = sock.getsockopt(socket.SOL_SOCKET, socket.SO_PEERCRED, struct.calcsize("3i"))
                    if struct.unpack("3i", peer)[1] != os.getuid():
                        raise DesktopError("socket_owner_mismatch")
                    self._verify_endpoint("linux")
                attempted = True
                sock.sendall(struct.pack("<I", len(payload)) + payload)
                size = struct.unpack("<I", self._receive(sock, 4))[0]
                if not 0 < size <= self.MAX_FRAME:
                    raise DesktopError("response_too_large")
                response = json.loads(self._receive(sock, size))
        except (OSError, ValueError, DesktopError):
            code = "delivery_uncertain" if writing and attempted else "desktop_unavailable"
            raise DesktopError(code) from None
        if not isinstance(response, dict) or response.get("id") != 1 or response.get("jsonrpc") != "2.0":
            raise DesktopError("delivery_uncertain" if writing else "invalid_desktop_response")
        if "error" in response:
            raise DesktopError("delivery_uncertain" if writing else "desktop_request_rejected")
        if not isinstance(response.get("result"), dict):
            raise DesktopError("delivery_uncertain" if writing else "invalid_desktop_response")
        return response["result"]

    def _connection(self):
        """Выбирает только endpoint из приватного descriptor; Linux сокет / Windows named pipe."""
        if self.context.get("platform", "linux") == "win32":
            from windows_pipe import WindowsPipe
            return WindowsPipe(self.context.get("windowsPeer"))
        return socket.socket(socket.AF_UNIX)

    @staticmethod
    def _receive(sock: socket.socket, size: int) -> bytes:
        """Собирает ровно size байтов; обрыв завершает текущую операцию без retry."""
        chunks = bytearray()
        while len(chunks) < size:
            piece = sock.recv(size - len(chunks))
            if not piece:
                raise DesktopError("desktop_connection_closed")
            chunks.extend(piece)
        return bytes(chunks)
