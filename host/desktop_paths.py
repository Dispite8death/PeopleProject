"""Явное размещение публичных файлов Codex; никакого поиска сокетов, ID или приватных настроек."""

import os
import stat
import sys
from pathlib import Path


FIELDS = {"appRoot", "cliPath", "pluginPath", "appPath", "appAsarPath"}


def resolve_layout(layout=None, platform=None, environ=None):
    """Возвращает существующие regular paths внутри явного appRoot; Windows без корня отказывает.

    layout содержит только appRoot/cliPath/pluginPath/appPath/appAsarPath. Разрешены
    точечные CODEX_ELECTRON_RESOURCES_PATH/CODEX_CLI_PATH; дескрипторы/сеть не читаются.
    Ошибки — фиксированный OSError; пути из входа в сообщение не подставляются.
    """
    platform = platform or sys.platform
    environ = os.environ if environ is None else environ
    layout = {} if layout is None else layout
    if not isinstance(layout, dict) or set(layout) - FIELDS:
        raise OSError("invalid_desktop_layout")
    if any(value is not None and (not isinstance(value, str) or not value) for value in layout.values()):
        raise OSError("invalid_desktop_layout")
    if platform not in ("linux", "win32"):
        raise OSError("unsupported_desktop_platform")
    root = layout.get("appRoot")
    resources = environ.get("CODEX_ELECTRON_RESOURCES_PATH")
    if root is None:
        root = str(Path(resources).parent) if resources else "/usr/lib/chatgpt" if platform == "linux" else None
    if not isinstance(root, str) or not Path(root).is_absolute():
        raise OSError("desktop_app_root_required")
    if platform == "win32" and root.startswith("\\\\"):
        raise OSError("desktop_app_root_must_be_local")
    root = Path(root)
    _plain(root, directory=True)
    resources = Path(resources) if resources else root / "resources"
    cli = layout.get("cliPath") or environ.get("CODEX_CLI_PATH") or resources / ("codex.exe" if platform == "win32" else "codex")
    app = layout.get("appPath") or _application(root, platform)
    found = {"cliPath": cli, "appPath": app, "appAsarPath": layout.get("appAsarPath") or resources / "app.asar",
             "pluginPath": layout.get("pluginPath") or resources / "plugins/openai-bundled/plugins/codex-app-tools/server.mjs"}
    return {key: _inside_file(value, root) for key, value in found.items()}


def _application(root, platform):
    """Рассматривает только точные executable-кандидаты внутри явного корня, без обхода диска."""
    names = ("Codex.exe", "ChatGPT.exe") if platform == "win32" else ("ChatGPT",)
    found = [root / name for name in names if (root / name).is_file()]
    if platform == "win32" and len(found) > 1:
        from windows_package import manifest_application
        app = manifest_application(root, found)
        if app is not None:
            return app
    if len(found) != 1:
        raise OSError("desktop_app_path_required")
    return found[0]


def _plain(path, directory=False):
    """Не принимает symlink/reparsepoint; не меняет публичные файлы приложения."""
    info = path.lstat()
    wanted = stat.S_ISDIR(info.st_mode) if directory else stat.S_ISREG(info.st_mode)
    if not wanted or stat.S_ISLNK(info.st_mode) or getattr(info, "st_file_attributes", 0) & 0x400:
        raise OSError("unsafe_desktop_layout_path")


def _inside_file(value, root):
    """Проверяет абсолютный существующий файл и все его компоненты до appRoot без escape."""
    if not isinstance(value, (str, Path)) or not Path(value).is_absolute():
        raise OSError("absolute_desktop_path_required")
    path = Path(value)
    try:
        path.relative_to(root)
        path.resolve(strict=True).relative_to(root.resolve(strict=True))
    except ValueError:
        raise OSError("desktop_path_outside_app_root") from None
    current = path
    while current != root:
        _plain(current, directory=current != path)
        current = current.parent
    return str(path)
