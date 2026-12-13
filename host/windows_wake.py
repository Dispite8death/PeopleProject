"""Пробуждает очередь известного разговора в том же приложении Windows Codex."""

import os
from pathlib import Path
from uuid import UUID

from desktop_paths import resolve_layout
from desktop_transport import DesktopError
from windows_package import manifest_application


def wake_thread(cli, thread):
    """Для проверенного панелью ID просит Desktop перечитать очередь. Квитирует только вызов Windows."""
    try:
        if not isinstance(thread, str) or str(UUID(thread)) != thread:
            raise ValueError()
    except ValueError:
        raise DesktopError("invalid_thread_id") from None
    cli = Path(cli)
    try:
        root = cli.parent.parent
        files = resolve_layout({"appRoot": str(root)}, platform="win32", environ={})
        app = Path(files["appPath"])
        if Path(files["cliPath"]) != cli or manifest_application(root, [app]) != app:
            raise OSError()
        # Запускаем зарегистрированный пакетный EXE по абсолютному пути с аргументами его манифеста.
        os.startfile(str(app), "open", "--single-argument codex://threads/wake/" + thread)
    except (OSError, AttributeError):
        raise DesktopError("windows_desktop_wake_unavailable") from None
    return {"wakeRequested": True}
