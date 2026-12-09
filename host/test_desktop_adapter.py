"""Чистые проверки DTO/границ. Не подключаются к Codex, сети, БД и настоящим чатам."""

import json
import struct
import unittest
import stat
import os
from types import SimpleNamespace
from unittest.mock import patch

from desktop_adapter import DesktopAdapter
from desktop_transport import DesktopError, NativeDesktop


class FakeDesktop:
    def __init__(self):
        self.calls = []
        self.rows = [{"id": "t1", "kind": "codex", "title": "Пример", "hostId": "local",
                      "cwd": "/project", "projectId": "p1", "status": "active",
                      "updatedAt": 42, "summary": "do not expose"},
                     {"id": "cloud", "kind": "chatgpt", "title": "private cloud"}]
        self.items = [
            {"id": "u", "type": "userMessage", "content": [{"type": "text", "text": "Привет"}]},
            {"id": "a", "type": "agentMessage", "text": "Ответ", "phase": "final_answer"},
            {"id": "r", "type": "reasoning", "summary": ["never expose"]},
            {"id": "s", "type": "system", "text": "secret instructions"},
            {"id": "c", "type": "commandExecution", "aggregatedOutput": "token"}]

    def call(self, tool, arguments, request_id=None):
        self.calls.append((tool, arguments, request_id))
        if tool == "list_projects":
            return {"projects": [{"projectId": "p1", "projectKind": "local", "label": "Demo",
                                  "path": "/project"}, {"projectId": "c", "projectKind": "chatgpt"}]}
        if tool == "list_threads":
            return {"threads": self.rows, "pinnedThreads": self.rows[:1]}
        if tool == "read_thread":
            return {"thread": {**self.rows[0], "status": {"type": "active", "activeFlags": []}},
                    "turns": [{"startedAt": 12, "items": self.items}],
                    "page": {"nextCursor": "older", "hasMore": True}}
        return {"threadId": "new1", "internal": "must not expose"}


class AdapterTests(unittest.TestCase):
    def setUp(self):
        self.desktop = FakeDesktop()
        self.adapter = DesktopAdapter(self.desktop)

    def test_projects_are_local_and_narrow(self):
        self.assertEqual(self.adapter.projects()["projects"], [{"id": "p1", "name": "Demo", "cwd": "/project"}])

    def test_thread_list_deduplicates_and_excludes_cloud_and_summary(self):
        result = self.adapter.threads()
        self.assertEqual(len(result["threads"]), 1)
        self.assertNotIn("summary", result["threads"][0])
        self.assertEqual(self.adapter.threads("other")["threads"], [])

    def test_messages_strip_reasoning_system_and_tools(self):
        result = self.adapter.thread("t1")
        self.assertEqual([m["role"] for m in result["messages"]], ["user", "assistant"])
        self.assertEqual([m["text"] for m in result["messages"]], ["Привет", "Ответ"])
        self.assertNotIn("secret", json.dumps(result))
        self.assertTrue(result["hasMore"])
        self.assertFalse(result["approvalsSupported"])

    def test_turns_are_chronological_and_items_keep_user_assistant_order(self):
        original = self.desktop.call
        def response(tool, arguments, request_id=None):
            result = original(tool, arguments, request_id)
            if tool == "read_thread":
                result["page"]["order"] = "newest_first"
                result["turns"] = [{"startedAt": 20, "items": [
                    {"id": "u2", "type": "userMessage", "content": [{"type": "text", "text": "q2"}]},
                    {"id": "a2", "type": "agentMessage", "text": "a2"}]},
                    {"startedAt": 10, "items": [
                    {"id": "u1", "type": "userMessage", "content": [{"type": "text", "text": "q1"}]},
                    {"id": "a1", "type": "agentMessage", "text": "a1"}]}]
            return result
        with patch.object(self.desktop, "call", side_effect=response):
            result = self.adapter.thread("t1")
        self.assertEqual([m["id"] for m in result["messages"]], ["u1", "a1", "u2", "a2"])
        self.assertEqual([m["createdAt"] for m in result["messages"]], [10, 10, 20, 20])
        self.assertEqual(result["messageOrder"], "oldest_first")
        self.assertEqual(result["timestampUnit"], "seconds")

    def test_unknown_or_stale_thread_does_not_call_read(self):
        self.adapter.threads()
        self.desktop.rows = []
        with self.assertRaisesRegex(DesktopError, "thread_not_in_desktop_list"):
            self.adapter.thread("t1")
        self.assertFalse(any(c[0] == "read_thread" for c in self.desktop.calls))

    def test_cloud_id_blocked(self):
        with self.assertRaisesRegex(DesktopError, "thread_not_in_desktop_list"):
            self.adapter.thread("cloud")

    def test_write_default_denied_before_connection(self):
        client = NativeDesktop({})
        with self.assertRaisesRegex(DesktopError, "mutation_disabled"):
            client.call("send_message_to_thread", {}, "id")

    def test_unlisted_tool_always_denied(self):
        client = NativeDesktop({}, allow_mutations=True)
        with self.assertRaisesRegex(DesktopError, "tool_not_allowed"):
            client.call("run_terminal", {})

    def test_attachment_jobs_require_materialization(self):
        with self.assertRaisesRegex(DesktopError, "attachments_require_local_materialization"):
            self.adapter.dispatch("message", {"attachmentIds": ["x"]}, "a")

    def test_write_response_never_leaks_raw_result(self):
        self.assertEqual(self.adapter.message("t1", "hello", "stable-1"),
                         {"threadId": "t1", "accepted": True})
        tool, args, request_id = self.desktop.calls[-1]
        self.assertEqual((tool, args["hostId"], request_id),
                         ("send_message_to_thread", "local", "stable-1"))

    def test_new_thread_selects_local_not_worktree(self):
        result = self.adapter.new_thread("p1", "human prompt", "stable-2")
        self.assertEqual(result["threadId"], "new1")
        self.assertNotIn("internal", result)
        self.assertEqual(self.desktop.calls[-1][1]["target"]["environment"], {"type": "local"})

    def test_queued_create_without_confirmed_thread_id_is_uncertain(self):
        original = self.desktop.call
        def queued(tool, arguments, request_id=None):
            if tool == "create_thread":
                return {"clientThreadId": "pending-setup", "status": "queued"}
            return original(tool, arguments, request_id)
        with patch.object(self.desktop, "call", side_effect=queued) as call:
            with self.assertRaisesRegex(DesktopError, "delivery_uncertain"):
                self.adapter.new_thread("p1", "Synthetic prompt", "once-only")
        self.assertEqual(sum(c.args[0] == "create_thread" for c in call.call_args_list), 1)

    def test_invalid_prompt_never_calls_write(self):
        for text in (None, " ", "x" * 100001):
            with self.assertRaisesRegex(DesktopError, "invalid_prompt"):
                self.adapter.message("t1", text, "key")
        self.assertFalse(any(c[0] == "send_message_to_thread" for c in self.desktop.calls))


