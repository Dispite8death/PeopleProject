"""Постоянные HTTPS-соединения Windows-моста для команд и загрузки результатов чтения."""

import http.client
import json
import ssl
from urllib.parse import urlsplit

from relay_client import RelayClient, RelayError


class WindowsRelay(RelayClient):
    """Повторно использует проверенный TLS к одному origin. Повтора команд при обрыве нет."""

    def __init__(self, config):
        super().__init__(config)
        url = urlsplit(self.origin)
        self.connection = (http.client.HTTPSConnection(url.hostname, url.port, timeout=35,
                           context=ssl.create_default_context()) if url.scheme == "https" else
                           http.client.HTTPConnection(url.hostname, url.port, timeout=35))

    def request(self, method, path, value=None, maximum=4 * 1024 * 1024):
        """Возвращает ограниченное тело и заголовки. При сбое следующий вызов откроет новое соединение."""
        if not path.startswith("/agent/") or any(ch in path for ch in "\r\n"):
            raise RelayError("invalid_relay_path")
        body = json.dumps(value, ensure_ascii=False, separators=(",", ":")).encode() if value is not None else None
        if body and len(body) > 4 * 1024 * 1024:
            raise RelayError("result_too_large")
        headers = {"Authorization": "Bearer " + self.token, "Accept": "application/json"}
        if body is not None:
            headers["Content-Type"] = "application/json"
        try:
            self.connection.request(method, path, body=body, headers=headers)
            with self.connection.getresponse() as response:
                if response.status != 200:
                    raise RelayError("relay_auth_failed" if response.status in (401, 403) else "relay_http_error")
                data = response.read(maximum + 1)
                if len(data) > maximum:
                    raise RelayError("response_too_large")
                return data, dict(response.headers.items())
        except RelayError:
            self.connection.close()
            raise
        except (http.client.HTTPException, OSError):
            self.connection.close()
            raise RelayError("relay_unavailable") from None
