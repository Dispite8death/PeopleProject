"""Настраивает Windows-панель из локальной авторизованной выгрузки без вывода личных данных."""

import argparse
import json
import os
from pathlib import Path
import sys

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "host"))
from local_config import config_path, load
from private_files import ensure_private_directory, atomic_private_json
from windows_catalog import Catalog
from windows_panel import WindowsPanel


def main():
    """Настройка каталога или одной страницы. JSON приходит из stdin, в отчёте только счётчики."""
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("action", choices=["configure", "import-index", "import-page", "import-pages"])
    parser.add_argument("--config")
    parser.add_argument("--app-root")
    parser.add_argument("--projects")
    parser.add_argument("--console-packet", action="store_true")
    args = parser.parse_args()
    if os.name != "nt":
        raise OSError("windows_only")
    path = config_path(args.config)
    config = load(path)
    catalog = Catalog(config["stateDirectory"])
    if args.action == "configure":
        root = Path(args.projects or "")
        if not root.is_absolute() or root.name.casefold() != "reposai":
            raise OSError("windows_project_root_required")
        ensure_private_directory(root)
        candidate = {**config, "windowsBackend": "web-panel", "windowsAppRoot": args.app_root,
                     "baseDirectory": str(root), "allowProjectRegistration": True, "allowWrites": False,
                     "sharedDesktopProxy": False}
        WindowsPanel(candidate)
        atomic_private_json(path, candidate)
        return {"configured": True, "projectRoot": str(root), "liveMessageTransport": False}
    if args.console_packet:
        from windows_console_input import packet
        raw = packet()
    else:
        raw = sys.stdin.buffer.read(1024 * 1024 + 1)
    if len(raw) > 1024 * 1024:
        raise OSError("catalog_import_too_large")
    data = json.loads(raw.decode("utf-8-sig"))
    if args.action == "import-pages":
        counts = [catalog.import_page(page)["messages"] for page in data["pages"]]
        return {"pages": len(counts), "messages": sum(counts)}
    return catalog.import_index(data) if args.action == "import-index" else catalog.import_page(data)


if __name__ == "__main__":
    try:
        print(json.dumps(main(), ensure_ascii=True))
    except Exception as error:
        import re
        code = str(error) if re.fullmatch("[a-z_]{1,80}", str(error)) else "windows_panel_setup_failed"
        print(json.dumps({"error": code}))
        raise SystemExit(1)
