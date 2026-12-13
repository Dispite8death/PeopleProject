"""Проверяет чтение настроек чата на искусственном индексе, без конфигурации владельца."""

from contextlib import closing
import sqlite3
import unittest
from unittest.mock import patch
from uuid import uuid4

from private_files import atomic_private_json
import test_windows_events as fixtures
from windows_history_delivery import history
from windows_mode import public_mode, saved_mode


class ModeTests(unittest.TestCase):
    def setUp(self):
        """Создаёт разрешённую карточку и отдельный временный каталог с пробелами в пути."""
        fixtures.EventTests.setUp(self)
        self.events.receive(self.event)
        self.card = self.catalog.known(self.chat, "codex")
        root = self.catalog.root / "Codex #1"
        root.mkdir()
        self.index = root / "state_5.sqlite"
        atomic_private_json(self.events.policy, {"threadIds": [self.chat], "sessionDirectory": str(root / "sessions")})

    def test_only_selected_fields_and_revision(self):
        """Даже без нового текста смена уровня должна изменить версию страницы."""
        with closing(sqlite3.connect(self.index)) as db:
            db.execute("PRAGMA journal_mode=WAL")
            db.execute("CREATE TABLE threads(id TEXT PRIMARY KEY,model TEXT,reasoning_effort TEXT,private_data TEXT)")
            db.execute("INSERT INTO threads VALUES(?, 'other', 'low', 'secret')", (str(uuid4()),))
            db.execute("INSERT INTO threads VALUES(?, 'gpt-test', 'xhigh', 'secret')", (self.chat,))
            db.commit()
            first = history(self.events, self.card, "w-text")
            self.assertEqual(first["savedMode"], {"model": "gpt-test", "effort": "xhigh"})
            self.assertNotIn("secret", str(first))
            self.assertTrue(history(self.events, self.card, first["revision"])["unchanged"])
            db.execute("UPDATE threads SET reasoning_effort='ultra' WHERE id=?", (self.chat,))
            db.commit()
            new = history(self.events, self.card, first["revision"])
            self.assertEqual(new["savedMode"]["effort"], "ultra")
            self.assertNotEqual(first["revision"], new["revision"])
            self.assertEqual(first["messages"], new["messages"])
            db.execute("DELETE FROM threads WHERE id=?", (self.chat,))
            db.commit()
            self.assertEqual(saved_mode(self.events, self.card), {})

    def test_no_other_chat_or_service(self):
        """Запрос вне разрешённой области не должен открывать индекс."""
        with patch("windows_mode.sqlite3.connect") as connect:
            for override in ({"source": "chatgpt"}, {"id": str(uuid4())}, {"id": "../fake"}):
                self.assertEqual(saved_mode(self.events, {**self.card, **override}), {})
            connect.assert_not_called()

    def test_unavailable_index(self):
        """Пропуск или смена схемы не создаёт базу и не блокирует историю."""
        self.assertEqual(saved_mode(self.events, self.card), {})
        self.assertFalse(self.index.exists())
        with closing(sqlite3.connect(self.index)) as db:
            db.execute("CREATE TABLE threads(id TEXT PRIMARY KEY,model TEXT)")
        page = history(self.events, self.card, "w-text")
        self.assertEqual(page["savedMode"], {})
        self.assertEqual(page["messages"][0]["text"], "первый запрос")
        self.assertEqual(public_mode("model", None), {"model": "model"})
        self.assertEqual(public_mode(None, "medium"), {"effort": "medium"})
        self.assertEqual(public_mode("private text", "a/b"), {})
