"""Проверяет синхронизацию, выбор проекта и отправку без доступа к реальным перепискам."""

import asyncio
from pathlib import Path
import tempfile
from types import SimpleNamespace
import unittest
from unittest.mock import patch
from uuid import uuid4

from desktop_transport import DesktopError
from private_files import atomic_private_json, ensure_private_directory
from windows_catalog import Catalog
from windows_events import EventHistory
from windows_live_catalog import LiveCatalog
from windows_panel import WindowsPanel
from windows_queue import queue_message


class EventTests(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        root = Path(tmp.name) / "state"
        ensure_private_directory(root)
        self.catalog = Catalog(root)
        self.chat = str(uuid4())
        self.work = str(uuid4())
        self.catalog.import_index({"projects": [{"projectId": "p", "projectKind": "local", "path": r"D:\ReposAI\one"}],
                                  "threads": [{"id": self.chat, "kind": "codex", "projectId": "p"},
                                              {"id": self.work, "kind": "chatgpt", "isWork": True}]})
        self.events = EventHistory(self.catalog)
        atomic_private_json(self.events.policy, {"projectIds": ["p"], "sessionDirectory": r"C:\test\sessions"})
        self.event = {"session_id": self.chat, "turn_id": "turn", "hook_event_name": "UserPromptSubmit",
                      "prompt": "первый запрос", "cwd": r"D:\ReposAI\one", "transcript_path": r"C:\test\sessions\new.jsonl"}

    def test_live_answer_and_retry_use_same_selected_chat(self):
        for _ in range(2):
            self.events.receive(self.event)
            self.events.receive({**self.event, "hook_event_name": "Stop", "last_assistant_message": "ответ"})
        card = self.catalog.known(self.chat, "codex")
        self.assertEqual([m["text"] for m in self.events.page(card)["messages"]], ["первый запрос", "ответ"])
        self.assertTrue(self.events.updates("codex"))
        self.assertFalse(self.events.page(card)["snapshot"])

    def test_distinct_user_inputs_in_one_active_turn_are_retained(self):
        self.events.receive(self.event)
        for _ in range(2):
            self.events.receive({**self.event, "prompt": "уточнение"})
        messages = self.events.page(self.catalog.known(self.chat, "codex"))["messages"]
        self.assertEqual([m["text"] for m in messages], ["первый запрос", "уточнение"])

    def test_new_local_chat_stays_in_selected_project(self):
        new = str(uuid4())
        for change in ({"cwd": r"D:\other"}, {"transcript_path": r"C:\other\log"}, {"agent_id": "child"}):
            self.assertFalse(self.events.receive({**self.event, "session_id": new, **change}))
        self.assertFalse(self.events.receive({**self.event, "session_id": self.work}))
        self.assertTrue(self.events.receive({**self.event, "session_id": new}))
        self.events.receive({**self.event, "session_id": new, "hook_event_name": "Stop", "last_assistant_message": "ответ"})
        panel = WindowsPanel.__new__(WindowsPanel)
        panel.catalog, panel.events, panel.proxy = self.catalog, self.events, None
        page = panel.dispatch("threads", {"projectId": "p"}, "read")
        self.assertIn(new, [card["id"] for card in page["threads"]])
        self.assertEqual(panel.dispatch("threads", {"projectId": "other"}, "read")["threads"], [])
        self.assertEqual(panel.dispatch("thread", {"threadId": new}, "read")["messages"][-1]["text"], "ответ")

    def test_pagination_preserves_imported_baseline(self):
        self.catalog.import_page({"threadId": self.chat, "source": "codex", "messages": [
            {"id": "old", "role": "assistant", "text": "раньше"}]})
        card = self.catalog.known(self.chat, "codex")
        for n in range(10):
            self.events.receive({**self.event, "turn_id": str(n), "prompt": str(n)})
        latest = self.events.page(card)
        self.events.receive({**self.event, "turn_id": "more", "prompt": "новый"})
        older = self.events.page(card, latest["nextCursor"])
        self.assertEqual([m["text"] for m in older["messages"]], ["0", "1"])
        self.assertEqual(self.events.page(card, older["nextCursor"])["messages"][0]["text"], "раньше")
        with self.assertRaisesRegex(DesktopError, "invalid_cursor"):
            self.events.page(card, "arbitrary")

    def test_real_queue_receipt_must_reference_selected_uuid(self):
        with patch("windows_queue.subprocess.run", return_value=SimpleNamespace(returncode=0, stdout=b"ok")):
            with self.assertRaisesRegex(DesktopError, "delivery_uncertain"):
                queue_message("codex.exe", self.chat, "hello")
        output = f"Queued message msg-1 for thread {self.chat}.\n".encode()
        with patch("windows_queue.subprocess.run", return_value=SimpleNamespace(returncode=0, stdout=output)) as run:
            self.assertTrue(queue_message("codex.exe", self.chat, "--hello")["queued"])
            self.assertEqual(run.call_args.args[0][-1], "--message=--hello")


class LiveListTests(unittest.TestCase):
    def test_live_projects_and_new_threads_do_not_require_an_import(self):
        pages = [{"data": [{"id": "new", "cwd": r"d:\one", "name": "New"}], "nextCursor": "two"},
                 {"data": [{"id": "other", "cwd": r"D:\Two", "projectId": "other-p"}]}]
        async def call(_, params):
            self.assertTrue(params["currentAccountOnly"])
            return pages[int("cursor" in params)]
        proxy = SimpleNamespace(request=lambda op: asyncio.run(op(call)))
        spaces = SimpleNamespace(projects=lambda: [{"id": "first", "cwd": r"D:\One", "name": "One"}])
        live = LiveCatalog(proxy, spaces)
        self.assertEqual([p["id"] for p in live.listing(projects=True)["projects"]], ["all-windows", "first", "other-p"])
        self.assertEqual(live.listing("first")["threads"][0]["id"], "new")
        self.assertEqual(live.listing("first", "two")["threads"], [])
