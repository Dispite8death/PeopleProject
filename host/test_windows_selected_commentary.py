"""Проверяет чтение одного явно открытого диалога на синтетических сессиях."""

from contextlib import redirect_stdout
from datetime import datetime, timezone
from io import StringIO
import json
from pathlib import Path
import sys
from tempfile import TemporaryDirectory
from types import SimpleNamespace
import unittest
from unittest.mock import patch
from uuid import UUID

from desktop_transport import DesktopError
from private_files import atomic_private_json, ensure_private_directory, read_private_json
from windows_catalog import Catalog
from windows_events import EventHistory
from windows_panel import WindowsPanel


class SelectedCommentaryTests(unittest.TestCase):
    def setUp(self):
        root = Path(self.enterContext(TemporaryDirectory()))
        state = root / "state"
        ensure_private_directory(state)
        self.catalog = Catalog(state)
        self.events = EventHistory(self.catalog)
        self.threads = [f"0191cda2-0000-7000-a000-{n:012d}" for n in range(4)]
        a, b, outside, work = self.threads
        self.catalog.import_index({
            "projects": [{"projectId": p, "projectKind": "local", "path": "D:/ReposAI/" + p}
                         for p in ("allowed", "outside")],
            "threads": [{"id": t, "kind": "chatgpt" if t == work else "codex", "isWork": t == work,
                         "projectId": "outside" if t == outside else "allowed"} for t in self.threads]})
        self.panel = WindowsPanel.__new__(WindowsPanel)
        self.panel.catalog, self.panel.events, self.panel.proxy = self.catalog, self.events, None
        self.policy = {"projectIds": ["allowed"], "assistantThreadIds": [a], "previewThreadIds": [b],
                       "sessionDirectory": str(root / "sessions")}
        atomic_private_json(self.events.policy, self.policy)
        for thread in self.threads:
            self.append(thread, "public")

    def append(self, thread, text, **attributes):
        day = datetime.fromtimestamp((UUID(thread).int >> 80) / 1000, timezone.utc)
        folder = Path(self.policy["sessionDirectory"]) / day.strftime("%Y/%m/%d")
        folder.mkdir(parents=True, exist_ok=True)
        record = {"timestamp": "2026-12-13T08:00:00Z", "type": "response_item",
                  "payload": {"type": "message", "role": "assistant", "phase": "commentary", **attributes,
                              "content": [{"type": "output_text", "text": text}]}}
        with (folder / ("rollout-test-" + thread + ".jsonl")).open("a", encoding="utf8") as stream:
            stream.write(json.dumps(record) + "\n")

    def read(self, thread, source="codex", cursor="w-text"):
        return self.panel.dispatch("thread", {"threadId": thread, "source": source, "cursor": cursor}, "test")

    def test_default_retains_only_explicit_chat(self):
        a, b, _, _ = self.threads
        for value in (None, False, "true"):
            with self.subTest(value=value):
                policy = self.policy if value is None else {**self.policy, "assistantOnSelectedRead": value}
                atomic_private_json(self.events.policy, policy)
                self.assertEqual([m["text"] for m in self.read(a)["messages"]], ["public"])
                self.assertEqual(self.read(b)["messages"], [])

    def test_only_selected_authorized_codex_history_imports_public_replies(self):
        a, b, outside, work = self.threads
        atomic_private_json(self.events.policy, {**self.policy, "assistantOnSelectedRead": True})
        self.append(b, "hidden", channel="analysis")
        self.append(b, "hidden", phase="analysis")
        self.append(b, "hidden", recipient="tool")
        self.append(b, "hidden", role="developer")
        self.panel.dispatch("threads", {"source": "codex"}, "list")
        self.assertEqual(self.events.updates("codex"), {})
        first = self.read(b)
        self.assertEqual([m["text"] for m in first["messages"]], ["public"])
        self.assertTrue(self.read(b, cursor=first["revision"])["unchanged"])
        for thread, source in ((outside, "codex"), (work, "chatgpt")):
            with self.subTest(source=source), self.assertRaisesRegex(DesktopError, "windows_history_not_synchronized"):
                self.read(thread, source)
        self.assertEqual(set(self.events.updates("codex")), {b})
        atomic_private_json(self.events.policy, self.policy)
        self.append(b, "later")
        self.assertEqual([m["text"] for m in self.read(b)["messages"]], ["public"])
        self.assertEqual([m["text"] for m in self.read(a)["messages"]], ["public"])

    def test_local_flag_round_trip_preserves_existing_scopes(self):
        with patch.object(sys, "path", [str(Path(__file__).resolve().parents[1] / "operator"), *sys.path]):
            import windows_hook_setup as setup
        config = {"windowsBackend": "web-panel", "stateDirectory": str(self.catalog.root.parent)}
        with patch.object(setup, "default_config", return_value=self.catalog.root / "config.private.json"), \
                patch.object(setup, "load", return_value=config), patch.object(setup, "os", SimpleNamespace(name="nt")), \
                redirect_stdout(StringIO()):
            for flag, value in (("--public-assistant-on-open", True), ("--no-public-assistant-on-open", False)):
                with patch.object(sys, "argv", ["setup", flag]):
                    setup.configure()
                self.assertEqual(read_private_json(self.events.policy), {**self.policy, "assistantOnSelectedRead": value})
