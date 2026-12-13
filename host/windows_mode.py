"""Отдаёт только модель и уровень размышления открытого чата Codex на Windows."""

from contextlib import closing
from pathlib import Path
import re
import sqlite3
from uuid import UUID

from private_files import read_private_json
from windows_commentary import is_link


def public_mode(model, effort):
    """Оставляет короткие идентификаторы настроек. Не подставляет профиль по умолчанию."""
    values = {}
    if isinstance(model, str) and re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9_.:-]{0,95}", model):
        values["model"] = model
    if isinstance(effort, str) and re.fullmatch(r"[a-z][a-z0-9_-]{0,23}", effort):
        values["effort"] = effort
    return values


def saved_mode(events, card):
    """Читает два поля из индекса разрешённого чата. Недоступная база не мешает чтению истории."""
    try:
        thread = card["id"]
        if card["source"] != "codex" or not isinstance(thread, str) or str(UUID(thread)) != thread:
            return {}
        if not events.in_scope(card):
            return {}
        sessions = Path(read_private_json(events.policy)["sessionDirectory"])
        if not sessions.is_absolute() or sessions.name != "sessions" or ".." in sessions.parts:
            return {}
        path = sessions.parent / "state_5.sqlite"
        if not path.is_file() or any(is_link(p) for p in (path, *path.parents)):
            return {}
        for suffix in ("-wal", "-shm", "-journal"):
            companion = path.with_name(path.name + suffix)
            if companion.exists() and is_link(companion):
                return {}
        with closing(sqlite3.connect(path.as_uri() + "?mode=ro", uri=True, timeout=0.15)) as db:
            row = db.execute("SELECT model, reasoning_effort FROM threads WHERE id=?", (thread,)).fetchone()
        return public_mode(*row) if row else {}
    except (KeyError, TypeError, ValueError, OSError, sqlite3.Error):
        return {}
