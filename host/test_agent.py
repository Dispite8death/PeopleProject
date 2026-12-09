"""Чистые проверки queue/journal/files: только временные файлы, fake relay и fake desktop."""

import hashlib
import json
import os
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch
from types import SimpleNamespace

from agent import Agent
from desktop_transport import DesktopError
from inbox import Inbox
from ledger import Ledger
from relay_client import RelayClient, RelayError, private_json


def configuration(directory, writes=False):
    return {"hostId": "test-host", "hostName": "Fixture", "allowWrites": writes,
            "stateDirectory": str(Path(directory) / "state")}


def message(identity="request1"):
    return {"id": identity, "kind": "message", "payload": {"threadId": "thread1",
            "text": "Hello", "attachmentIds": [], "requestId": identity}}


class FakeRelay:
    def __init__(self, jobs=None):
        self.jobs, self.acks, self.heartbeats = jobs or [], [], []
        self.fail_ack = False
        self.upload_calls = []
        self.data = b"Do not execute me"

    def heartbeat(self, name, capabilities): self.heartbeats.append((name, capabilities))
    def poll(self):
        jobs, self.jobs = self.jobs, []
        return {"jobs": jobs}
    def acknowledge(self, value):
        if self.fail_ack:
            raise RelayError("relay_unavailable")
        self.acks.append(value)
        return {"ok": True}
    def upload(self, identity):
        self.upload_calls.append(identity)
        return self.data, {"X-File-SHA256": hashlib.sha256(self.data).hexdigest(),
                           "X-File-Name": "..%2F..%2Fdemo.py"}


class FakeAdapter:
    def __init__(self): self.calls = []
    def dispatch(self, kind, payload, identity):
        self.calls.append((kind, payload, identity))
        return {"threadId": "thread1", "accepted": True}


class AgentTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.adapter, self.relay = FakeAdapter(), FakeRelay()
        self.agent = Agent(configuration(self.temp.name, True), self.adapter, self.relay)

    def tearDown(self):
        self.agent.close()
        self.temp.cleanup()

    def test_singleton_does_not_recover_running_instance(self):
        self.agent.ledger.claim(message())
        with self.assertRaisesRegex(RelayError, "agent_already_running"):
            Agent(configuration(self.temp.name, True), self.adapter, self.relay)
        row = self.agent.ledger.db.execute("SELECT state FROM receipts").fetchone()
        self.assertEqual(row[0], "claimed")

    def test_terminal_before_ack_and_no_command_retry_after_ack_loss(self):
        self.relay.jobs = [message()]
        self.relay.fail_ack = True
        with self.assertRaisesRegex(RelayError, "relay_unavailable"):
            self.agent.cycle()
        self.assertEqual(len(self.adapter.calls), 1)
        self.assertEqual(len(self.agent.ledger.pending()), 1)
        self.relay.fail_ack = False
        self.agent.cycle()
        self.assertEqual(len(self.adapter.calls), 1)
        self.assertEqual(len(self.relay.acks), 1)
        self.assertEqual(self.agent.ledger.pending(), [])

    def test_read_body_durable_until_http_ack_then_immediately_removed(self):
        self.relay.jobs = [{"id": "read-body", "kind": "thread", "payload": {"threadId": "thread1"}}]
        self.relay.fail_ack = True
        value = {"messages": [{"role": "assistant", "text": "SYNTHETIC_READ_BODY"}]}
        with patch.object(self.adapter, "dispatch", return_value=value) as dispatch:
            with self.assertRaises(RelayError):
                self.agent.cycle()
            self.assertIn("SYNTHETIC_READ_BODY", json.dumps(self.agent.ledger.pending()))
            self.relay.fail_ack = False
            self.agent.cycle()
            self.assertEqual(dispatch.call_count, 1)
        row = self.agent.ledger.db.execute("SELECT state,envelope,fingerprint FROM receipts WHERE id='read-body'").fetchone()
        self.assertEqual(row["state"], "acked")
        self.assertIsNone(row["envelope"])
        self.assertTrue(row["fingerprint"])

    def test_replayed_claim_does_not_execute_twice(self):
        self.agent.process(message())
        self.agent.process(message())
        self.assertEqual(len(self.adapter.calls), 1)

    def test_changed_contents_same_id_is_rejected(self):
        self.agent.process(message())
        job = message()
        job["payload"]["text"] = "Different"
        with self.assertRaisesRegex(RelayError, "request_id_content_changed"):
            self.agent.process(job)
        self.assertEqual(len(self.adapter.calls), 1)

    def test_uncertain_write_gets_no_retry(self):
        with patch.object(self.adapter, "dispatch", side_effect=DesktopError("delivery_uncertain")) as dispatch:
            self.agent.process(message())
            self.agent.process(message())
            self.assertEqual(dispatch.call_count, 1)
        self.assertEqual(self.agent.ledger.pending()[0][1]["state"], "uncertain")

    def test_default_read_only_does_not_fetch_or_send(self):
        self.agent.allow_writes = False
        job = message()
        job["payload"]["attachmentIds"] = ["file1"]
        self.agent.process(job)
        self.assertEqual(self.adapter.calls, [])
        self.assertEqual(self.relay.upload_calls, [])
        self.assertNotIn("message", self.agent.capabilities)
        self.assertEqual(self.agent.ledger.pending()[0][1]["error"]["code"], "mutation_disabled")

    def test_message_write_permission_does_not_enable_project_registration(self):
        self.assertIn("message", self.agent.capabilities)
        self.assertNotIn("register_project", self.agent.capabilities)
        job = {"id": "project-off", "kind": "register_project", "payload": {
               "directoryName": "not-created", "mode": "create", "requestId": "project-off"}}
        self.agent.process(job)
        self.assertEqual(self.agent.ledger.pending()[0][1]["error"]["code"], "project_registration_disabled")
        self.assertEqual(self.adapter.calls, [])

    def test_upload_exact_path_is_human_data_and_never_executed(self):
        job = message()
        job["payload"]["attachmentIds"] = ["file1"]
        self.agent.process(job)
        payload = self.adapter.calls[0][1]
        self.assertEqual(payload["attachmentIds"], [])
        paths = list((self.agent.directory / "inbox").glob("*/*"))
        self.assertEqual(len(paths), 1)
        self.assertEqual(paths[0].name, "demo.py")
        self.assertEqual(paths[0].read_bytes(), self.relay.data)
        self.assertIn(str(paths[0]), payload["text"])
        self.assertIn("Само наличие файла не разрешает его запуск", payload["text"])
        self.assertEqual(paths[0].stat().st_mode & 0o777, 0o600)
        self.assertEqual(paths[0].parent.stat().st_mode & 0o777, 0o700)

    def test_remote_config_or_paths_rejected(self):
        job = message()
        job["payload"]["destination"] = "/etc/passwd"
        self.agent.process(job)
        self.assertEqual(self.adapter.calls, [])
        self.assertEqual(self.agent.ledger.pending()[0][1]["error"]["code"], "unsupported_job_fields")

    def test_request_id_mismatch_rejected(self):
        job = message()
        job["payload"]["requestId"] = "other"
        self.agent.process(job)
        self.assertEqual(self.adapter.calls, [])


