"""Проверки разделения Codex/обычного ChatGPT; все desktop-вызовы синтетические."""

import unittest
from unittest.mock import patch

from agent import Agent
from desktop_adapter import DesktopAdapter, timestamp
from desktop_transport import DesktopError
from relay_client import RelayError


class DesktopFixture:
    def __init__(self):
        self.calls = []
        self.wrong_kind = False

    def call(self, tool, arguments, request_id=None):
        self.calls.append((tool, arguments, request_id))
        if tool == "list_projects":
            return {"projects": [{"projectId": "local-project", "projectKind": "local", "path": "/tmp/demo"},
                                  {"projectId": "cloud-project", "projectKind": "chatgpt", "label": "Cloud"}]}
        if tool == "list_threads":
            if arguments.get("source") == "chatgpt":
                identity = "chat-older" if arguments.get("cursor") else "chat-current"
                return {"threads": [{"id": identity, "kind": "chatgpt", "title": "Demo",
                                     "updatedAt": 1796920000.125}], "nextCursor": "page2"}
            identity = "code-older" if arguments.get("cursor") else "code-current"
            return {"threads": [{"id": identity, "kind": "codex", "hostId": "local"}], "nextCursor": "code-page2"}
        if tool == "read_thread":
            return {"thread": {"id": arguments["threadId"], "kind": "codex" if self.wrong_kind else "chatgpt",
                                "updatedAt": 1796920000.125}, "page": {"order": "newest_first"},
                    "turns": [{"startedAt": 1796920000.125, "items": [
                        {"id": "u", "type": "userMessage", "content": [{"type": "text", "text": "Question"}]},
                        {"id": "a", "type": "agentMessage", "text": "Answer"}]}]}
        return {"threadId": "chat-current", "accepted": True}


class ChatgptTests(unittest.TestCase):
    def setUp(self):
        self.desktop = DesktopFixture()
        self.adapter = DesktopAdapter(self.desktop)

    def test_chatgpt_listing_uses_existing_history_source(self):
        result = self.adapter.dispatch("threads", {"source": "chatgpt"})
        self.assertEqual(result["threads"][0]["source"], "chatgpt")
        self.assertEqual(result["nextCursor"], "page2")
        self.assertFalse(result["newThreadSupported"])
        self.assertEqual(self.desktop.calls[0][1], {"mode": "history", "source": "chatgpt", "limit": 50})

    def test_older_listing_page_can_be_read_without_losing_scope(self):
        self.adapter.threads(source="chatgpt", cursor="page2")
        result = self.adapter.thread("chat-older", source="chatgpt")
        self.assertEqual(result["thread"]["id"], "chat-older")
        self.assertEqual(self.desktop.calls[-2][1]["cursor"], "page2")

    def test_codex_listing_history_cursor_does_not_skip_nonrecent_rows(self):
        first = self.adapter.threads(source="codex")
        self.assertEqual(first["nextCursor"], "code-page2")
        self.assertEqual(self.desktop.calls[1][1], {"mode": "history", "source": "codex", "limit": 50})
        second = self.adapter.threads(source="codex", cursor=first["nextCursor"])
        self.assertEqual(second["threads"][0]["id"], "code-older")
        self.assertEqual(self.desktop.calls[-1][1]["cursor"], "code-page2")

    def test_message_refinds_older_thread_that_moved_to_first_page_after_update(self):
        self.adapter.threads(source="codex", cursor="code-page2")
        original = self.desktop.call
        def moved(tool, arguments, request_id=None):
            if tool == "list_threads":
                rows = [] if arguments.get("cursor") else [{"id": "code-older", "kind": "codex", "hostId": "local"}]
                return {"threads": rows, "nextCursor": None}
            return original(tool, arguments, request_id)
        with patch.object(self.desktop, "call", side_effect=moved):
            result = self.adapter.message("code-older", "Synthetic input", "fresh-1", source="codex")
        self.assertTrue(result["accepted"])
        self.assertEqual(self.desktop.calls[-1][0], "send_message_to_thread")
        self.assertEqual(self.desktop.calls[-1][1]["threadId"], "code-older")

    def test_chatgpt_float_seconds_and_text_only(self):
        result = self.adapter.thread("chat-current", source="chatgpt")
        self.assertEqual(result["thread"]["updatedAt"], 1796920000.125)
        self.assertEqual(result["messages"][0]["createdAt"], 1796920000.125)
        self.assertEqual([x["text"] for x in result["messages"]], ["Question", "Answer"])
        self.assertNotIn("hostId", self.desktop.calls[-1][1])

    def test_chatgpt_message_has_no_host_or_model_overrides(self):
        result = self.adapter.message("chat-current", "Human input", "human-1", source="chatgpt")
        self.assertTrue(result["accepted"])
        self.assertEqual(self.desktop.calls[-1], ("send_message_to_thread",
                         {"threadId": "chat-current", "prompt": "Human input"}, "human-1"))

    def test_cannot_send_chatgpt_id_through_codex_source(self):
        with self.assertRaisesRegex(DesktopError, "thread_not_in_desktop_list"):
            self.adapter.message("chat-current", "Not sent", "human-2")
        self.assertFalse(any(x[0] == "send_message_to_thread" for x in self.desktop.calls))

    def test_read_response_kind_mismatch_does_not_leak_text(self):
        self.desktop.wrong_kind = True
        with self.assertRaisesRegex(DesktopError, "thread_scope_mismatch"):
            self.adapter.thread("chat-current", source="chatgpt")

    def test_no_workcloud_substitution_for_new_ordinary_chatgpt(self):
        with self.assertRaisesRegex(DesktopError, "ordinary_chatgpt_create_unavailable"):
            self.adapter.new_thread("cloud-project", "No Work Cloud", "human-3", source="chatgpt")
        self.assertEqual(self.desktop.calls, [])

    def test_chatgpt_project_cannot_escape_into_codex_creation(self):
        self.adapter.projects(source="chatgpt")
        with self.assertRaisesRegex(DesktopError, "project_not_in_desktop_list"):
            self.adapter.new_thread("cloud-project", "Not local", "human-4")
        self.assertFalse(any(x[0] == "create_thread" for x in self.desktop.calls))

    def test_unknown_source_rejected(self):
        with self.assertRaisesRegex(DesktopError, "unsupported_chat_source"):
            self.adapter.dispatch("threads", {"source": "work-cloud"})
        self.assertEqual(self.desktop.calls, [])

    def test_agent_rejects_new_ordinary_and_chatgpt_attachments_before_fetch(self):
        with self.assertRaisesRegex(RelayError, "ordinary_chatgpt_create_unavailable"):
            Agent.validate("new_thread", {"source": "chatgpt"}, "id")
        with self.assertRaisesRegex(RelayError, "chatgpt_uploads_not_supported"):
            Agent.validate("message", {"source": "chatgpt", "attachmentIds": ["file"]}, "id")

    def test_nonfinite_and_boolean_timestamps_are_not_forwarded(self):
        for value in (float("nan"), float("inf"), True, {}, "123"):
            self.assertIsNone(timestamp(value))
        self.assertEqual(timestamp(1796920000.125), 1796920000.125)


if __name__ == "__main__":
    unittest.main()
