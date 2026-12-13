"""Проверки Windows-панели на синтетических карточках. Настоящих сообщений модели не отправляет."""

import asyncio
from pathlib import Path
import os
import tempfile
import unittest
from unittest.mock import patch

from desktop_transport import DesktopError
from private_files import ensure_private_directory
from windows_catalog import Catalog
from windows_panel import WindowsPanel
from windows_proxy import SharedDesktop
from windows_workspaces import Workspaces, directory_name


class PanelTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        state = Path(self.tmp.name) / "state"
        ensure_private_directory(state)
        self.catalog = Catalog(state)
        self.raw = {"projects": [], "threads": [
            {"id": "local", "kind": "codex"}, {"id": "work", "kind": "chatgpt", "isWork": True},
            {"id": "ordinary", "kind": "chatgpt"}, {"id": "personal", "kind": "chatgpt", "isWork": False}]}
        self.catalog.import_index(self.raw)

    def test_work_excludes_ordinary_and_isolated_from_codex(self):
        rows, _ = self.catalog.cards("threads", "chatgpt")
        self.assertEqual(["work"], [r["id"] for r in rows])
        with self.assertRaisesRegex(DesktopError, "thread_not_in_desktop_list"):
            self.catalog.known("work", "codex")
        with self.assertRaisesRegex(DesktopError, "thread_not_in_desktop_list"):
            self.catalog.known("personal", "chatgpt")

    def test_pages_only_return_public_roles_and_obey_latest_index(self):
        self.catalog.import_page({"source": "chatgpt", "threadId": "work", "limited": True, "messages": [
            {"role": "tool", "text": "omitted", "id": "t"},
            {"role": "assistant", "text": "visible", "id": "m:1", "private": "omitted"}]})
        page = self.catalog.page("work", "chatgpt")
        self.assertEqual([m["text"] for m in page["messages"]], ["visible"])
        self.assertNotIn("private", page["messages"][0])
        self.catalog.import_index({"projects": [], "threads": []})
        with self.assertRaisesRegex(DesktopError, "thread_not_in_desktop_list"):
            self.catalog.page("work", "chatgpt")

    def test_unsupported_write_never_claims_delivery(self):
        backend = WindowsPanel.__new__(WindowsPanel)
        backend.catalog, backend.proxy, backend.send_enabled = self.catalog, None, False
        for source, thread in (("codex", "local"), ("chatgpt", "work")):
            with self.assertRaisesRegex(DesktopError, "windows_live_operation_unavailable"):
                backend.dispatch("message", {"threadId": thread, "source": source, "text": "test"}, "id")

    @unittest.skipUnless(os.name == "nt", "Требуются Windows ACL и настоящие handles")
    def test_create_register_and_refuse_duplicate_in_real_ntfs_directory(self):
        base = Path(self.tmp.name) / "ReposAI"
        ensure_private_directory(base)
        config = {"baseDirectory": str(base), "stateDirectory": str(self.catalog.root.parent),
                  "allowWrites": False, "allowProjectRegistration": True}
        spaces = Workspaces(config, "codex.exe", self.catalog)
        with patch("windows_workspaces.subprocess.run") as launch:
            launch.return_value.returncode = 0
            first = spaces.register("Проект 1", "create")
            self.assertTrue((base / "Проект 1").is_dir())
            self.assertEqual(spaces.directories()["directories"][0]["projectId"], first["projectId"])
            with self.assertRaisesRegex(DesktopError, "project_directory_already_exists"):
                spaces.register("Проект 1", "create")
            self.assertEqual(launch.call_count, 1)
            self.assertEqual(launch.call_args.args[0], ["codex.exe", "app", str(base / "Проект 1")])

    def test_windows_reserved_paths_and_unicode(self):
        for name in ("nul.txt", "x.", "x ", "..", "COM¹.py", "AUX .log", "x:y", "LPT9", "a/b", "x\\y", "CONOUT$"):
            with self.subTest(name=name), self.assertRaises(DesktopError):
                directory_name(name)
        self.assertEqual("Проект 3", directory_name("Проект 3"))


class ProxyTests(unittest.TestCase):
    def run_message(self, pages, seen, preference=None):
        bridge = SharedDesktop("test")
        async def call(method, params):
            seen.append((method, params))
            reply = next(pages)
            if isinstance(reply, Exception):
                raise reply
            return reply
        bridge.request = lambda op: asyncio.run(op(call))
        return bridge.message("chosen", "test", preference)

    def test_same_connection_exact_loaded_id_and_one_turn(self):
        seen = []
        pages = iter([{"data": [{"id": "chosen", "status": {"type": "idle"}}]}, {"data": ["other"], "nextCursor": "more"},
                      {"data": ["chosen"]}, {"turn": {"id": "turn"}}])
        self.assertTrue(self.run_message(pages, seen)["accepted"])
        self.assertEqual([m for m, _ in seen], ["thread/list", "thread/loaded/list", "thread/loaded/list", "turn/start"])
        self.assertEqual(seen[-1][1]["threadId"], "chosen")

    def test_active_turn_receives_steer_and_no_start(self):
        seen = []
        pages = iter([{"data": [{"id": "chosen", "status": {"type": "active"}}]}, {"data": ["chosen"]},
                      {"data": [{"id": "running", "status": "inProgress"}]}, {"turnId": "running"}])
        self.assertTrue(self.run_message(pages, seen)["steered"])
        self.assertEqual(seen[-1], ("turn/steer", {"threadId": "chosen", "expectedTurnId": "running",
                                                   "input": [{"type": "text", "text": "test"}]}))

    def test_effort_applies_only_to_advertised_model_and_new_turn(self):
        data = {"data": [{"id": "chosen", "status": {"type": "idle"}, "model": "fixture"}]}
        catalog = {"data": [{"model": "fixture", "supportedReasoningEfforts": [{"reasoningEffort": "ultra"}]}]}
        seen = []
        pages = iter([data, {"data": ["chosen"]}, catalog, {"turn": {"id": "new"}}])
        self.run_message(pages, seen, {"model": "fixture", "effort": "ultra"})
        self.assertEqual(seen[-1][1]["effort"], "ultra")
        with self.assertRaisesRegex(DesktopError, "thread_effort_unavailable"):
            self.run_message(iter([data, {"data": ["chosen"]}, catalog]), [], {"model": "old", "effort": "ultra"})

    def test_completed_during_lookup_never_starts_a_second_turn(self):
        pages = iter([{"data": [{"id": "chosen", "status": {"type": "active"}}]}, {"data": ["chosen"]},
                      {"data": [{"id": "finished", "status": "completed"}]}])
        with self.assertRaisesRegex(DesktopError, "thread_state_changed"):
            self.run_message(pages, [])

    def test_unloaded_thread_is_never_resumed_or_written(self):
        seen = []
        with self.assertRaisesRegex(DesktopError, "thread_not_loaded_by_desktop"):
            self.run_message(iter([{"data": [{"id": "chosen", "status": {"type": "idle"}}]}, {"data": ["other"]}]), seen)
        self.assertEqual(len(seen), 2)

    def test_unknown_write_result_remains_uncertain(self):
        pages = iter([{"data": [{"id": "chosen", "status": {"type": "idle"}}]}, {"data": ["chosen"]}, BrokenPipeError()])
        with self.assertRaisesRegex(DesktopError, "delivery_uncertain"):
            self.run_message(pages, [])


if __name__ == "__main__":
    unittest.main()
