"""Изолированные сценарии Linux. Только искусственные чаты, каталог моделей и ответы Desktop."""

import json
import sys
from pathlib import Path
from tempfile import TemporaryDirectory
import threading
import time
import unittest
from unittest.mock import patch
from uuid import uuid4

from desktop_transport import DesktopError, NativeDesktop
from linux_agent import LinuxAgent
from linux_panel import LinuxPanel
from linux_signals import receive
from test_agent import configuration, FakeRelay


class Desktop:
    """Открыт третий чат. Два других адресуются независимо. Реальных подключений и модели нет."""

    def __init__(self):
        self.allow_mutations = True
        self.version = NativeDesktop.LINUX_VERSION
        self.current, self.active, self.idle = [str(uuid4()) for _ in range(3)]
        self.context = {"callerThreadId": self.current, "cliPath": "/fixture/codex"}
        self.out = []
        self.reads = []
        self.fragment = None
        self.revealed = []
        self.result = {"accepted": True}
        self.entered = threading.Event()
        self.release = threading.Event()
        self.release.set()

    def verify(self):
        pass

    def card(self, thread):
        return {"id": thread, "hostId": "local", "kind": "codex", "projectId": "p1", "updatedAt": 1,
                "status": "idle" if thread == self.idle else "active", "model": "alpha",
                "reasoningEffort": "low" if thread == self.idle else "high"}

    def call(self, method, args, request_id=None):
        if method == "list_projects":
            return {"projects": [{"projectId": "p1", "projectKind": "local"}]}
        if method == "list_threads":
            if args["mode"] == "recent":
                return {"pinnedThreads": []}
            return {"threads": [self.card(k) for k in (self.active, self.idle, self.current)]}
        if method == "send_message_to_thread" and self.allow_mutations:
            self.out.append((request_id, args))
            return self.result
        if method != "read_thread":
            raise AssertionError("unexpected method")
        self.entered.set()
        if not self.release.wait(3):
            raise AssertionError("blocked")
        thread = args["threadId"]
        self.reads.append(args)
        if args.get("itemCursor"):
            return {"threadId": self.fragment, "turnId": "turn", "items": [
                {"id": "first", "type": "userMessage", "content": [{"type": "text", "text": "intro"}]}]}
        return {"thread": self.card(thread), "page": {}, "turns": [
            {"id": "turn", "status": "inProgress", "nextItemCursor": "chunk" if self.fragment else None,
             "items": [*self.revealed, {"type": "agentMessage", "phase": "analysis", "text": "HIDDEN"},
                       {"type": "agentMessage", "channel": "analysis", "text": "HIDDEN"},
                       {"type": "commandExecution", "text": "HIDDEN"},
                       {"type": "agentMessage", "id": "second", "text": "progress", "phase": "commentary"}]}]}


class Relay(FakeRelay):
    @property
    def connection(self):
        return self

    def close(self):
        pass


def job(thread, key):
    return {"kind": "message", "id": key, "payload": {"source": "codex", "threadId": thread, "text": key,
            "requestId": key, "attachmentIds": []}}