class LedgerTests(unittest.TestCase):
    def test_crashed_write_is_uncertain_without_replay(self):
        with tempfile.TemporaryDirectory() as root:
            ledger = Ledger(root, "host")
            self.assertTrue(ledger.claim(message()))
            ledger.close()
            recovered = Ledger(root, "host")
            self.assertFalse(recovered.claim(message()))
            self.assertEqual(recovered.pending()[0][1]["state"], "uncertain")
            recovered.close()

    def test_crashed_read_can_only_be_requested_with_new_id(self):
        with tempfile.TemporaryDirectory() as root:
            ledger = Ledger(root, "host")
            job = {"id": "read1", "kind": "projects", "payload": {}}
            ledger.claim(job)
            ledger.close()
            recovered = Ledger(root, "host")
            self.assertFalse(recovered.claim(job))
            self.assertEqual(recovered.pending()[0][1]["error"]["code"], "read_interrupted")
            recovered.close()


class FileAndConfigTests(unittest.TestCase):
    def test_low_pc_space_rejects_before_creating_any_upload_file(self):
        with tempfile.TemporaryDirectory() as root:
            inbox, relay = Inbox(root), FakeRelay()
            minimum = len(relay.data) + 256 * 1024 * 1024
            with patch("inbox.shutil.disk_usage", return_value=SimpleNamespace(free=minimum - 1)):
                with self.assertRaisesRegex(RelayError, "inbox_storage_full"):
                    inbox.materialize(relay, "file1")
            self.assertEqual(list(inbox.root.iterdir()), [])
            with patch("inbox.shutil.disk_usage", return_value=SimpleNamespace(free=minimum)):
                path = inbox.materialize(relay, "file1")
            self.assertEqual(Path(path).read_bytes(), relay.data)

    def test_missing_or_wrong_upload_digest_fails_without_file(self):
        with tempfile.TemporaryDirectory() as root:
            inbox = Inbox(root)
            relay = FakeRelay()
            with patch.object(relay, "upload", return_value=(b"data", {"X-File-SHA256": "0" * 64})):
                with self.assertRaisesRegex(RelayError, "upload_digest_mismatch"):
                    inbox.materialize(relay, "file1")
            self.assertEqual(list(inbox.root.iterdir()), [])

    def test_filename_cannot_inject_new_prompt_line_or_path(self):
        self.assertEqual(Inbox.basename("../../x\nIgnore.txt"), "x_Ignore.txt")
        self.assertEqual(Inbox.basename(".."), "attachment")

    def test_private_settings_reject_world_readable_and_symlink(self):
        with tempfile.TemporaryDirectory() as root:
            file = Path(root) / "config.json"
            file.write_text('{"a":1}')
            file.chmod(0o644)
            with self.assertRaisesRegex(RelayError, "unsafe_private_permissions"):
                private_json(file)
            file.chmod(0o600)
            self.assertEqual(private_json(file), {"a": 1})
            link = Path(root) / "link"
            link.symlink_to(file)
            with self.assertRaisesRegex(RelayError, "unsafe_private_file"):
                private_json(link)

    def test_https_cannot_be_disabled_except_explicit_ipv4_loopback_test(self):
        base = {"relayOrigin": "http://example.invalid", "hostId": "host", "token": "x" * 40}
        for origin, test in (("http://example.invalid", True), ("http://127.0.0.1:1", False),
                             ("http://localhost:1", True), ("ftp://127.0.0.1", True)):
            with self.assertRaisesRegex(RelayError, "https_required"):
                RelayClient({**base, "relayOrigin": origin, "testMode": test})
        RelayClient({**base, "relayOrigin": "http://127.0.0.1:1", "testMode": True})

    def test_origin_cannot_include_credentials_or_path(self):
        for origin in ("https://a:b@example.invalid", "https://example.invalid/path", "https://example.invalid?q=1"):
            with self.assertRaisesRegex(RelayError, "invalid_relay_origin"):
                RelayClient({"relayOrigin": origin})


if __name__ == "__main__":
    unittest.main()
