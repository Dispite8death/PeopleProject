"""Настоящий detached lifecycle на synthetic pipe/relay; без реального Codex, VPS и prompts."""

import hashlib
import json
import os
from pathlib import Path
import socket
import struct
import subprocess
import sys
import tempfile
import threading
import time
import unittest
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

ROOT = Path(__file__).resolve().parents[1]
MANAGE = ROOT / 'operator/manage.py'
TOKEN = 'SYNTHETIC_OPERATOR_TOKEN_' + '0' * 43
CALLER = 'synthetic-operator-caller'
VERSION = 'codex-cli 0.166.0-alpha.5.1'


def private_json(path, value):
    path.write_text(json.dumps(value), encoding='utf-8')
    path.chmod(0o600)


def receive(connection, length):
    data = bytearray()
    while len(data) < length:
        part = connection.recv(length - len(data))
        if not part:
            raise OSError('fixture_pipe_closed')
        data.extend(part)
    return bytes(data)


class NativeFixture:
    def __init__(self, path):
        self.path, self.calls, self.stopping = path, [], threading.Event()
        self.socket = socket.socket(socket.AF_UNIX)
        self.socket.bind(str(path))
        path.chmod(0o600)
        self.socket.listen(5)
        self.socket.settimeout(.2)
        self.thread = threading.Thread(target=self.serve, daemon=True)
        self.thread.start()

    def serve(self):
        while not self.stopping.is_set():
            try:
                connection, _ = self.socket.accept()
            except socket.timeout:
                continue
            except OSError:
                return
            with connection:
                connection.settimeout(3)
                request = json.loads(receive(connection, struct.unpack('<I', receive(connection, 4))[0]))
                tool = request.get('params', {}).get('tool')
                self.calls.append(tool)
                value = {'projects': [{'projectId': 'fixture', 'projectKind': 'local', 'label': 'Synthetic'}]}
                result = {'success': tool == 'list_projects', 'contentItems': [
                    {'type': 'inputText', 'text': json.dumps(value)}]}
                payload = json.dumps({'id': 1, 'jsonrpc': '2.0', 'result': result}).encode()
                connection.sendall(struct.pack('<I', len(payload)) + payload)

    def close(self):
        self.stopping.set()
        self.socket.close()
        self.thread.join(3)


def relay_handler(events):
    class Handler(BaseHTTPRequestHandler):
        def log_message(self, *_):
            pass

        def respond(self, value, status=200):
            body = json.dumps(value).encode()
            self.send_response(status)
            self.send_header('Content-Type', 'application/json')
            self.send_header('Content-Length', str(len(body)))
            self.end_headers()
            self.wfile.write(body)

        def do_GET(self):
            if self.path == '/api/session':
                events.append('session')
                return self.respond({'authenticated': False})
            if self.headers.get('Authorization') != 'Bearer ' + TOKEN:
                return self.respond({}, 401)
            if self.path == '/agent/poll?hostId=synthetic-linux':
                events.append('poll')
                return self.respond({'jobs': [], 'serverTime': time.time()})
            self.respond({}, 404)

        def do_POST(self):
            if self.headers.get('Authorization') != 'Bearer ' + TOKEN:
                return self.respond({}, 401)
            body = json.loads(self.rfile.read(int(self.headers.get('Content-Length', '0'))))
            if self.path != '/agent/heartbeat' or body.get('hostId') != 'synthetic-linux':
                return self.respond({}, 400)
            events.append('heartbeat')
            self.respond({'ok': True})
    return Handler


