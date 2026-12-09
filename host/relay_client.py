"""Ограниченный исходящий HTTPS-клиент relay; только stdlib, без редиректов."""

import json
import os
import re
import ssl
import stat
from pathlib import Path
from urllib.error import HTTPError, URLError
from urllib.parse import urlencode, urlsplit
from urllib.request import HTTPSHandler, HTTPRedirectHandler, Request, build_opener


class RelayError(RuntimeError):
    """Наружу выходит только фиксированный код, без URL, headers и тела ошибки."""

    def __init__(self, code):
        self.code = code
        super().__init__(code)


def identifier(value):
    """Проверяет непрозрачный ID relay; запрещает пути и управляющие символы."""
    if not isinstance(value, str) or not re.fullmatch(r"[A-Za-z0-9_-]{1,128}", value):
        raise RelayError("invalid_identifier")
    return value


def private_json(path):
    """Читает только обычный 0600-файл текущего пользователя, не symlink."""
    path = Path(path)
    info = path.lstat()
    if not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid():
        raise RelayError("unsafe_private_file")
    if stat.S_IMODE(info.st_mode) != 0o600:
        raise RelayError("unsafe_private_permissions")
    value = json.loads(path.read_text())
    if not isinstance(value, dict):
        raise RelayError("invalid_private_json")
    return value


class NoRedirect(HTTPRedirectHandler):
    """Bearer никогда не следует на другой адрес через HTTP redirect."""

    def redirect_request(self, request, file, code, message, headers, newurl):
        raise RelayError("redirect_forbidden")


class RelayClient:
    """Один настроенный origin; без cookies, proxy из env и непроверенного TLS."""

    def __init__(self, config):
        self.origin = config.get("relayOrigin", "").rstrip("/")
        parsed = urlsplit(self.origin)
        if parsed.username or parsed.password or parsed.query or parsed.fragment:
            raise RelayError("invalid_relay_origin")
        if parsed.path or not parsed.hostname:
            raise RelayError("invalid_relay_origin")
        loopback = parsed.scheme == "http" and parsed.hostname == "127.0.0.1"
        if parsed.scheme != "https" and not (loopback and config.get("testMode") is True):
            raise RelayError("https_required")
        self.host_id = identifier(config.get("hostId"))
        self.token = config.get("token")
        if not isinstance(self.token, str) or len(self.token) < 32 or not self.token.isascii():
            raise RelayError("invalid_host_token")
        if any(ord(c) < 33 or ord(c) > 126 for c in self.token):
            raise RelayError("invalid_host_token")
        from urllib.request import ProxyHandler
        self.opener = build_opener(ProxyHandler({}), NoRedirect(),
                                   HTTPSHandler(context=ssl.create_default_context()))

    def request(self, method, path, value=None, maximum=4 * 1024 * 1024):
        """Возвращает bytes+headers; ограничивает ответ, не выводит сетевые ошибки."""
        if not path.startswith("/agent/") or "\n" in path or "\r" in path:
            raise RelayError("invalid_relay_path")
        data = None if value is None else json.dumps(value, ensure_ascii=False).encode()
        if data is not None and len(data) > 4 * 1024 * 1024:
            raise RelayError("result_too_large")
        request = Request(self.origin + path, data=data, method=method)
        request.add_header("Authorization", "Bearer " + self.token)
        request.add_header("Accept", "application/json")
        if data is not None:
            request.add_header("Content-Type", "application/json")
        try:
            with self.opener.open(request, timeout=35) as response:
                raw = response.read(maximum + 1)
                headers = dict(response.headers)
                if len(raw) > maximum:
                    raise RelayError("response_too_large")
                return raw, headers
        except HTTPError as error:
            raise RelayError("relay_auth_failed" if error.code in (401, 403) else "relay_http_error") from None
        except (URLError, OSError, TimeoutError):
            raise RelayError("relay_unavailable") from None

    def json(self, method, path, value=None):
        """Принимает только JSON-объект. Никакого исполнения тела ответа."""
        raw, _ = self.request(method, path, value)
        try:
            result = json.loads(raw)
        except (ValueError, UnicodeError):
            raise RelayError("invalid_relay_json") from None
        if not isinstance(result, dict):
            raise RelayError("invalid_relay_json")
        return result

    def poll(self):
        """Получает до пяти заданий, отмечаемых relay как claimed ровно один раз."""
        return self.json("GET", "/agent/poll?" + urlencode({"hostId": self.host_id}))

    def heartbeat(self, name, capabilities):
        """Публикует только доступные этому процессу возможности и имя ПК."""
        return self.json("POST", "/agent/heartbeat", {"hostId": self.host_id,
                         "name": name, "capabilities": capabilities})

    def acknowledge(self, envelope):
        """Подтверждает сохранённый terminal-result; команду Codex повторно не выполняет."""
        return self.json("POST", "/agent/result", envelope)

    def upload(self, upload_id):
        """Скачивает только привязанный к заданию файл; размер не больше 20 MiB."""
        upload_id = identifier(upload_id)
        path = "/agent/uploads/" + upload_id + "?" + urlencode({"hostId": self.host_id})
        return self.request("GET", path, maximum=20 * 1024 * 1024)
