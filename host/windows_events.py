"""Новые публичные реплики из доверенных событий Desktop. Хранилище принадлежит только мосту."""

import hashlib
import os
import ntpath
import sqlite3
import time
from contextlib import contextmanager
from uuid import UUID

from desktop_transport import DesktopError
from windows_messages import visible_text
from windows_previews import stored_prompt
from private_files import assert_private, ensure_private_directory, open_private_new, read_private_json


class EventHistory:
    """Отдельная БД панели. Область чтения каждый раз проверяет текущий каталог и локальный выбор."""

    def __init__(self, catalog):
        self.catalog = catalog
        self.path = catalog.root / "visible-events.sqlite3"
        self.policy = catalog.root / "event-scope.private.json"

    @contextmanager
    def database(self):
        """Транзакции SQLite разделяют одновременные вызовы hooks и чтение из веб-панели."""
        ensure_private_directory(self.catalog.root)
        try:
            os.close(open_private_new(self.path))
        except FileExistsError:
            pass
        assert_private(self.path)
        db = sqlite3.connect(self.path, timeout=3)
        db.row_factory = sqlite3.Row
        try:
            with db:
                db.execute("CREATE TABLE IF NOT EXISTS events(seq INTEGER PRIMARY KEY AUTOINCREMENT, "
                           "source TEXT, thread TEXT, turn TEXT, role TEXT, text TEXT, created REAL, "
                           "UNIQUE(source, thread, turn, role))")
                db.execute("CREATE INDEX IF NOT EXISTS events_page ON events(source, thread, seq)")
                db.execute("CREATE TABLE IF NOT EXISTS discovered(thread TEXT PRIMARY KEY, project TEXT, cwd TEXT, title TEXT)")
                db.execute("CREATE TABLE IF NOT EXISTS pending(id TEXT PRIMARY KEY, thread TEXT, text TEXT, "
                           "created REAL, accepted INTEGER)")
                yield db
        finally:
            db.close()

    def in_scope(self, card):
        """Пропускает только карточки прямо разрешённых проектных и внепроектных чатов."""
        if not self.policy.exists():
            return False
        policy = read_private_json(self.policy)
        if card["source"] != "codex":
            return False
        return card["id"] in policy.get("threadIds", []) or card["projectId"] in self.roots(policy)

    def roots(self, policy):
        """Собирает выбранные локальные корни, включая проекты, созданные владельцем из панели."""
        projects, _ = self.catalog.cards("projects", "codex")
        selected = {p["id"]: p["cwd"] for p in projects if p["id"] in policy.get("projectIds", [])}
        registered = self.catalog.root.parent / "windows-projects.private.json"
        if registered.exists():
            selected.update({p["id"]: p["cwd"] for p in read_private_json(registered)["projects"]
                             if p["id"] in policy.get("projectIds", [])})
        return selected

    def discover(self, event):
        """Признаёт новый локальный чат по штатному событию в известном проекте; файлы Codex не открывает."""
        if not self.policy.exists() or event["hook_event_name"] != "UserPromptSubmit":
            return None
        try:
            thread = str(UUID(event["session_id"]))
        except (ValueError, TypeError):
            return None
        policy = read_private_json(self.policy)
        cwd, session_path = event.get("cwd"), event.get("transcript_path")
        if not isinstance(cwd, str) or not isinstance(session_path, str):
            return None
        root = ntpath.normcase(ntpath.normpath(policy["sessionDirectory"])) + "\\"
        if not ntpath.normcase(ntpath.normpath(session_path)).startswith(root):
            return None
        matches = [p for p, path in self.roots(policy).items() if path and ntpath.normcase(path) == ntpath.normcase(cwd)]
        if len(matches) != 1:
            return None
        title = " ".join(visible_text(event["prompt"]).split())[:120]
        return {"id": thread, "source": "codex", "projectId": matches[0], "cwd": cwd, "title": title}

    def discovered(self, source):
        """Новые чаты остаются доступны только в разрешённых проектах Codex."""
        if source != "codex" or not self.path.exists() or not self.policy.exists():
            return []
        allowed = self.roots(read_private_json(self.policy))
        with self.database() as db:
            return [{"id": r["thread"], "source": source, "projectId": r["project"], "cwd": r["cwd"],
                     "title": r["title"]} for r in db.execute("SELECT * FROM discovered") if r["project"] in allowed]

    def receive(self, event):
        """Копирует один текст из одобренного события; transcript_path и tool outputs не используются."""
        if event.get("agent_id") or event.get("agent_type"):
            return False
        name = event.get("hook_event_name")
        fields = {"UserPromptSubmit": ("user", "prompt"), "Stop": ("assistant", "last_assistant_message")}
        if name not in fields:
            return False
        role, field = fields[name]
        thread, turn, text = event.get("session_id"), event.get("turn_id"), event.get(field)
        if not all(isinstance(s, str) and s.strip() for s in (thread, turn, text)) or len(turn) > 200:
            return False
        cards = [c for source in ("codex", "chatgpt") for c in self.catalog.cards("threads", source)[0]
                 if c["id"] == thread]
        created = None
        if not cards:
            cards = [c for c in self.discovered("codex") if c["id"] == thread]
        if not cards:
            created = self.discover(event)
            if created:
                cards = [created]
        if len(cards) != 1 or not self.in_scope(cards[0]):
            return False
        source = cards[0]["source"]
        if role == "user":
            text = stored_prompt(text)
        with self.database() as db:
            if created:
                db.execute("INSERT OR IGNORE INTO discovered VALUES(?,?,?,?)",
                           (thread, created["projectId"], created["cwd"], created["title"]))
            if role == "user":
                first = db.execute("SELECT text FROM events WHERE source=? AND thread=? AND turn=? AND role=?",
                                   (source, thread, turn, role)).fetchone()
                if first is not None and first["text"] != text[:64000]:
                    turn += "/" + hashlib.sha256(text.encode()).hexdigest()
            if role == "user" and not db.execute("SELECT 1 FROM events WHERE source=? AND thread=? AND turn=? "
                    "AND role=?", (source, thread, turn, role)).fetchone():
                db.execute("DELETE FROM pending WHERE id=(SELECT id FROM pending WHERE thread=? AND text=? "
                           "ORDER BY created LIMIT 1)", (thread, event[field]))
            db.execute("INSERT INTO events(source,thread,turn,role,text,created) VALUES(?,?,?,?,?,?) "
                       "ON CONFLICT(source,thread,turn,role) DO UPDATE SET text=excluded.text",
                       (source, thread, turn, role, text[:64000], time.time()))
            self.trim(db, source, thread)
        return True

    @staticmethod
    def trim(db, source, thread):
        """Оставляет последние 200 публичных событий по времени их появления в Desktop."""
        db.execute("DELETE FROM events WHERE seq IN (SELECT seq FROM events WHERE source=? AND thread=? "
                   "ORDER BY created DESC,seq DESC LIMIT -1 OFFSET 200)", (source, thread))

    def updates(self, source):
        """Возвращает только время последнего события для сортировки карточек."""
        if not self.path.exists() or not self.policy.exists():
            return {}
        with self.database() as db:
            rows = db.execute("SELECT thread,MAX(created) FROM events WHERE source=? GROUP BY thread", (source,))
            return dict(rows)

    def page(self, card, cursor=None):
        """Стабильный курсор по seq. Самая старая страница ведёт к первоначальному снимку."""
        source, thread = card["source"], card["id"]
        if cursor is None and source == "codex":
            from windows_commentary import sync
            sync(self, card)
        if cursor == "imported" or not self.path.exists() or not self.in_scope(card):
            return self.catalog.page(thread, source)
        before = 2 ** 63 - 1
        if cursor is not None:
            if not isinstance(cursor, str) or not cursor.startswith("ev-") or not cursor[3:].isascii() or not cursor[3:].isdigit() or len(cursor) > 22:
                raise DesktopError("invalid_cursor")
            before = min(before, int(cursor[3:]))
        with self.database() as db:
            boundary = db.execute("SELECT created FROM events WHERE source=? AND thread=? AND seq=?",
                                  (source, thread, before)).fetchone() if cursor else None
            stamp = boundary[0] if boundary else (0 if cursor else float("inf"))
            rows = list(db.execute("SELECT * FROM events WHERE source=? AND thread=? AND (created,seq)<(?,?) "
                                   "ORDER BY created DESC,seq DESC LIMIT 9", (source, thread, stamp, before)))
        if not rows:
            try:
                return self.catalog.page(thread, source)
            except DesktopError as error:
                if error.code not in ("windows_history_not_synchronized", "thread_not_in_desktop_list"):
                    raise
            return {"thread": card, "messages": [], "nextCursor": None, "snapshot": False}
        page = rows[:8]
        messages = [self.message(row) for row in reversed(page)]
        following = "ev-" + str(page[-1]["seq"]) if len(rows) > 8 else None
        if following is None and (self.catalog.root / f"{source}-{thread}.private.json").exists():
            following = "imported"
        return {"thread": card, "messages": messages, "nextCursor": following, "hasMore": bool(following),
                "asOf": rows[0]["created"], "snapshot": False, "pendingInputs": [], "approvalsSupported": False}

    @staticmethod
    def message(row):
        """Возвращает стабильный ID события и видимые поля сообщения."""
        key = (row["thread"] + "/" + row["turn"] + "/" + row["role"]).encode()
        return {"id": "ev-" + hashlib.sha256(key).hexdigest(), "role": row["role"],
                **({"phase": "commentary"} if row["turn"].startswith("commentary/") else {}),
                "text": row["text"], "createdAt": row["created"]}
