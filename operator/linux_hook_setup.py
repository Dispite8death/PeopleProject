"""Регистрация сигналов Codex Remote в пользовательском hooks.json без выдачи доверия."""

import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import shlex
import stat
import sys
import tempfile

HOST = Path(__file__).resolve().parents[1] / "host"
sys.path.insert(0, str(HOST))
import linux_signals as signals

EVENTS = ("UserPromptSubmit", "Stop")


def prepare(root, install):
    """Создаёт приватную копию одной версии без зависимости от дальнейших переключений веток Git."""
    if not root.is_absolute() or root.resolve() != root:
        raise OSError("unsafe_hook_directory")
    data = (HOST / "linux_signals.py").read_bytes()
    file = root / ("signals-" + hashlib.sha256(data).hexdigest() + ".py")
    if install:
        root.mkdir(mode=0o700, parents=True, exist_ok=True)
        signals.private(root, True)
        try:
            fd = os.open(file, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
        except FileExistsError:
            signals.private(file)
            if file.read_bytes() != data:
                raise OSError("hook_version_changed")
        else:
            with os.fdopen(fd, "wb") as output:
                output.write(data)
                output.flush()
                os.fsync(output.fileno())
    return shlex.join([sys.executable, "-I", "-B", str(file)])


def own(entry, root):
    """Распознаёт только наши одиночные обработчики. Чужие команды и составные группы не меняет."""
    if not isinstance(entry, dict) or set(entry) != {"hooks"} or not isinstance(entry["hooks"], list):
        return False
    if len(entry["hooks"]) != 1 or not isinstance(entry["hooks"][0], dict):
        return False
    hook = entry["hooks"][0]
    if hook.get("type") != "command" or hook.get("statusMessage") != "Обновление Codex Remote":
        return False
    parts = shlex.split(hook.get("command", ""))
    return (len(parts) == 4 and parts[1:3] == ["-I", "-B"] and Path(parts[3]).parent == root
            and bool(re.fullmatch(r"signals-[0-9a-f]{64}\.py", Path(parts[3]).name)))


def safe_group(info):
    """Учитывает личную группу Ubuntu. Записывать в каталог не должен другой участник группы."""
    import grp
    import pwd
    if info.st_mode & 0o002:
        return False
    if not info.st_mode & 0o020:
        return True
    owner = pwd.getpwuid(os.getuid())
    group = grp.getgrgid(info.st_gid)
    return (owner.pw_gid == group.gr_gid and owner.pw_name == group.gr_name
            and set(group.gr_mem) <= {owner.pw_name}
            and all(u.pw_uid == owner.pw_uid for u in pwd.getpwall() if u.pw_gid == group.gr_gid))


def read_config(path):
    """Читает только обычный файл владельца. Отсутствующий файл допустим, ссылка или чужая запись нет."""
    parent = path.parent.lstat()
    if (path.resolve() != path or not path.is_absolute() or not stat.S_ISDIR(parent.st_mode)
            or parent.st_uid != os.getuid() or not safe_group(parent) or path.is_symlink()):
        raise OSError("unsafe_hooks_directory")
    if not path.exists():
        return None
    info = path.lstat()
    if (not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid() or info.st_mode & 0o022
            or info.st_nlink != 1 or info.st_size > 1024 * 1024):
        raise OSError("unsafe_hooks_file")
    return path.read_bytes()


def save(path, before, data):
    """Публикует JSON 0600 атомарно, прерываясь при обнаружении параллельной правки."""
    with tempfile.NamedTemporaryFile(mode="w", encoding="utf-8", dir=path.parent, delete=False) as f:
        json.dump(data, f, ensure_ascii=False, indent=2)
        f.write("\n")
        f.flush()
        os.fsync(f.fileno())
    tmp = Path(f.name)
    try:
        if read_config(path) != before:
            raise OSError("hooks_changed")
        if before is None:
            os.link(tmp, path)
        else:
            os.replace(tmp, path)
    finally:
        tmp.unlink(missing_ok=True)


def configure(target, root, action):
    """Обновляет по одной записи двух событий. Повторный вызов сохраняет другие настройки и доверие."""
    before = read_config(target)
    data = json.loads(before.decode("utf-8-sig")) if before is not None else {}
    hooks = data.setdefault("hooks", {})
    command = prepare(root, action == "install")
    count = 0
    for key in EVENTS:
        entries = hooks.get(key, [])
        if not isinstance(entries, list):
            raise ValueError("invalid_hooks")
        keep = [item for item in entries if not own(item, root)]
        count += len(entries) - len(keep)
        if action == "install":
            keep.append({"hooks": [{"type": "command", "command": command, "timeout": 5,
                                    "statusMessage": "Обновление Codex Remote"}]})
        if keep or key in hooks:
            hooks[key] = keep
    original = json.loads(before.decode("utf-8-sig")) if before is not None else {}
    changed = action != "status" and data != original and (action == "install" or count > 0)
    if changed:
        save(target, before, data)
    return {"registered": count if action == "status" else 2 if action == "install" else 0,
            "changed": changed, "trustChanged": False}


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("action", choices=("status", "install", "remove"))
    action = parser.parse_args().action
    if sys.platform != "linux":
        raise SystemExit("linux_only")
    config = Path(os.environ.get("CODEX_HOME") or Path.home() / ".codex")
    try:
        print(json.dumps(configure(config / "hooks.json", signals.directory(), action)))
    except (OSError, TypeError, ValueError, AttributeError, KeyError):
        raise SystemExit("linux_hook_setup_failed")
