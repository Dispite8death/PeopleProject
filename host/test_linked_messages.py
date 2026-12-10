"""Linked-chat история: строгий synthetic envelope и read-only pagination, без native IPC."""

import copy
import html
import json
import unittest
from unittest.mock import patch

from desktop_adapter import DesktopAdapter
from desktop_transport import DesktopError, NativeDesktop
from linked_messages import linked_input, linked_input_missing
from test_desktop_adapter import FakeDesktop


CALLER = "synthetic-caller"


def linked(text="Synthetic input", source=CALLER):
    body = ("<codex_delegation>\n  <source_thread_id>"
            + html.escape(source, quote=False) + "</source_thread_id>\n  <input>"
            + html.escape(text, quote=False) + "</input>\n</codex_delegation>")
    return {"id": "native-item", "type": "functionCallOutput", "name": "send_message_to_thread",
            "namespace": "codex_app", "output": {"text": body, "truncated": False}}


class LinkedInputTests(unittest.TestCase):
    def test_exact_envelope_decodes_once_and_preserves_html_as_literal_data(self):
        value = "<script>alert(\"synthetic\")</script> & &lt;literal&gt; 'apostrophe'\nSecond line"
        self.assertEqual(linked_input(linked(value), CALLER), value)

    def test_other_types_names_and_namespaces_never_become_chat(self):
        for key, value in (("type", "userMessage"), ("type", "dynamicToolCall"),
                           ("name", "create_thread"), ("name", "read_thread"),
                           ("namespace", "other"), ("namespace", None)):
            with self.subTest(key=key, value=value):
                item = {**linked(), key: value}
                self.assertIsNone(linked_input(item, CALLER))

    def test_source_must_equal_real_context_and_cannot_come_from_output_json(self):
        self.assertIsNone(linked_input(linked(source="foreign"), CALLER))
        for caller in (None, "", {}, "different"):
            self.assertIsNone(linked_input(linked(), caller))
        item = linked()
        item["output"]["text"] = json.dumps({"source_thread_id": CALLER, "input": "secret"})
        self.assertIsNone(linked_input(item, CALLER))

    def test_truncation_false_is_explicit_and_output_must_be_native_text_object(self):
        for output in (None, "raw", {"text": "raw"}, {"text": "raw", "truncated": None}):
            self.assertIsNone(linked_input({**linked(), "output": output}, CALLER))
        for flag in (True, 0, None, "false"):
            item = linked()
            item["output"]["truncated"] = flag
            self.assertIsNone(linked_input(item, CALLER))

    def test_warning_requires_exact_full_source_prefix_not_just_tool_name(self):
        item = linked()
        item["output"]["truncated"] = True
        item["output"]["text"] = item["output"]["text"][:-20]
        self.assertTrue(linked_input_missing(item, CALLER))
        self.assertFalse(linked_input_missing(item, "foreign"))
        self.assertFalse(linked_input_missing({**item, "namespace": "other"}, CALLER))
        item["output"]["text"] = "<codex_delegation>\n  <source_thread_id>syn"
        self.assertFalse(linked_input_missing(item, CALLER))
        self.assertFalse(linked_input_missing(linked(), CALLER))

    def test_canonical_escape_keeps_apostrophes_and_quotes_in_source(self):
        caller = "synthetic<&>'\""
        self.assertEqual(linked_input(linked("Text ' \" & <tag>", caller), caller), "Text ' \" & <tag>")

    def test_partial_noncanonical_nested_and_multiple_envelopes_are_rejected(self):
        canonical = linked()["output"]["text"]
        texts = [canonical[:-1], "prefix" + canonical, canonical + "suffix", canonical + canonical,
                 canonical.replace("\n", "\r\n"), canonical.replace("Synthetic input", "<b>raw</b>"),
                 canonical.replace("Synthetic input", "&copy;"), canonical.replace("</input>", "</other>"),
                 canonical.replace("Synthetic input", "x<input>nested</input>"),
                 canonical.replace("Synthetic input", "x" * 200001)]
        for text in texts:
            with self.subTest(length=len(text)):
                item = linked()
                item["output"]["text"] = text
                self.assertIsNone(linked_input(item, CALLER))


