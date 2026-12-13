"""Регистрация подпапок ReposAI в Windows-панели и открытие штатной командой Codex."""

from contextlib import ExitStack
from pathlib import Path
import subprocess
import uuid

from desktop_transport import DesktopError
from private_files import assert_private, atomic_private_json, read_private_json
from project_registry import ProjectRegistry


def directory_name(value):
    """Проверяет одно допустимое имя Windows, включая DOS-устройства, ADS и хвостовые точки."""
    name = ProjectRegistry.name(value)
    stem = name.partition(".")[0].rstrip().upper()
    devices = {"CON", "AUX", "NUL", "PRN", "CONIN$", "CONOUT$"}
    devices.update(p + n for p in ("COM", "LPT") for n in "123456789¹²³")
    if name.endswith(".") or stem in devices or any(c in name for c in '<>"|?*'):
        raise DesktopError("invalid_project_directory_name")
    return name


class Workspaces:
    """ID панели сохраняется только после успеха codex app; для известных Desktop ID используется оригинал."""

    def __init__(self, config, cli, catalog):
        self.root = Path(config["baseDirectory"])
        if self.root.name.casefold() != "reposai" or not self.root.is_absolute():
            raise DesktopError("windows_project_root_required")
        assert_private(self.root, True)
        self.cli, self.catalog = cli, catalog
        self.state = Path(config["stateDirectory"]) / "windows-projects.private.json"
        self.enabled = config.get("allowProjectRegistration") is True

    def added(self):
        """Возвращает зарегистрированные в панели Windows-проекты, включая ещё пустые."""
        return read_private_json(self.state)["projects"] if self.state.exists() else []

    def projects(self):
        """Сохраняет настоящие ID Desktop, объединяет локально открытые пути без дубликатов."""
        desktop, _ = self.catalog.cards("projects", "codex")
        paths = {Path(p["cwd"]) for p in desktop if p["cwd"]}
        return desktop + [p for p in self.added() if Path(p["cwd"]) not in paths]

    def directories(self):
        """Перечисляет непосредственные реальные каталоги; ссылки и reparse не предлагаются."""
        known = {Path(p["cwd"]): p["id"] for p in self.projects() if p["cwd"]}
        rows = []
        for entry in self.root.iterdir():
            try:
                name = directory_name(entry.name)
                info = entry.lstat()
                if info.st_file_attributes & 0x400 or not info.st_file_attributes & 0x10:
                    continue
                rows.append({"name": name, "cwd": str(entry), "registered": entry in known, "projectId": known.get(entry)})
            except (DesktopError, OSError):
                continue
            if len(rows) == 500:
                break
        return {"baseDirectory": str(self.root), "directories": sorted(rows, key=lambda p: p["name"].casefold()),
                "canCreate": self.enabled, "openingProjectChangesDesktopView": True}

    def register(self, value, mode):
        """Удерживает проверенные NTFS-каталоги до завершения CLI; неизвестный исход не повторяет."""
        if not self.enabled:
            raise DesktopError("project_registration_disabled")
        path = self.root / directory_name(value)
        if mode not in ("existing", "create"):
            raise DesktopError("invalid_project_directory_mode")
        from windows_security import hold_parent_directory, hold_private_directory
        with ExitStack() as holds:
            for parent in reversed(self.root.parents):
                if parent != Path(self.root.anchor):
                    holds.enter_context(hold_parent_directory(parent))
            holds.enter_context(hold_private_directory(self.root))
            if mode == "create":
                try:
                    path.mkdir()
                except FileExistsError:
                    raise DesktopError("project_directory_already_exists") from None
            try:
                holds.enter_context(hold_private_directory(path))
            except OSError:
                raise DesktopError("project_directory_not_real_directory") from None
            try:
                completed = subprocess.run([self.cli, "app", str(path)], timeout=20, stdin=subprocess.DEVNULL,
                                           stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
                                           creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0))
                if completed.returncode:
                    raise DesktopError("delivery_uncertain")
                return self.record(path)
            except (OSError, subprocess.TimeoutExpired):
                raise DesktopError("delivery_uncertain") from None

    def record(self, path):
        """Путь и ID относятся к панели; появление в боковой панели Desktop проверяется отдельно."""
        known = next((p for p in self.projects() if p["cwd"] and Path(p["cwd"]) == path), None)
        if known is None:
            known = {"id": str(uuid.uuid4()), "cwd": str(path), "name": path.name, "source": "codex"}
            atomic_private_json(self.state, {"projects": self.added() + [known]})
        return {"projectId": known["id"], "cwd": str(path), "accepted": True}
