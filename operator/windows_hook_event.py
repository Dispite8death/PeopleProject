"""Получает выбранное владельцем событие Codex из stdin. Не выполняет сетевых запросов."""

import json
import os
from pathlib import Path
import sys

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "host"))
from windows_catalog import Catalog
from windows_events import EventHistory


def main():
    """Выдаёт пустой объект решения hook; сбой экспорта не блокирует обычную работу Desktop."""
    if os.name == "nt" and len(sys.argv) == 2 and Path(sys.argv[1]).is_absolute():
        raw = sys.stdin.buffer.read(1024 * 1024 + 1)
        if len(raw) <= 1024 * 1024:
            event = json.loads(raw)
            if isinstance(event, dict):
                EventHistory(Catalog(sys.argv[1])).receive(event)


if __name__ == "__main__":
    try:
        main()
    except Exception:
        pass
    print("{}")
