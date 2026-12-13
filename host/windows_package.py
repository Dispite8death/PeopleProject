"""Выбор точки входа Codex по манифесту Windows и проверка версии до подключения."""

import stat
import subprocess
from xml.etree import ElementTree

NS = "{http://schemas.microsoft.com/appx/manifest/foundation/windows10}"


def manifest_application(root, candidates):
    """Выбирает только один уже найденный EXE из явного корня по Application Id=App."""
    manifest = root.parent / "AppxManifest.xml"
    try:
        info = manifest.lstat()
        if not stat.S_ISREG(info.st_mode) or getattr(info, "st_file_attributes", 0) & 0x400:
            return None
        with manifest.open("rb") as stream:
            data = stream.read(1024 * 1024 + 1)
        if len(data) > 1024 * 1024:
            return None
        package = ElementTree.fromstring(data)
    except (OSError, ElementTree.ParseError):
        return None
    identity = package.find(NS + "Identity")
    if package.tag != NS + "Package" or identity is None or identity.get("Name") != "OpenAI.Codex":
        return None
    apps = package.findall(f"{NS}Applications/{NS}Application[@Id='App']")
    if len(apps) != 1:
        return None
    declared = apps[0].get("Executable", "").replace("\\", "/").casefold()
    return next((p for p in candidates if (root.name + "/" + p.name).casefold() == declared), None)


def require_cli_version(executable, expected, *other_versions):
    """Проверяет публичную версию до открытия IPC и записи настроек Windows."""
    result = subprocess.run([executable, "--version"], capture_output=True, text=True,
                            timeout=5, creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0))
    if result.returncode or result.stdout.strip() not in (expected, *other_versions):
        raise OSError("unsupported_desktop_version")