class TransportTests(unittest.TestCase):
    def test_socket_inode_change_blocks_even_cached_verified_client(self):
        client = NativeDesktop({"socketPath": "/tmp/codex-app-tools/fixture.sock",
                                "socketIdentity": [1, 2]})
        client.verified = True
        info = SimpleNamespace(st_mode=stat.S_IFSOCK | 0o600, st_uid=os.getuid(), st_dev=1, st_ino=999)
        with patch("desktop_transport.Path.lstat", return_value=info):
            with self.assertRaisesRegex(DesktopError, "desktop_socket_changed"):
                client.verify()

    def test_changed_cli_identity_blocks_before_subprocess_or_connect(self):
        context = {"socketPath": "/tmp/codex-app-tools/fixture.sock", "socketIdentity": [1, 2],
                   "cliPath": "/fake-cli", "pluginPath": "/fake-plugin", "cliIdentity": [1, 2, 3, 4]}
        client = NativeDesktop(context)
        client.verified = True
        info = SimpleNamespace(st_mode=stat.S_IFSOCK | 0o600, st_uid=os.getuid(), st_dev=1, st_ino=2)
        with patch("desktop_transport.Path.lstat", return_value=info):
            with patch.object(client, "_file_identity", return_value=[9, 9, 9, 9]):
                with self.assertRaisesRegex(DesktopError, "desktop_cli_changed"):
                    client.verify()

    def test_malformed_success_after_write_is_uncertain(self):
        client = NativeDesktop({}, allow_mutations=True)
        with patch.object(client, "verify"):
            with patch.object(client, "_rpc", return_value={"success": True, "contentItems": []}):
                client.context["callerThreadId"] = "fixture"
                with self.assertRaisesRegex(DesktopError, "delivery_uncertain"):
                    client.call("send_message_to_thread", {}, "once")

    def _exchange(self, response, writing=False):
        if response is None:
            wire = bytearray()
        else:
            data = json.dumps(response).encode()
            wire = bytearray(struct.pack("<I", len(data)) + data)
        class FakeSocket:
            def __enter__(self): return self
            def __exit__(self, *args): pass
            def settimeout(self, value): pass
            def connect(self, path): pass
            def sendall(self, data):
                length = struct.unpack("<I", data[:4])[0]
                assert length == len(data) - 4
                assert json.loads(data[4:])["method"] == "tools/call"
            def recv(self, size):
                length = min(3, size, len(wire))
                value = bytes(wire[:length])
                del wire[:length]
                return value
        with patch("desktop_transport.socket.socket", return_value=FakeSocket()):
            return NativeDesktop({"socketPath": "unused"})._rpc("tools/call", {}, writing)

    def test_fragmented_native_frames(self):
        self.assertEqual(self._exchange({"id": 1, "jsonrpc": "2.0", "result": {"ok": True}}), {"ok": True})

    def test_write_disconnect_is_uncertain_and_not_retried(self):
        with self.assertRaisesRegex(DesktopError, "delivery_uncertain"):
            self._exchange(None, writing=True)

    def test_read_disconnect_is_unavailable(self):
        with self.assertRaisesRegex(DesktopError, "desktop_unavailable"):
            self._exchange(None)

    def test_wrong_response_id_is_rejected(self):
        with self.assertRaisesRegex(DesktopError, "invalid_desktop_response"):
            self._exchange({"id": 999, "jsonrpc": "2.0", "result": {}})

    def test_transport_error_text_is_not_exposed(self):
        with self.assertRaisesRegex(DesktopError, "desktop_request_rejected"):
            self._exchange({"id": 1, "jsonrpc": "2.0", "error": {"code": 1, "message": "secret"}})


if __name__ == "__main__":
    unittest.main()
