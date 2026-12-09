"""Независимые проверки реального relay backend, только temporary SQLite/синтетические файлы."""

import json
import sys
import tempfile
import unittest
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import Mock

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "server"))
from api import Api
from broker import Broker
from errors import ClientError
from http_server import handler_for
from security import hash_token, new_token
from store import Store
from uploads import Uploads


class ReviewTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.store = Store(Path(self.temp.name) / "relay")
        self.config = SimpleNamespace(max_upload=20 * 1024 * 1024, storage_limit=40 * 1024 * 1024,
                                      secure=False, origin="http://127.0.0.1:18765", session_seconds=3600)
        self.broker = Broker(self.store)
        self.uploads = Uploads(self.store, self.config)
        self.api = Api(self.store, None, self.broker, self.uploads)
        with self.store.transaction() as db:
            for identity in ("host-a", "host-b"):
                db.execute("INSERT INTO hosts(id,name,token_hash) VALUES(?,?,?)",
                           (identity, identity, hash_token(new_token())))

    def tearDown(self): self.temp.cleanup()

    def count(self):
        with self.store.connect() as db:
            return db.execute("SELECT COUNT(*) FROM requests").fetchone()[0]

    def test_same_reads_coalesce_but_source_cursor_and_kind_are_isolated(self):
        base = {"source": "codex", "threadId": "same-id", "cursor": "page-a"}
        one = self.broker.enqueue("read1", "host-a", "thread", base)
        duplicate = self.broker.enqueue("read2", "host-a", "thread", base)
        self.assertEqual(one["id"], duplicate["id"])
        self.broker.enqueue("read3", "host-a", "thread", {**base, "source": "chatgpt"})
        self.broker.enqueue("read4", "host-a", "thread", {**base, "cursor": "page-b"})
        self.broker.enqueue("read5", "host-b", "thread", base)
        self.broker.enqueue("read6", "host-a", "threads", {"source": "codex"})
        self.assertEqual(self.count(), 5)

    def test_writes_never_coalesce_by_content(self):
        for kind in ("message", "new_thread", "register_project"):
            first = self.broker.enqueue(kind + "1", "host-a", kind, {"source": "codex", "text": "fixture"})
            second = self.broker.enqueue(kind + "2", "host-a", kind, {"source": "codex", "text": "fixture"})
            self.assertNotEqual(first["id"], second["id"])
        self.assertEqual(self.count(), 6)

    def test_directories_are_codex_only_and_arbitrary_path_is_not_forwarded(self):
        with self.assertRaises(ClientError):
            self.api.get("/api/directories", {"hostId": "host-a", "source": "chatgpt"})
        self.assertEqual(self.count(), 0)
        self.api.post("/api/projects", {"hostId": "host-a", "directoryName": "fixture",
                      "mode": "create", "requestId": "project1", "baseDirectory": "/etc"})
        job = self.broker.poll("host-a")["jobs"][0]
        self.assertEqual(job["kind"], "register_project")
        self.assertNotIn("baseDirectory", job["payload"])
        self.assertEqual(job["payload"]["directoryName"], "fixture")

    def test_registry_bad_names_do_not_enter_queue(self):
        for name in ("../escape", ".hidden", "a/b", "a\\b", "a:b", "x\n"):
            with self.assertRaises(ClientError):
                self.api.post("/api/projects", {"hostId": "host-a", "directoryName": name,
                              "mode": "create", "requestId": "bad-project"})
        self.assertEqual(self.count(), 0)

    def test_chatgpt_source_cannot_be_coerced_into_codex_registration(self):
        with self.assertRaises(ClientError):
            self.api.post("/api/projects", {"source": "chatgpt", "hostId": "host-a",
                          "directoryName": "fixture", "mode": "create", "requestId": "bad-source-project"})
        self.assertEqual(self.count(), 0)

    def test_chatgpt_new_or_attachments_cannot_enter_queue(self):
        body = {"hostId": "host-a", "source": "chatgpt", "requestId": "cloud1",
                "text": "fixture", "threadId": "chat1", "projectId": "project1", "attachmentIds": []}
        with self.assertRaises(ClientError):
            self.api.post("/api/threads", body)
        with self.assertRaises(ClientError):
            self.api.post("/api/messages", {**body, "attachmentIds": ["some-file"]})
        self.assertEqual(self.count(), 0)

    def test_file_is_only_for_assigned_running_host_not_merely_known_id(self):
        file = self.uploads.save("../fixture.txt", "ignored", b"synthetic bytes")
        self.broker.enqueue("write1", "host-a", "message", {"attachmentIds": [file["id"]]})
        with self.assertRaises(ClientError): self.uploads.read(file["id"], "host-a")
        self.broker.poll("host-a")
        self.assertEqual(self.uploads.read(file["id"], "host-a")[1], b"synthetic bytes")
        with self.assertRaises(ClientError): self.uploads.read(file["id"], "host-b")
        self.broker.finish("host-a", "write1", "delivered", {"accepted": True})
        with self.assertRaises(ClientError): self.uploads.read(file["id"], "host-a")

    def test_library_delete_is_blocked_while_job_needs_file(self):
        file = self.uploads.save("fixture.txt", "ignored", b"fixture")
        self.broker.enqueue("write1", "host-a", "message", {"attachmentIds": [file["id"]]})
        with self.assertRaises(ClientError): self.uploads.delete(file["id"])
        self.broker.poll("host-a")
        with self.assertRaises(ClientError): self.uploads.delete(file["id"])
        self.broker.finish("host-a", "write1", "failed", {}, {"code": "fixture"})
        self.assertTrue(self.uploads.delete(file["id"])["ok"])
        self.assertEqual(self.uploads.list()["usedBytes"], 0)

    def test_ack_is_exact_idempotent_and_bound_to_host(self):
        self.broker.enqueue("write1", "host-a", "message", {})
        self.broker.poll("host-a")
        value = {"threadId": "thread1", "accepted": True}
        with self.assertRaises(ClientError): self.broker.finish("host-b", "write1", "delivered", value)
        self.broker.finish("host-a", "write1", "delivered", value)
        self.broker.finish("host-a", "write1", "delivered", value)
        with self.assertRaises(ClientError):
            self.broker.finish("host-a", "write1", "delivered", {"threadId": "different", "accepted": True})

    def test_parser_exception_is_generic_but_typed_client_error_is_safe(self):
        kind = handler_for(self.config, self.store, None, self.broker, self.uploads, self.api)
        handler = kind.__new__(kind)
        handler.respond = Mock()
        handler.route = Mock(side_effect=ValueError("SYNTHETIC_SECRET_MUST_NOT_ESCAPE"))
        handler.dispatch(True)
        self.assertNotIn("SYNTHETIC_SECRET", json.dumps(handler.respond.call_args.args, ensure_ascii=False))
        handler.route = Mock(side_effect=ClientError("Заранее заданная безопасная ошибка"))
        handler.dispatch(True)
        self.assertEqual(handler.respond.call_args.args[1]["error"]["message"],
                         "Заранее заданная безопасная ошибка")


if __name__ == "__main__":
    unittest.main()
