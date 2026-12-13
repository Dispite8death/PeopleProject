"""Устанавливает обработчики видимых сообщений Codex. Доверие к hooks подтверждает владелец в Desktop."""

import argparse
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "host"))
from local_config import default_config, load
from private_files import atomic_private_json, read_private_json
from windows_catalog import Catalog
from windows_panel import WindowsPanel


def register(target, command):
    """Добавляет обработчики отдельно от чужих. Если файл изменился одновременно, прерывает запись."""
    if target.is_symlink() or target.is_junction():
        raise OSError("unsafe_hooks_file")
    original = target.read_bytes() if target.exists() else None
    data = json.loads(original.decode("utf-8-sig")) if original is not None else {}
    hooks = data.setdefault("hooks", {})
    for name in ("UserPromptSubmit", "Stop"):
        entry = {"hooks": [{"type": "command", "command": command, "timeout": 5,
                            "statusMessage": "Обновление личной панели"}]}
        values = hooks.setdefault(name, [])
        if entry not in values:
            values.append(entry)
    if original is not None and data == json.loads(original.decode("utf-8-sig")):
        return
    with tempfile.NamedTemporaryFile(dir=target.parent, delete=False, mode="w", encoding="utf-8") as f:
        json.dump(data, f, ensure_ascii=False, indent=2)
        f.write("\n")
        f.flush()
        os.fsync(f.fileno())
    temp = Path(f.name)
    try:
        if original is None:
            temp.rename(target)
        elif target.read_bytes() == original:
            import ctypes
            if not ctypes.windll.kernel32.ReplaceFileW(str(target), str(temp), None, 0, None, None):
                raise OSError("hooks_update_failed")
        else:
            raise OSError("hooks_changed_during_update")
    finally:
        temp.unlink(missing_ok=True)


def configure():
    """Выбирает уже одобренные проекты и текущие Codex ID; создаёт настройки только этой Windows-панели."""
    parser = argparse.ArgumentParser(description=__doc__)
    group = parser.add_mutually_exclusive_group(required=True)
    group.add_argument("--all-listed-codex-projects", action="store_true")
    group.add_argument("--public-assistant-thread", metavar="UUID")
    group.add_argument("--public-assistant-on-open", action=argparse.BooleanOptionalAction,
                       help="Синхронизировать публичные промежуточные ответы при открытии разрешённого чата.")
    args = parser.parse_args()
    if os.name != "nt":
        raise OSError("windows_only")
    config_path = default_config()
    config = load(config_path)
    if config.get("windowsBackend") != "web-panel":
        raise OSError("windows_panel_not_configured")
    catalog = Catalog(config["stateDirectory"])
    target = catalog.root / "event-scope.private.json"
    previous = read_private_json(target) if target.exists() else {}
    if args.public_assistant_on_open is not None:
        atomic_private_json(target, {**previous, "assistantOnSelectedRead": args.public_assistant_on_open})
        print(json.dumps({"assistantOnSelectedRead": args.public_assistant_on_open}))
        return
    if args.public_assistant_thread:
        from windows_events import EventHistory
        from uuid import UUID
        thread = str(UUID(args.public_assistant_thread))
        if not EventHistory(catalog).in_scope(catalog.known(thread, "codex")):
            raise ValueError("thread_outside_hook_scope")
        ids = sorted(set(previous.get("assistantThreadIds", [])) | {thread})
        atomic_private_json(target, {**previous, "assistantThreadIds": ids})
        print(json.dumps({"configuredSelectedThread": True}))
        return
    projects = WindowsPanel(config).workspaces.projects()
    threads, _ = catalog.cards("threads", "codex")
    codex_dir = Path(os.environ.get("CODEX_HOME") or Path.home() / ".codex")
    script = Path(__file__).resolve().with_name("windows_hook_event.py")
    args = [sys.executable, "-I", "-B", str(script), config["stateDirectory"]]
    if any(any(c in arg for c in '%!|&<>^"`$\r\n') for arg in args):
        raise OSError("hook_command_path_unsupported")
    register(codex_dir / "hooks.json", subprocess.list2cmdline(args))
    policy = {"threadIds": [t["id"] for t in threads], "projectIds": [p["id"] for p in projects],
              "sessionDirectory": str(codex_dir / "sessions")}
    policy["assistantThreadIds"] = previous.get("assistantThreadIds", [])
    policy["previewThreadIds"] = previous.get("previewThreadIds", [])
    policy["assistantOnSelectedRead"] = previous.get("assistantOnSelectedRead") is True
    atomic_private_json(target, policy)
    atomic_private_json(config_path, {**config, "nativeCodexQueue": True, "allowWrites": True})
    print(json.dumps({"configuredHooks": 2, "projects": len(projects), "knownThreads": len(threads),
                      "desktopReview": "Settings > Hooks", "nativeQueue": True}))


if __name__ == "__main__":
    configure()
