"""Проверка из основного Linux-чата. Только чтение Desktop, без профиля агента, VPS и реальных отправок."""

import json
from pathlib import Path
import sys
import tempfile
import time

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "host"))
from desktop_transport import DesktopError, NativeDesktop
from linux_panel import LinuxPanel
from linux_proxy import LinuxProxy


def timed(result, field, action):
    """Фиксирует длительность локального чтения в миллисекундах. Содержимое остаётся внутри процесса."""
    start = time.perf_counter()
    value = action()
    result[field] = round(1000 * (time.perf_counter() - start), 1)
    return value


def probe():
    """Сверяет интерфейс текущей версии и возвращает обезличенные счётчики только основного чата."""
    if sys.platform != "linux":
        raise DesktopError("linux_only")
    native = NativeDesktop.from_environment(allow_mutations=False)
    native.verify()
    if native.version != NativeDesktop.LINUX_VERSION:
        raise DesktopError("unsupported_desktop_version")
    panel = LinuxPanel(native, {})
    caller = native.context["callerThreadId"]
    result = {"desktopCli": native.version, "sharedServerVerified": LinuxProxy(native).check(),
              "nativeWriteCalls": 0}
    with tempfile.TemporaryDirectory() as root:
        panel.signals = Path(root)
        result["modelCount"] = len(timed(result, "catalogMs", panel.models.read))
        index = timed(result, "projectsAndIndexMs", panel.projects)
        result["projectCount"] = len(index["projects"])
        listing = timed(result, "threadsMs", panel.threads)
        result["threadsOnPage"] = len(listing["threads"])
        page = timed(result, "historyMs", lambda: panel.thread(caller, "w-text"))
        result["publicMessages"] = len(page["messages"])
        result["commentary"] = sum(row.get("phase") == "commentary" for row in page["messages"])
        result["partial"] = bool(page.get("historyPartial") or page.get("missingLinkedMessages"))
        condition = timed(result, "conditionalMs", lambda: panel.thread(caller, page["revision"]))
        result["unchanged"] = condition.get("unchanged") is True
    return result


if __name__ == "__main__":
    try:
        print(json.dumps(probe()))
    except DesktopError as error:
        raise SystemExit(error.code)
    except Exception:
        raise SystemExit("linux_probe_failed")
