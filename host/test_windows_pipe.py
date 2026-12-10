"""Синтетический Windows named-pipe transport: Linux tests, не доказательство реальной Windows."""

import hashlib
import json
import struct
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

from desktop_transport import DesktopError, NativeDesktop
from windows_pipe import MAX_IO, WindowsPipe, capture_identity, validate_endpoint


ENDPOINT = r"\\.\pipe\codex-app-tools-12345678-abcd-abcd-abcd-123456789abc"


class FakeApi:
    def __init__(self, path):
        self.identity = {"pid": 123, "created": 456, "sid": "S-1-synthetic", "exePath": str(path)}
        self.read_data, self.written, self.closed, self.opens = bytearray(), bytearray(), [], []
        self.write_calls = 0

    def current_sid(self): return "S-1-synthetic"
    def open_pipe(self, path, timeout):
        self.opens.append((path, timeout))
        return 77
    def peer(self, handle): return dict(self.identity)
    def close(self, handle): self.closed.append(handle)
    def write(self, handle, data, timeout):
        self.write_calls += 1
        size = min(len(data), 3)
        self.written.extend(data[:size])
        return size
    def read(self, handle, size, timeout):
        size = min(size, 2, len(self.read_data))
        value = bytes(self.read_data[:size])
        del self.read_data[:size]
        return value


class WindowsPipeTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.app = Path(self.temp.name) / "Codex.exe"
        self.app.write_bytes(b"SYNTHETIC_BINARY_ONLY")
        self.api = FakeApi(self.app)
        self.pin = {**self.api.identity, "exeSha256": hashlib.sha256(self.app.read_bytes()).hexdigest()}

    def tearDown(self): self.temp.cleanup()

    def test_endpoint_is_exact_local_codex_uuid_without_discovery(self):
        validate_endpoint(ENDPOINT)
        for bad in (ENDPOINT + "x", ENDPOINT + "\\more", ENDPOINT.replace(".\\pipe", "server\\pipe"),
                    ENDPOINT.replace("codex-app-tools", "other"), ENDPOINT + "\n", "/tmp/a.sock", None):
            with self.subTest(bad=bad), self.assertRaisesRegex(OSError, "unexpected_windows_pipe_path"):
                validate_endpoint(bad)
        self.assertEqual(self.api.opens, [])

    def test_bootstrap_captures_actual_peer_without_sending_any_rpc(self):
        self.assertEqual(capture_identity(ENDPOINT, str(self.app), api=self.api), self.pin)
        self.assertEqual(self.api.write_calls, 0)
        self.assertEqual(self.api.closed, [77])

    def test_bootstrap_rejects_other_user_or_executable(self):
        self.api.identity["sid"] = "S-1-foreign"
        with self.assertRaisesRegex(OSError, "windows_pipe_server_identity_invalid"):
            capture_identity(ENDPOINT, str(self.app), api=self.api)
        self.api.identity["sid"] = "S-1-synthetic"
        with self.assertRaisesRegex(OSError, "windows_pipe_server_executable_mismatch"):
            capture_identity(ENDPOINT, str(self.app) + ".other", api=self.api)
        self.assertEqual(self.api.write_calls, 0)

    def test_each_connection_rejects_pid_creation_sid_and_executable_hash_changes(self):
        changes = (("pid", 999), ("created", 999), ("sid", "S-1-foreign"), ("exeSha256", "0" * 64))
        for key, value in changes:
            pin = {**self.pin, key: value}
            with self.subTest(key=key), self.assertRaises(OSError):
                with WindowsPipe(pin, self.api) as pipe:
                    pipe.connect(ENDPOINT)
        self.app.write_bytes(b"CHANGED_SYNTHETIC_BINARY")
        with self.assertRaisesRegex(OSError, "windows_pipe_server_changed"):
            with WindowsPipe(self.pin, self.api) as pipe:
                pipe.connect(ENDPOINT)
        self.assertEqual(self.api.write_calls, 0)

    def test_fragmented_frame_rpc_matches_native_uint32_little_endian(self):
        response = json.dumps({"id": 1, "jsonrpc": "2.0", "result": {"ok": True}}).encode()
        self.api.read_data = bytearray(struct.pack("<I", len(response)) + response)
        native = NativeDesktop({"platform": "win32", "socketPath": ENDPOINT})
        with patch.object(native, "_connection", return_value=WindowsPipe(self.pin, self.api)):
            self.assertEqual(native._rpc("tools/call", {"synthetic": True}, False), {"ok": True})
        raw = bytes(self.api.written)
        self.assertEqual(struct.unpack("<I", raw[:4])[0], len(raw) - 4)
        self.assertEqual(json.loads(raw[4:])["params"], {"synthetic": True})
        self.assertEqual(self.api.closed, [77])

    def test_pre_send_peer_change_never_writes_and_is_not_uncertain(self):
        self.api.identity["created"] = 1000
        native = NativeDesktop({"platform": "win32", "socketPath": ENDPOINT})
        with patch.object(native, "_connection", return_value=WindowsPipe(self.pin, self.api)):
            with self.assertRaisesRegex(DesktopError, "desktop_unavailable"):
                native._rpc("tools/call", {}, True)
        self.assertEqual(self.api.write_calls, 0)

    def test_after_first_write_disconnect_is_uncertain_without_replay(self):
        native = NativeDesktop({"platform": "win32", "socketPath": ENDPOINT})
        with patch.object(native, "_connection", return_value=WindowsPipe(self.pin, self.api)):
            with self.assertRaisesRegex(DesktopError, "delivery_uncertain"):
                native._rpc("tools/call", {}, True)
        first = struct.unpack("<I", self.api.written[:4])[0]
        self.assertEqual(len(self.api.written), first + 4)
        self.assertEqual(len(self.api.opens), 1)

    def test_oversized_response_is_bounded_before_payload_read(self):
        self.api.read_data = bytearray(struct.pack("<I", NativeDesktop.MAX_FRAME + 1))
        native = NativeDesktop({"platform": "win32", "socketPath": ENDPOINT})
        with patch.object(native, "_connection", return_value=WindowsPipe(self.pin, self.api)):
            with self.assertRaisesRegex(DesktopError, "desktop_unavailable"):
                native._rpc("tools/call", {}, False)
        self.assertEqual(self.api.read_data, b"")

    def test_per_request_deadline_applies_to_following_reads(self):
        with WindowsPipe(self.pin, self.api) as pipe:
            pipe.connect(ENDPOINT)
            with patch("windows_pipe.time.monotonic", return_value=pipe.deadline + 1):
                with self.assertRaisesRegex(OSError, "windows_pipe_timeout"):
                    pipe.recv(4)
            with self.assertRaisesRegex(OSError, "windows_pipe_frame_invalid"):
                pipe.sendall(b"x" * (MAX_IO + 1))
        self.assertEqual(self.api.write_calls, 0)

    def test_zero_write_and_oversized_read_fail_closed(self):
        with WindowsPipe(self.pin, self.api) as pipe:
            pipe.connect(ENDPOINT)
            with patch.object(self.api, "write", return_value=0):
                with self.assertRaisesRegex(OSError, "windows_pipe_write_failed"):
                    pipe.sendall(b"x")
            with patch.object(self.api, "read", return_value=b"xx"):
                with self.assertRaisesRegex(OSError, "windows_pipe_read_failed"):
                    pipe.recv(1)


if __name__ == "__main__": unittest.main()
