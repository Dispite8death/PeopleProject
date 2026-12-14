"""Сигналы Desktop для Linux. Текст, журнал чата и аргументы инструментов не сохраняются."""

import hashlib
import json
import os
from pathlib import Path
import stat
import sys
import time
from uuid import UUID


def directory():
    """Единый каталог пользователя для копии обработчика и временных отметок открытых чатов."""
    return Path.home() / ".local" / "share" / "codex-remote" / "linux-hooks"


def private(path, folder=False):
    """Проверяет тип, владельца и режим без перехода по ссылке. При нарушении прекращает операцию."""
    info = path.lstat()
    kind = stat.S_ISDIR if folder else stat.S_ISREG
    mode = 0o700 if folder else 0o600
    if not kind(info.st_mode) or info.st_uid != os.getuid() or stat.S_IMODE(info.st_mode) != mode:
        raise OSError("unsafe_hook_path")
    return info


def marker(root, thread):
    """Путь зависит только от хеша канонического UUID. Данные события не становятся именем файла."""
    if not root.is_absolute() or root.resolve() != root or not isinstance(thread, str) or str(UUID(thread)) != thread:
        raise ValueError("invalid_hook_scope")
    private(root, True)
    return root / (hashlib.sha256(thread.encode()).hexdigest() + ".watch")


def watch(root, thread):
    """Только агент после проверки открытого чата создаёт пустую отметку. Без установки кеш выключен."""
    try:
        path = marker(root, thread)
        try:
            fd = os.open(path, os.O_CREAT | os.O_EXCL | os.O_WRONLY | os.O_NOFOLLOW, 0o600)
            os.close(fd)
        except FileExistsError:
            pass
        info = private(path)
        if time.time() - info.st_mtime > 86400:
            os.utime(path, follow_symlinks=False)
            info = private(path)
        return info.st_mtime_ns
    except (OSError, ValueError):
        return None


def receive(event, root):
    """При вводе или завершении обновляет только время существующей отметки. Чужие события игнорирует."""
    if not isinstance(event, dict) or event.get("agent_id") or event.get("agent_type"):
        return
    if event.get("hook_event_name") not in ("UserPromptSubmit", "Stop"):
        return
    path = marker(root, event.get("session_id"))
    info = private(path)
    if info.st_size == 0 and info.st_nlink == 1 and time.time() - info.st_mtime <= 86400:
        os.utime(path, follow_symlinks=False)


def main():
    """Ограничивает stdin. Любой сбой остаётся локальным и не влияет на решение или права Codex."""
    try:
        data = sys.stdin.buffer.read(1024 * 1024 + 1)
        if len(data) <= 1024 * 1024:
            receive(json.loads(data), Path(__file__).resolve().parent)
    except Exception:
        pass
    print("{}")


if __name__ == "__main__":
    main()