class HistoryProjectionTests(unittest.TestCase):
    def setUp(self):
        self.native = FakeDesktop()
        self.native.context = {"callerThreadId": CALLER}
        self.adapter = DesktopAdapter(self.native)

    def response(self, params, items=None, kind="codex"):
        return {"thread": {"id": "t1", "kind": kind}, "page": {"nextCursor": "older", "hasMore": True},
                "turns": [{"startedAt": 12, "items": items if items is not None else [linked()]}]}

    def read(self, callback, source="codex"):
        def dispatch(tool, params, request_id=None):
            self.assertEqual(tool, "read_thread")
            return callback(params)
        with patch.object(self.adapter, "_known_thread", return_value={"hostId": "local"}):
            with patch.object(self.native, "call", side_effect=dispatch) as call:
                value = self.adapter.thread("t1", cursor="same-cursor", source=source)
        return value, call

    def test_linked_message_keeps_item_id_time_origin_and_excludes_other_outputs(self):
        foreign = linked("foreign secret", "other-source")
        tool = {"id": "tool", "type": "commandExecution", "output": {"text": "tool secret"}}
        ordinary = {"id": "u", "type": "userMessage", "content": [{"type": "text", "text": "plain"}]}
        value, call = self.read(lambda p: self.response(p, [ordinary, linked("<b>literal</b>"), foreign, tool]))
        self.assertEqual(value["messages"], [
            {"id": "u", "role": "user", "text": "plain", "createdAt": 12},
            {"id": "native-item", "role": "user", "text": "<b>literal</b>",
             "createdAt": 12, "origin": "linked_chat"}])
        self.assertNotIn(CALLER, json.dumps(value))
        self.assertNotIn("secret", json.dumps(value))
        self.assertFalse(value["missingLinkedMessages"])
        self.assertEqual(call.call_args.args[1]["turnLimit"], 3)
        self.assertTrue(call.call_args.args[1]["includeOutputs"])
        self.assertEqual(call.call_count, 1)

    def test_known_source_truncated_input_warns_without_releasing_partial_text(self):
        item = linked("PRIVATE_PARTIAL_BODY")
        item["output"]["truncated"] = True
        item["output"]["text"] = item["output"]["text"][:-10]
        value, _ = self.read(lambda p: self.response(p, [item]))
        self.assertTrue(value["missingLinkedMessages"])
        self.assertEqual(value["messages"], [])
        self.assertNotIn("PRIVATE", json.dumps(value))

    def test_proven_size_fallback_keeps_cursor_and_actual_pagination(self):
        calls = []
        def response(params):
            calls.append(copy.deepcopy(params))
            if len(calls) == 1:
                raise DesktopError("native_history_too_large")
            return self.response(params)
        value, _ = self.read(response)
        self.assertEqual([(p["turnLimit"], p["includeOutputs"]) for p in calls], [(3, True), (1, True)])
        self.assertEqual([p["cursor"] for p in calls], ["same-cursor", "same-cursor"])
        self.assertEqual([p["hostId"] for p in calls], ["local", "local"])
        self.assertEqual(value["nextCursor"], "older")
        self.assertTrue(value["hasMore"])
        self.assertFalse(value["missingLinkedMessages"])

    def test_single_turn_oversize_uses_false_one_with_explicit_warning(self):
        calls = []
        def response(params):
            calls.append(copy.deepcopy(params))
            if params["includeOutputs"]:
                raise DesktopError("native_history_too_large")
            # Even an unexpected output from a false read is not imported.
            return self.response(params)
        value, _ = self.read(response)
        self.assertEqual([(p["turnLimit"], p["includeOutputs"]) for p in calls],
                         [(3, True), (1, True), (1, False)])
        self.assertTrue(value["missingLinkedMessages"])
        self.assertEqual(value["messages"], [])
        self.assertEqual(value["nextCursor"], "older")

    def test_unrelated_native_failure_is_not_hidden_or_retried(self):
        with patch.object(self.adapter, "_known_thread", return_value={}):
            with patch.object(self.native, "call", side_effect=DesktopError("desktop_tool_failed")) as call:
                with self.assertRaisesRegex(DesktopError, "desktop_tool_failed"):
                    self.adapter.thread("t1")
        self.assertEqual(call.call_count, 1)

    def test_even_false_one_failure_propagates_without_infinite_retries(self):
        with patch.object(self.adapter, "_known_thread", return_value={}):
            with patch.object(self.native, "call", side_effect=DesktopError("native_history_too_large")) as call:
                with self.assertRaisesRegex(DesktopError, "native_history_too_large"):
                    self.adapter.thread("t1")
        self.assertEqual(call.call_count, 3)

    def test_chatgpt_keeps_false_ten_and_does_not_import_linked_outputs(self):
        value, call = self.read(lambda p: self.response(p, kind="chatgpt"), "chatgpt")
        self.assertEqual(value["messages"], [])
        self.assertFalse(value["missingLinkedMessages"])
        self.assertEqual(call.call_args.args[1]["turnLimit"], 10)
        self.assertFalse(call.call_args.args[1]["includeOutputs"])
        self.assertEqual(call.call_count, 1)


class NativeSizeErrorTests(unittest.TestCase):
    def result(self, text):
        return {"success": False, "contentItems": [{"type": "inputText", "text": text}]}

    def failure(self, tool, text):
        native = NativeDesktop({"callerThreadId": CALLER}, allow_mutations=True)
        with patch.object(native, "verify"), patch.object(native, "_rpc", return_value=self.result(text)):
            with self.assertRaises(DesktopError) as caught:
                native.call(tool, {}, "synthetic-key")
        return caught.exception.code

    def test_exact_public_size_error_is_recognized_only_for_read_thread(self):
        self.assertEqual(self.failure("read_thread", NativeDesktop.HISTORY_TOO_LARGE), "native_history_too_large")
        self.assertEqual(self.failure("list_threads", NativeDesktop.HISTORY_TOO_LARGE), "desktop_tool_failed")
        self.assertEqual(self.failure("send_message_to_thread", NativeDesktop.HISTORY_TOO_LARGE), "delivery_uncertain")

    def test_partial_or_echoed_error_is_not_confused_with_proven_size_category(self):
        for text in (NativeDesktop.HISTORY_TOO_LARGE + " private", "too large", "unrelated secret"):
            self.assertEqual(self.failure("read_thread", text), "desktop_tool_failed")


if __name__ == "__main__":
    unittest.main()
