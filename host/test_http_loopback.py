"""Настоящий loopback HTTP, но только synthetic relay/desktop; реальный Codex не вызывается."""

import hashlib
import json
import tempfile
import threading
import unittest
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

from agent import Agent
from relay_client import RelayClient, RelayError


class Fixture:
    def __init__(self, token):
        self.token, self.jobs, self.acks, self.paths = token, [], [], []
        self.data = b"Synthetic file; never executed"
        self.lose_ack = False
        self.http = ThreadingHTTPServer(("127.0.0.1", 0), self.handler())
        self.thread = threading.Thread(target=self.http.serve_forever, daemon=True)
        self.thread.start()

    def handler(self):
        fixture = self
        class Handler(BaseHTTPRequestHandler):
            def log_message(self, *_args): pass
            def send(self, value, headers=None):
                body = value if isinstance(value, bytes) else json.dumps(value).encode()
                self.send_response(200)
                self.send_header("Content-Length", str(len(body)))
                for key, value in (headers or {}).items(): self.send_header(key, value)
                self.end_headers()
                self.wfile.write(body)
            def authorized(self):
                fixture.paths.append(self.path)
                if self.headers.get("Authorization") == "Bearer " + fixture.token:
                    return True
                self.send_error(401)
                return False
            def do_GET(self):
                if not self.authorized(): return
                if self.path.startswith("/agent/poll?"):
                    jobs, fixture.jobs = fixture.jobs, []
                    self.send({"jobs": jobs, "serverTime": 1})
                elif self.path.startswith("/agent/uploads/"):
                    self.send(fixture.data, {"X-File-SHA256": hashlib.sha256(fixture.data).hexdigest(),
                                            "X-File-Name": "..%2Ffixture.txt"})
                else: self.send_error(404)
            def do_POST(self):
                if not self.authorized(): return
                length = int(self.headers.get("Content-Length", 0))
                value = json.loads(self.rfile.read(length))
                if self.path == "/agent/result":
                    fixture.acks.append(value)
                    if fixture.lose_ack:
                        fixture.lose_ack = False
                        self.connection.shutdown(2)
                        self.connection.close()
                        return
                self.send({"ok": True})
        return Handler

    def close(self):
        self.http.shutdown()
        self.http.server_close()
        self.thread.join(timeout=3)


class NativeFake:
    def __init__(self): self.calls = []
    def dispatch(self, kind, payload, request_id):
        self.calls.append((kind, payload, request_id))
        if kind == "projects": return {"projects": [{"id": "demo", "name": "Fixture", "cwd": "/tmp/fixture"}]}
        return {"threadId": "fixture-thread", "accepted": True}


class HttpTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.fixture = Fixture("synthetic-host-token-" + "a" * 40)
        port = self.fixture.http.server_address[1]
        self.config = {"relayOrigin": f"http://127.0.0.1:{port}", "testMode": True,
                       "hostId": "fixture-host", "hostName": "Synthetic", "token": self.fixture.token,
                       "allowWrites": True, "stateDirectory": str(Path(self.temp.name) / "state")}
        self.native = NativeFake()
        self.agent = Agent(self.config, self.native)

    def tearDown(self):
        self.agent.close()
        self.fixture.close()
        self.temp.cleanup()

    def test_real_poll_upload_dispatch_ack_chain_synthetic_only(self):
        self.fixture.jobs = [
            {"id": "read-fixture", "kind": "projects", "payload": {}},
            {"id": "write-fixture", "kind": "message", "payload": {"threadId": "fixture-thread",
             "text": "Explicit synthetic human prompt", "attachmentIds": ["fixture-upload"],
             "requestId": "write-fixture"}}]
        self.assertEqual(self.agent.cycle(), 2)
        self.assertEqual(len(self.native.calls), 2)
        self.assertEqual([a["state"] for a in self.fixture.acks], ["delivered", "delivered"])
        self.assertEqual(len(self.agent.ledger.pending()), 0)
        path = next((self.agent.directory / "inbox").glob("*/*"))
        self.assertEqual(path.read_bytes(), self.fixture.data)
        self.assertIn(str(path), self.native.calls[1][1]["text"])
        self.assertTrue(any(p.startswith("/agent/uploads/") for p in self.fixture.paths))

    def test_lost_http_ack_does_not_repeat_native_delivery(self):
        self.fixture.jobs = [{"id": "lost-ack", "kind": "message", "payload": {
            "threadId": "fixture-thread", "text": "Synthetic only", "attachmentIds": [], "requestId": "lost-ack"}}]
        self.fixture.lose_ack = True
        with self.assertRaises(RelayError): self.agent.cycle()
        self.assertEqual(len(self.native.calls), 1)
        self.assertEqual(len(self.agent.ledger.pending()), 1)
        self.agent.cycle()
        self.assertEqual(len(self.native.calls), 1)
        self.assertEqual(len(self.fixture.acks), 2)
        self.assertEqual(self.fixture.acks[0], self.fixture.acks[1])

    def test_wrong_bearer_stays_fixed_error(self):
        relay = RelayClient({**self.config, "token": "wrong-synthetic-" + "b" * 40})
        with self.assertRaisesRegex(RelayError, "relay_auth_failed"):
            relay.poll()


if __name__ == "__main__":
    unittest.main()
