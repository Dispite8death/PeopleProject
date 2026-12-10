"""Неоднозначный native write: только синтетические ответы, без реальных чатов/сети."""

import json
import tempfile
import unittest
from unittest.mock import patch

from agent import Agent
from desktop_adapter import DesktopAdapter
from desktop_transport import DesktopError, NativeDesktop
from test_agent import FakeRelay, configuration


class NativeOutcomeTests(unittest.TestCase):
    def client(self, writing=True):
        return NativeDesktop({"callerThreadId": "synthetic-caller"}, allow_mutations=writing)

    def test_false_write_after_possible_effect_is_uncertain_and_not_retried(self):
        for tool in ("send_message_to_thread", "create_thread"):
            with self.subTest(tool=tool):
                native = self.client()
                effects = []
                def response(*args):
                    effects.append("possible-side-effect")
                    return {"success": False, "contentItems": [
                        {"type": "inputText", "text": "SYNTHETIC_PRIVATE_DIAGNOSTIC"}]}
                with patch.object(native, "verify"), patch.object(native, "_rpc", side_effect=response) as rpc:
                    with self.assertRaises(DesktopError) as caught:
                        native.call(tool, {"prompt": "Synthetic human input"}, "synthetic-once")
                self.assertEqual(caught.exception.code, "delivery_uncertain")
                self.assertNotIn("PRIVATE", str(caught.exception))
                self.assertEqual(effects, ["possible-side-effect"])
                self.assertEqual(rpc.call_count, 1)

    def test_false_read_remains_failed_without_exposing_native_detail(self):
        native = self.client(False)
        result = {"success": False, "contentItems": [
            {"type": "inputText", "text": "SYNTHETIC_PRIVATE_DIAGNOSTIC"}]}
        with patch.object(native, "verify"), patch.object(native, "_rpc", return_value=result):
            with self.assertRaises(DesktopError) as caught:
                native.call("list_threads", {})
        self.assertEqual(caught.exception.code, "desktop_tool_failed")
        self.assertNotIn("PRIVATE", str(caught.exception))

    def test_local_preflight_guards_still_reject_before_rpc(self):
        native = self.client(False)
        with patch.object(native, "verify") as verify, patch.object(native, "_rpc") as rpc:
            for tool, code in (("send_message_to_thread", "mutation_disabled"),
                               ("create_thread", "mutation_disabled"),
                               ("run_arbitrary_tool", "tool_not_allowed")):
                with self.subTest(tool=tool), self.assertRaisesRegex(DesktopError, code):
                    native.call(tool, {}, "synthetic-key")
        verify.assert_not_called()
        rpc.assert_not_called()

    def test_successful_write_keeps_existing_confirmed_result(self):
        native = self.client()
        result = {"success": True, "contentItems": [
            {"type": "inputText", "text": json.dumps({"threadId": "synthetic-target"})}]}
        with patch.object(native, "verify"), patch.object(native, "_rpc", return_value=result) as rpc:
            value = native.call("send_message_to_thread", {}, "synthetic-success")
        self.assertEqual(value, {"threadId": "synthetic-target"})
        rpc.assert_called_once()

    def test_native_false_is_durable_uncertain_through_agent_ack_and_replay(self):
        with tempfile.TemporaryDirectory() as directory:
            native = self.client()
            adapter, relay = DesktopAdapter(native), FakeRelay()
            agent = Agent(configuration(directory, True), adapter, relay)
            job = {"id": "synthetic-message", "kind": "message", "payload": {
                "threadId": "synthetic-target", "text": "Synthetic input",
                "attachmentIds": [], "requestId": "synthetic-message"}}
            result = {"success": False, "contentItems": [
                {"type": "inputText", "text": "SYNTHETIC_PRIVATE_DIAGNOSTIC"}]}
            try:
                with patch.object(native, "verify"), patch.object(native, "_rpc", return_value=result) as rpc:
                    with patch.object(adapter, "_known_thread", return_value={"hostId": "local"}):
                        agent.process(job)
                        envelope = agent.ledger.pending()[0][1]
                        self.assertEqual(envelope["state"], "uncertain")
                        self.assertEqual(envelope["error"]["code"], "delivery_uncertain")
                        self.assertNotIn("PRIVATE", json.dumps(envelope))
                        relay.fail_ack = True
                        with self.assertRaisesRegex(Exception, "relay_unavailable"):
                            agent.acknowledge_pending()
                        agent.process(job)
                        relay.fail_ack = False
                        agent.acknowledge_pending()
                        agent.process(job)
                    rpc.assert_called_once()
                self.assertEqual(len(relay.acks), 1)
                self.assertEqual(relay.acks[0]["state"], "uncertain")
                self.assertEqual(agent.ledger.pending(), [])
                row = agent.ledger.db.execute("SELECT state,envelope FROM receipts").fetchone()
                self.assertEqual(row["state"], "acked")
                self.assertEqual(json.loads(row["envelope"])["state"], "uncertain")
            finally:
                agent.close()


if __name__ == "__main__":
    unittest.main()
