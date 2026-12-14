"""Прямые ходы Linux только при доказанном подключении к тому же App Server, что у Desktop."""

import os
from pathlib import Path
import stat

from desktop_transport import DesktopError, NativeDesktop
from windows_proxy import SharedDesktop
from windows_turns import deliver


def endpoint():
    """Проверяет только стандартный сокет CLI. Чужой владелец или доступ на запись группе запрещены."""
    home = Path(os.environ.get("CODEX_HOME") or Path.home() / ".codex")
    path = home / "app-server-control" / "app-server-control.sock"
    if not path.is_absolute() or path.resolve() != path:
        raise OSError("unsafe_control_socket")
    for obj, check in ((path.parent, stat.S_ISDIR), (path, stat.S_ISSOCK)):
        info = obj.lstat()
        if not check(info.st_mode) or info.st_uid != os.getuid() or info.st_mode & 0o022:
            raise OSError("unsafe_control_socket")
    return info.st_dev, info.st_ino


async def loaded(call, thread):
    """Проверяет факт загрузки конкретного чата без resume и без переключения интерфейса."""
    cursor, seen = None, set()
    for _ in range(50):
        page = await call("thread/loaded/list", {"limit": 100, **({"cursor": cursor} if cursor else {})})
        if thread in page["data"]:
            return True
        cursor = page.get("nextCursor")
        if not cursor or cursor in seen:
            return False
        seen.add(cursor)
    return False


class LinuxProxy(SharedDesktop):
    """Штатный stdio proxy к существующему серверу. Не создаёт daemon, не меняет режим запуска."""

    def __init__(self, native):
        super().__init__(native.context["cliPath"])
        self.native = native
        self.pin = None

    def command(self):
        """Явно указывает проверенный управляющий сокет. Адрес из панели не принимается."""
        home = Path(os.environ.get("CODEX_HOME") or Path.home() / ".codex")
        return [*super().command(), "--sock", str(home / "app-server-control" / "app-server-control.sock")]

    def anchor(self):
        """Сверяет native-контекст и возвращает ID выполняемого хода основного локального чата."""
        self.native.verify()
        if self.native.version != NativeDesktop.LINUX_VERSION:
            raise DesktopError("unsupported_desktop_version")
        caller = self.native.context["callerThreadId"]
        value = self.native.call("read_thread", {"threadId": caller, "turnLimit": 1, "itemLimit": 1,
                                                "includeOutputs": False})
        current = value["thread"]
        turn = next(iter(value["turns"]), {})
        if (current.get("id") != caller or current.get("kind") != "codex" or current.get("hostId") != "local"
                or turn.get("status") != "inProgress" or not turn.get("id")):
            raise DesktopError("shared_desktop_unverified")
        return caller, turn["id"]

    def check(self):
        """Закрепляет сокет только при совпадении активного хода в Desktop и общем процессе."""
        self.pin = None
        try:
            pin = endpoint()
            caller, turn = self.anchor()

            async def verify(call):
                row = await self.account_thread(call, caller)
                if row.get("status", {}).get("type") != "active" or not await loaded(call, caller):
                    return False
                page = await call("thread/turns/list", {"threadId": caller, "sortDirection": "desc",
                                                       "itemsView": "notLoaded", "limit": 1})
                current = next(iter(page["data"]), {})
                return current.get("id") == turn and current.get("status") == "inProgress"

            if self.request(verify) and endpoint() == pin:
                self.pin = pin
        except (DesktopError, OSError, KeyError, TypeError, ValueError, AttributeError):
            return False
        return self.pin is not None

    def available(self):
        """Любая смена локального сеанса требует новой проверки до разрешения прямой записи."""
        if self.pin is None:
            return False
        try:
            self.native.verify()
            return endpoint() == self.pin
        except (OSError, DesktopError):
            return False

    def message(self, thread, prompt, preference=None):
        """Для загруженного чата выбирает один прямой вызов. None означает отсутствие попытки записи."""
        if not self.native.allow_mutations or not self.available():
            raise DesktopError("shared_desktop_unverified")
        attempted = False

        async def write(call):
            nonlocal attempted
            if not await loaded(call, thread):
                return None
            row = await self.account_thread(call, thread)
            if not self.available():
                raise DesktopError("shared_desktop_unverified")

            async def guarded(method, params):
                nonlocal attempted
                if method in ("turn/start", "turn/steer"):
                    if attempted or not self.available():
                        raise DesktopError("shared_desktop_unverified")
                    attempted = True
                return await call(method, params)

            return await deliver(guarded, row, prompt, preference)

        try:
            return self.request(write)
        except Exception:
            if attempted:
                raise DesktopError("delivery_uncertain") from None
            raise DesktopError("shared_desktop_unverified") from None