@unittest.skipUnless(sys.platform == "linux", "приватные отметки Linux")
class LinuxTests(unittest.TestCase):
    def setUp(self):
        temp = TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.desktop = Desktop()
        self.panel = LinuxPanel(self.desktop, {"sharedDesktopProxy": False})
        self.panel.signals = Path(temp.name)
        self.panel.models.expires = time.monotonic() + 60
        self.panel.models.rows = [{"model": "alpha", "levels": ["low", "high"]}]
        self.control, self.upload = Relay(), Relay()
        with patch("windows_agent.WindowsRelay", side_effect=[self.control, self.upload]):
            self.agent = LinuxAgent(configuration(temp.name, True), self.panel)
        self.addCleanup(self.agent.close)

    def test_stalled_read_never_blocks_two_native_messages_or_replays(self):
        d = self.desktop
        d.release.clear()
        self.addCleanup(d.release.set)
        self.control.jobs = [{"id": "view", "kind": "thread", "payload": {"threadId": d.current}}]
        self.agent.cycle()
        self.assertTrue(d.entered.wait(1))
        first, second = job(d.active, "one"), job(d.idle, "two")
        self.control.jobs = [first, second, first]
        self.agent.cycle()
        self.assertFalse(self.upload.acks)
        self.assertEqual([r["requestId"] for r in self.control.acks], ["one", "two"])
        self.assertEqual([(key, args["threadId"]) for key, args in d.out], [("one", d.active), ("two", d.idle)])
        for packet in self.control.acks:
            self.assertNotIn("queued", packet["result"])
            self.assertNotIn("steered", packet["result"])
        d.release.set()
        self.agent.reads["view"].result(timeout=1)
        self.agent.acknowledge_pending()
        self.agent.sending["view"].result(timeout=1)
        self.agent.acknowledge_pending()
        self.assertFalse(self.agent.ledger.pending())

    def test_wrong_receipt_is_uncertain_and_deduplicated(self):
        self.desktop.result = {"threadId": self.desktop.current, "accepted": True}
        request = job(self.desktop.active, "unclear")
        self.control.jobs = [request, request]
        self.agent.cycle()
        self.assertEqual(self.control.acks[0]["state"], "uncertain")
        self.assertEqual(len(self.desktop.out), 1)

    def test_preference_and_reset_never_affect_other_thread(self):
        d = self.desktop
        preference = {"model": "alpha", "effort": "high"}
        first = job(d.idle, "one")
        first["payload"]["reasoning"] = preference
        self.control.jobs = [first, job(d.active, "two"), job(d.idle, "three")]
        with patch("linux_panel.supported_levels", return_value=["high"]):
            self.agent.cycle()
        self.assertEqual([args.get("thinking") for _, args in d.out], ["high", None, None])
        self.assertEqual(d.out[0][1]["hostId"], "local")
        self.assertIn("model_choice", self.agent.capabilities)
        self.assertNotIn("direct_turns", self.agent.capabilities)
        with self.assertRaisesRegex(DesktopError, "effort_requires_new_turn"):
            self.panel.message(d.active, "input", "extra", preference=preference)
        with self.assertRaisesRegex(DesktopError, "thread_effort_unavailable"):
            self.panel.message(d.idle, "input", "bad", preference={**preference, "effort": "unknown"})
        self.assertEqual(len(d.out), 3)

    def test_unknown_thread_and_disabled_sender(self):
        with self.assertRaisesRegex(DesktopError, "thread_not_in_desktop_list"):
            self.panel.message("not-present", "test", "missing")
        with self.assertRaisesRegex(DesktopError, "mutation_disabled"):
            self.agent.view.message(self.desktop.idle, "test", "readonly")
        self.assertEqual(self.desktop.out, [])

    def test_fragments_are_scoped_and_filtered(self):
        d = self.desktop
        d.fragment = d.active
        page = self.panel.thread(d.active, "w-text")
        self.assertNotIn("HIDDEN", json.dumps(page))
        self.assertEqual([row["text"] for row in page["messages"]], ["intro", "progress"])
        self.assertEqual(page["messages"][1]["phase"], "commentary")
        self.assertTrue(self.panel.thread(d.active, page["revision"])["unchanged"])
        self.assertEqual(len(d.reads), 4)
        d.fragment = d.idle
        with self.assertRaisesRegex(DesktopError, "thread_scope_mismatch"):
            self.panel.thread(d.active)

    def test_signal_invalidates_only_its_own_idle_chat(self):
        d = self.desktop
        page = self.panel.thread(d.idle, "w-text")
        self.assertEqual(page["savedMode"]["effort"], "low")
        self.assertTrue(self.panel.thread(d.idle, page["revision"])["unchanged"])
        self.assertEqual(len(d.reads), 1)
        time.sleep(0.005)
        receive({"hook_event_name": "UserPromptSubmit", "session_id": d.idle}, self.panel.signals)
        self.panel.thread(d.idle, page["revision"])
        self.assertEqual(len(d.reads), 2)
        self.assertEqual(self.panel.thread(d.active)["savedMode"]["effort"], "high")
        self.assertTrue(self.panel.projects()["fastHistory"])
        self.assertEqual(len(self.panel.projects()["threadIndex"]["threads"]), 3)

    def test_idle_chat_after_write_checks_actual_history_despite_stale_metadata(self):
        """Первое чтение ещё пусто, следующее уже содержит сообщение. Статус, время и хук прежние."""
        d, view = self.desktop, self.agent.view
        page = view.thread(d.idle, "w-text")
        revision = page["revision"]
        self.assertTrue(view.thread(d.idle, revision)["unchanged"])
        self.assertEqual(len(d.reads), 1)
        self.control.jobs = [job(d.idle, "wake")]
        self.agent.cycle()
        self.assertTrue(view.thread(d.idle, revision)["unchanged"])
        d.revealed.append({"type": "functionCallOutput", "namespace": "codex_app",
                           "name": "send_message_to_thread", "id": "entry",
                           "output": {"truncated": False, "text": (
                               "<codex_delegation>\n  <source_thread_id>" + d.current +
                               "</source_thread_id>\n  <input>wake</input>\n</codex_delegation>")}})
        updated = view.thread(d.idle, revision)
        self.assertFalse(updated.get("unchanged"))
        self.assertEqual([i["text"] for i in updated["messages"]], ["wake", "progress"])
        self.assertEqual(len(d.out), 1)

    def test_fresh_window_is_scoped_and_expires_even_without_stop_hook(self):
        window = self.agent.view.recent_input
        d = self.desktop
        with patch("linux_history.time.monotonic", return_value=120):
            self.panel.recent_input.mark(d.idle)
            self.assertTrue(window.active(d.idle))
            self.assertFalse(window.active(d.active))
        with patch("linux_history.time.monotonic", return_value=151):
            self.assertFalse(window.active(d.idle))
