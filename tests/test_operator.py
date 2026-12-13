"""Операторские границы: только временные файлы и fake SSH/native, без действующих сервисов."""

import contextlib
import io
import hashlib
import json
import os
from pathlib import Path
import sys
import tempfile
import time
from types import SimpleNamespace
import unittest
from unittest.mock import Mock, patch

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'host'))
sys.path.insert(0, str(ROOT / 'operator'))
import control_runtime
import local_config
import manage
import provision_host
from private_files import atomic_private_json, ensure_private_directory


class OperatorTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.root = Path(self.temp.name)
        self.config = self.root / 'private' / 'host-agent.private.json'
        ensure_private_directory(self.config.parent)
        self.incoming = self.config.parent / 'import.private.json'
        self.projects = self.root / 'Проекты с пробелом'
        self.projects.mkdir()
        self.token = 'synthetic-token-' + 'x' * 40
        self.raw = {'relayOrigin': 'https://relay.example.invalid', 'hostId': 'synthetic-windows',
                    'hostName': 'Синтетический компьютер', 'token': self.token}
        atomic_private_json(self.incoming, self.raw)

    def tearDown(self):
        self.temp.cleanup()

    def setup_config(self):
        local_config.setup(self.config, self.incoming, self.projects, True)
        return local_config.load(self.config)

    def test_setup_keeps_secret_private_and_does_not_overwrite_existing_configuration(self):
        result = local_config.setup(self.config, self.incoming, self.projects, True)
        loaded = local_config.load(self.config)
        self.assertNotIn(self.token, json.dumps(result))
        self.assertEqual(loaded['token'], self.token)
        self.assertTrue(loaded['allowWrites'])
        self.assertFalse(loaded['allowProjectRegistration'])
        self.assertEqual(loaded['baseDirectory'], str(self.projects.resolve()))
        previous = self.config.read_bytes()
        with self.assertRaisesRegex(OSError, 'config_already_exists'):
            local_config.setup(self.config, self.incoming, self.projects)
        self.assertEqual(self.config.read_bytes(), previous)

    def test_setup_requires_real_project_folder_and_private_import(self):
        with self.assertRaisesRegex(OSError, 'real_project_directory_required'):
            local_config.setup(self.config, self.incoming, self.root / 'missing')
        if os.name == 'posix':
            self.incoming.chmod(0o644)
            with self.assertRaises(Exception):
                local_config.setup(self.config, self.incoming, self.projects)
        self.assertFalse(self.config.exists())

    def test_prepare_does_not_read_secret_or_create_fake_desktop_context(self):
        result = local_config.prepare(self.config)
        self.assertFalse(result['configExists'])
        self.assertFalse((self.config.parent / 'desktop-context.private.json').exists())
        self.assertEqual(list(self.config.parent.iterdir()), [self.incoming])

    def test_stop_uses_only_own_nonce_marker_and_never_kills_pid(self):
        config = self.setup_config()
        root = control_runtime.directory(config)
        run_id = 'a' * 32
        atomic_private_json(root / 'control.private.json',
                            {'runId': run_id, 'state': 'running', 'pid': 1, 'updated': time.time()})
        with patch('os.kill', side_effect=AssertionError('PID kill forbidden')):
            self.assertTrue(control_runtime.request_stop(config)['stopRequested'])
        marker = root / ('stop-' + run_id + '.private.json')
        self.assertTrue(control_runtime.stop_requested(marker, run_id))
        self.assertFalse(control_runtime.stop_requested(marker, 'b' * 32))

    def test_stale_control_is_not_reported_as_live_and_bad_nonce_cannot_escape(self):
        config = self.setup_config()
        root = control_runtime.directory(config)
        atomic_private_json(root / 'control.private.json',
                            {'runId': 'a' * 32, 'state': 'running', 'pid': 1, 'updated': time.time() - 60})
        self.assertEqual(control_runtime.status(config)['state'], 'stale')
        atomic_private_json(root / 'control.private.json',
                            {'runId': '../../escape', 'state': 'running', 'updated': time.time()})
        with self.assertRaisesRegex(OSError, 'invalid_operator_control'):
            control_runtime.request_stop(config)

    def test_running_operator_does_not_launch_second_process_or_send_probe(self):
        config = self.setup_config()
        with patch.object(manage, 'status', return_value={'running': True}):
            with patch.object(manage, 'doctor') as doctor, patch.object(manage.subprocess, 'Popen') as spawn:
                self.assertTrue(manage.start(self.config, config)['alreadyRunning'])
        doctor.assert_not_called()
        spawn.assert_not_called()

    def test_doctor_cannot_start_model_or_claim_relay_queue(self):
        config = self.setup_config()
        atomic_private_json(Path(config['contextFile']), {'synthetic': True})
        native = Mock()
        native.call.return_value = {'projects': []}
        response = Mock()
        response.__enter__ = Mock(return_value=response)
        response.__exit__ = Mock(return_value=False)
        response.read.return_value = b'{"authenticated":false}'
        client = Mock(origin='https://relay.example.invalid')
        client.opener.open.return_value = response
        with patch.object(manage, 'NativeDesktop', return_value=native) as factory:
            with patch.object(manage, 'RelayClient', return_value=client):
                result = manage.doctor(config)
        factory.assert_called_once_with({'synthetic': True}, allow_mutations=False)
        native.call.assert_called_once_with('list_projects', {})
        self.assertEqual(result['nativeWriteCalls'], 0)
        request = client.opener.open.call_args.args[0]
        self.assertEqual(request.full_url, 'https://relay.example.invalid/api/session')
        self.assertNotIn('Authorization', request.headers)

    def test_local_enrollment_preserves_key_and_sends_only_matching_digest(self):
        path = self.config.parent / 'enroll.private.json'
        origin = self.raw['relayOrigin']
        prepared = provision_host.prepare_local(path, 'home-windows', 'Windows', origin)
        value = provision_host.private_json(path)
        self.assertTrue(prepared['requiresRegistration'])
        self.assertNotIn(value['token'], str(prepared))
        with self.assertRaises(OSError):
            provision_host.prepare_local(path, 'home-windows', 'Windows', origin)
        self.assertEqual(value, provision_host.private_json(path))
        expected = {'registered': True, 'hostId': 'home-windows'}
        with patch.object(provision_host, 'request_host', return_value=SimpleNamespace(
                stdout=json.dumps(expected))) as ssh:
            self.assertEqual(provision_host.register_local('root@example.invalid', path), expected)
        target, sent = ssh.call_args.args
        self.assertEqual(target, 'root@example.invalid')
        self.assertEqual(sent['origin'], origin)
        self.assertEqual(sent['tokenHash'], hashlib.sha256(value['token'].encode()).hexdigest())
        self.assertNotIn(value['token'], str(sent))
        local_config.setup(self.config, path, self.projects)
        self.assertEqual(local_config.load(self.config)['token'], value['token'])

    def test_local_enrollment_rejects_mismatched_acknowledgment(self):
        with patch.object(provision_host, 'request_host', return_value=SimpleNamespace(
                stdout='{"registered": true, "hostId": "different"}')):
            with self.assertRaisesRegex(OSError, 'provision_result_uncertain'):
                provision_host.register_local('root@example.invalid', self.incoming)

    def test_provision_captures_secret_in_private_file_without_stdout_or_argv(self):
        target = self.config.parent / 'new-host.private.json'
        completed = SimpleNamespace(returncode=0, stdout=json.dumps(self.raw), stderr='')
        with patch.object(provision_host.subprocess, 'run', return_value=completed) as ssh:
            output = io.StringIO()
            with contextlib.redirect_stdout(output):
                result = provision_host.provision('root@host.example.invalid', self.raw['hostId'], 'Windows', target)
        self.assertEqual(json.loads(target.read_text())['token'], self.token)
        self.assertNotIn(self.token, output.getvalue() + str(result) + str(ssh.call_args))
        self.assertIn('StrictHostKeyChecking=yes', ssh.call_args.args[0])
        self.assertEqual(ssh.call_count, 1)

    def test_provision_does_not_repeat_unknown_ssh_result_or_accept_extra_ssh_flags(self):
        target = self.config.parent / 'new-host.private.json'
        with patch.object(provision_host.subprocess, 'run', side_effect=OSError('synthetic offline')) as ssh:
            with self.assertRaisesRegex(OSError, 'provision_result_uncertain'):
                provision_host.provision('root@host.example.invalid', 'new-host', 'Windows', target)
            self.assertEqual(ssh.call_count, 1)
            with self.assertRaisesRegex(OSError, 'explicit_root_ssh_target_required'):
                provision_host.provision('-oProxyCommand=bad', 'new-host', 'Windows', target)
            self.assertEqual(ssh.call_count, 1)
        self.assertFalse(target.exists())


if __name__ == '__main__':
    unittest.main()