@unittest.skipUnless(sys.platform == 'linux', 'Настоящий Unix lifecycle выполняется только на Linux')
class OperatorLifecycleTests(unittest.TestCase):
    def setUp(self):
        self.root_temp = tempfile.TemporaryDirectory(prefix='operator fixture ')
        self.root = Path(self.root_temp.name)
        self.socket_parent = Path('/tmp/codex-app-tools')
        self.parent_created = not self.socket_parent.exists()
        self.socket_parent.mkdir(mode=0o700, exist_ok=True)
        self.socket_temp = tempfile.TemporaryDirectory(prefix='lifecycle-', dir=self.socket_parent)
        self.native = NativeFixture(Path(self.socket_temp.name) / 'fixture.sock')
        self.events = []
        self.relay = ThreadingHTTPServer(('127.0.0.1', 0), relay_handler(self.events))
        self.relay_thread = threading.Thread(target=self.relay.serve_forever, daemon=True)
        self.relay_thread.start()
        self.config = self.fixture_config()
        self.outputs = []

    def fixture_config(self, version=VERSION):
        cli = self.root / 'synthetic-cli'
        cli.write_text('#!/bin/sh\nprintf \'%s\\n\' ' + repr(version) + '\n')
        cli.chmod(0o700)
        context = {'platform': 'linux', 'socketPath': str(self.native.path), 'callerThreadId': CALLER,
                   'socketIdentity': [self.native.path.stat().st_dev, self.native.path.stat().st_ino]}
        for label in ('cli', 'plugin', 'app', 'appAsar'):
            path = cli if label == 'cli' else self.root / (label + '.synthetic')
            if path != cli:
                path.write_text('public synthetic fixture', encoding='utf-8')
            info = path.stat()
            context[label + 'Path'] = str(path)
            context[label + 'Identity'] = [info.st_dev, info.st_ino, info.st_size, info.st_mtime_ns]
            context[label + 'Sha256'] = hashlib.sha256(path.read_bytes()).hexdigest()
        private_json(self.root / 'desktop-context.private.json', context)
        config = {'relayOrigin': 'http://127.0.0.1:' + str(self.relay.server_port),
                  'hostId': 'synthetic-linux', 'hostName': 'Synthetic Linux', 'token': TOKEN,
                  'testMode': True, 'sharedDesktopProxy': False, 'allowWrites': False, 'allowProjectRegistration': False,
                  'contextFile': str(self.root / 'desktop-context.private.json'),
                  'stateDirectory': str(self.root / 'state'), 'baseDirectory': str(self.root)}
        path = self.root / 'host-agent.private.json'
        private_json(path, config)
        return path

    def call(self, command):
        result = subprocess.run([sys.executable, str(MANAGE), command, '--config', str(self.config), '--json'],
                                capture_output=True, text=True, timeout=20, cwd=ROOT)
        self.outputs.append(result.stdout + result.stderr)
        self.assertEqual(result.returncode, 0, command + ': ' + result.stdout + result.stderr)
        return json.loads(result.stdout)

    def wait_stopped(self):
        deadline = time.monotonic() + 8
        value = self.call('status')
        while value['running'] and time.monotonic() < deadline:
            time.sleep(.2)
            value = self.call('status')
        self.assertEqual(value['state'], 'stopped')
        self.assertFalse(value['running'])

    def tearDown(self):
        try:
            self.call('stop')
            if self.call('status')['state'] != 'not_started':
                self.wait_stopped()
        finally:
            self.relay.shutdown()
            self.relay.server_close()
            self.relay_thread.join(3)
            self.native.close()
            self.socket_temp.cleanup()
            if self.parent_created:
                try:
                    self.socket_parent.rmdir()
                except OSError:
                    pass
            self.root_temp.cleanup()

    def assert_no_secrets_or_writes(self):
        output = '\n'.join(self.outputs)
        self.assertNotIn(TOKEN, output)
        self.assertNotIn(CALLER, output)
        self.assertTrue(all(tool == 'list_projects' for tool in self.native.calls))
        for path in (self.root / 'state/operator/logs').glob('*.log'):
            body = path.read_text(encoding='utf-8')
            self.assertNotIn(TOKEN, body)
            self.assertNotIn(CALLER, body)

    def test_doctor_is_read_only_and_does_not_poll_jobs(self):
        value = self.call('doctor')
        self.assertTrue(value['desktopConnected'])
        self.assertTrue(value['relayHttpsConnected'])
        self.assertEqual(value['nativeWriteCalls'], 0)
        self.assertEqual(self.events, ['session'])
        self.assertEqual(self.native.calls, ['list_projects'])
        self.assert_no_secrets_or_writes()

    def test_modern_linux_desktop_without_shared_daemon(self):
        self.config = self.fixture_config("codex-cli 0.177.1")
        status = self.call("doctor")
        self.assertEqual(status["codexInput"], "off")
        self.assertFalse(status["sharedServerVerified"])
        self.assertEqual(status["nativeWriteCalls"], 0)
        self.assertEqual(status["availableModels"], 0)
        self.assertTrue(self.call("start")["started"])
        deadline = time.monotonic() + 6
        while "heartbeat" not in self.events and time.monotonic() < deadline:
            time.sleep(.1)
        self.assertIn("heartbeat", self.events)
        self.assertTrue(self.call("stop")["stopRequested"])
        self.wait_stopped()
        self.assertTrue(all(call in (None, "list_projects") for call in self.native.calls))

    def test_detached_start_duplicate_status_marker_stop_and_restart(self):
        first = self.call('start')
        self.assertTrue(first['started'])
        deadline = time.monotonic() + 6
        while 'poll' not in self.events and time.monotonic() < deadline:
            time.sleep(.1)
        self.assertIn('heartbeat', self.events)
        self.assertIn('poll', self.events)
        running = self.call('status')
        self.assertTrue(running['running'])
        self.assertEqual(running['pid'], first['pid'])
        again = self.call('start')
        self.assertFalse(again['started'])
        self.assertTrue(again['alreadyRunning'])
        self.assertEqual(self.call('status')['pid'], first['pid'])
        self.assertTrue(self.call('stop')['stopRequested'])
        self.wait_stopped()
        second = self.call('start')
        self.assertTrue(second['started'])
        self.assertNotEqual(second['pid'], first['pid'])
        self.assertTrue(self.call('stop')['stopRequested'])
        self.wait_stopped()
        self.assert_no_secrets_or_writes()


if __name__ == '__main__':
    unittest.main()
