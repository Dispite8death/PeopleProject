"""Разрешённые подпапки проектов + штатный --open-project, без записи настроек/БД Codex."""

import os
import stat
import subprocess
import time
from pathlib import Path

from desktop_transport import DesktopError


class ProjectRegistry:
    """Пути задаёт только локальный конфиг; панель передаёт одно имя непосредственной подпапки."""

    def __init__(self, config, adapter):
        """baseDirectory должен существовать; не создаёт и не меняет корневую папку."""
        configured = config.get("baseDirectory")
        if not isinstance(configured, str) or not Path(configured).is_absolute():
            raise DesktopError("project_base_not_configured")
        base = Path(configured)
        if base.is_symlink() or not base.is_dir():
            raise DesktopError("unsafe_project_base")
        self.base = base.resolve(strict=True)
        self.base_identity = (self.base.stat().st_dev, self.base.stat().st_ino)
        self.adapter = adapter
        self.allow_writes = config.get("allowWrites") is True
        self.registration_enabled = config.get("allowProjectRegistration") is True

    @staticmethod
    def name(value):
        """Непустое printable имя до80символов; не hidden, не путь и не escape-последовательность."""
        if not isinstance(value, str) or not 0 < len(value) <= 80:
            raise DesktopError("invalid_project_directory_name")
        if value != value.strip() or value.startswith(".") or not value.isprintable():
            raise DesktopError("invalid_project_directory_name")
        if len(value.encode("utf-8")) > 255:
            raise DesktopError("invalid_project_directory_name")
        if any(character in value for character in ("/", "\\", ":")):
            raise DesktopError("invalid_project_directory_name")
        return value

    def _base_fd(self):
        """Открывает прежний корень без следования symlink; замена inode блокирует операцию."""
        descriptor = os.open(self.base, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
        info = os.fstat(descriptor)
        if (info.st_dev, info.st_ino) != self.base_identity:
            os.close(descriptor)
            raise DesktopError("project_base_changed")
        return descriptor

    def directories(self):
        """Читает только имена immediate-child каталогов; symlink/hidden/невалидные имена скрыты."""
        registered = {p["cwd"]: p["id"] for p in self.adapter.projects()["projects"]}
        descriptor = self._base_fd()
        try:
            rows = []
            for entry in os.scandir(descriptor):
                if len(rows) >= 500:
                    break
                try:
                    name = self.name(entry.name)
                    if not entry.is_dir(follow_symlinks=False):
                        continue
                except (OSError, DesktopError):
                    continue
                path = str(self.base / name)
                rows.append({"name": name, "cwd": path, "registered": path in registered,
                             "projectId": registered.get(path)})
        finally:
            os.close(descriptor)
        return {"baseDirectory": str(self.base), "directories": sorted(rows, key=lambda p: p["name"].casefold()),
                "canCreate": self.allow_writes and self.registration_enabled,
                "openingProjectChangesDesktopView": True}

    def register(self, directory_name, mode):
        """Создаёт/открывает подпапку и ждёт настоящий projectId. Не запускает desktop с нуля."""
        name = self.name(directory_name)
        if mode not in ("existing", "create"):
            raise DesktopError("invalid_project_directory_mode")
        if not self.registration_enabled:
            raise DesktopError("project_registration_disabled")
        if not self.allow_writes:
            raise DesktopError("mutation_disabled")
        native = self.adapter.desktop
        native.verify_app()
        app = native.context["appPath"]
        if not self._primary_running(app):
            raise DesktopError("desktop_primary_not_running")
        path = self._directory(name, mode)
        try:
            return self._finish_registration(app, path)
        except Exception:
            raise DesktopError("delivery_uncertain") from None

    def _finish_registration(self, app, path):
        """После возможного mkdir/IPC никакая ошибка не трактуется как доказанное отсутствие эффекта."""
        known = self._registered(path)
        if known:
            return {"projectId": known, "cwd": str(path), "accepted": True}
        self._invoke(app, path)
        deadline = time.monotonic() + 15
        while time.monotonic() < deadline:
            known = self._registered(path)
            if known:
                return {"projectId": known, "cwd": str(path), "accepted": True}
            time.sleep(0.5)
        raise DesktopError("delivery_uncertain")

    def _directory(self, name, mode):
        """mkdir0700 только нового имени; existing только настоящий immediate-child без symlink."""
        descriptor = self._base_fd()
        try:
            if mode == "create":
                try:
                    os.mkdir(name, mode=0o700, dir_fd=descriptor)
                except FileExistsError:
                    raise DesktopError("project_directory_already_exists") from None
            try:
                info = os.stat(name, dir_fd=descriptor, follow_symlinks=False)
            except FileNotFoundError:
                raise DesktopError("project_directory_not_found") from None
            if not stat.S_ISDIR(info.st_mode):
                raise DesktopError("project_directory_not_real_directory")
            child = os.open(name, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=descriptor)
            os.close(child)
        finally:
            os.close(descriptor)
        return self.base / name

    def _registered(self, path):
        """Идентичность берётся только из native list_projects, а не из произвольной строки UI."""
        matches = [p["id"] for p in self.adapter.projects()["projects"] if p.get("cwd") == str(path)]
        if len(matches) > 1:
            raise DesktopError("project_registration_ambiguous")
        return matches[0] if matches else None

    @staticmethod
    def _primary_running(app):
        """Читает только exe/type процессов того же UID; не читает environment/auth/history."""
        for item in Path("/proc").iterdir():
            if not item.name.isdigit():
                continue
            try:
                if item.stat().st_uid != os.getuid() or os.readlink(item / "exe") != app:
                    continue
                command_line = (item / "cmdline").read_bytes()
                if ProjectRegistry._primary_role(command_line):
                    return True
            except (OSError, PermissionError):
                continue
        return False

    @staticmethod
    def _primary_role(command_line):
        """NUL-разделённый argv; renderer/zygote и недоступная cmdline не считаются primary."""
        if not command_line:
            return False
        arguments = command_line.split(bytes([0]))
        return not any(value == b"--type" or value.startswith(b"--type=") for value in arguments)

    @staticmethod
    def _invoke(app, path):
        """Отправляет --open-project существующему primary; никакого shell/prompt/config из сети."""
        try:
            result = subprocess.run([app, "--open-project", str(path)],
                                    stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
                                    timeout=15, check=False)
        except (OSError, subprocess.TimeoutExpired):
            raise DesktopError("delivery_uncertain") from None
        if result.returncode:
            raise DesktopError("delivery_uncertain")
