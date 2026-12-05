#!/usr/bin/env python3
"""Offline tests only: no VPS, DNS, SMTP, recipient file or real address access."""
import importlib.util
import io
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from contextlib import redirect_stdout
from unittest.mock import patch

SOURCE = Path(__file__).resolve().parents[1] / 'scripts/deploy/smtp-live-test.py'
spec = importlib.util.spec_from_file_location('smtp_live_test', SOURCE)
helper = importlib.util.module_from_spec(spec)
spec.loader.exec_module(helper)
ADDRESSES = ['synthetic-one@delodrug.ru', 'synthetic-two@delodrug.ru']


class LiveTest(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory(prefix='smtp-live-offline-')
        self.folder = Path(self.temporary.name)
        self.folder.chmod(0o700)
        self.owner = os.geteuid()
        self.store = helper.Store(self.folder / 'state.json', owner=self.owner)
        self.state = helper.new_state(ADDRESSES)

    def tearDown(self):
        self.temporary.cleanup()

    def test_two_acceptances_and_repeat_is_noop(self):
        self.store.save(self.state)
        calls = []
        def transport(payload):
            persisted = self.store.load()
            current = next(entry for entry in persisted['entries'] if entry['messageId'] == payload['messageId'])
            self.assertEqual(current['status'], 'prepared')
            self.assertEqual(current['attempts'], 1)
            calls.append(payload)
            return {'ok': True}
        with self.store.locked():
            helper.send_remaining(self.state, self.store, transport=transport, preflight=lambda: None)
        original_ids = [entry['messageId'] for entry in self.state['entries']]
        self.assertEqual(len(calls), 2)
        self.assertEqual(len({call['recipient'] for call in calls}), 2)
        self.assertTrue(all(entry['status'] == 'accepted' for entry in self.state['entries']))
        with self.store.locked():
            helper.send_remaining(self.state, self.store, transport=lambda _: self.fail('duplicate send'), preflight=lambda: self.fail('no repeat preflight needed'))
        self.assertEqual([entry['messageId'] for entry in self.state['entries']], original_ids)

    def test_prepared_after_interruption_becomes_uncertain(self):
        self.state['entries'][0].update(status='prepared', attempts=1)
        self.store.save(self.state)
        loaded = self.store.load()
        helper.recover_prepared(loaded, self.store)
        self.assertEqual(loaded['entries'][0]['status'], 'uncertain')
        with self.assertRaisesRegex(helper.Problem, 'MANUAL_RESULT_REVIEW_REQUIRED'):
            helper.send_remaining(loaded, self.store, transport=lambda _: self.fail('never retry unknown result'), preflight=lambda: None)
        self.assertEqual(loaded['entries'][1]['status'], 'pending')

    def test_transport_exception_stops_batch_without_raw_output(self):
        self.store.save(self.state)
        def broken(_):
            raise RuntimeError('private-password and full recipient must not be logged')
        output = io.StringIO()
        with redirect_stdout(output), self.assertRaisesRegex(helper.Problem, 'MANUAL_RESULT_REVIEW_REQUIRED'):
            helper.send_remaining(self.state, self.store, transport=broken, preflight=lambda: None)
        self.assertEqual(self.state['entries'][0]['status'], 'uncertain')
        self.assertEqual(self.state['entries'][1]['status'], 'pending')
        self.assertEqual(output.getvalue(), '')
        self.assertNotIn('private-password', json.dumps(helper.summary(self.state)))

    def test_explicit_rejection_is_terminal(self):
        self.store.save(self.state)
        with self.assertRaises(helper.Problem):
            helper.send_remaining(self.state, self.store, transport=lambda _: {'ok': False, 'code': 'SMTP_RECIPIENT_REJECTED', 'uncertain': False}, preflight=lambda: None)
        self.assertEqual(self.state['entries'][0]['status'], 'rejected')
        self.assertEqual(self.state['entries'][1]['status'], 'pending')
        with self.assertRaisesRegex(helper.Problem, 'MANUAL_RESULT_REVIEW_REQUIRED'):
            helper.send_remaining(self.state, self.store, transport=lambda _: self.fail('must not retry rejected'), preflight=lambda: None)

    def test_state_cannot_be_rebound_or_edit_message_id(self):
        helper.validate_state(self.state, ADDRESSES)
        with self.assertRaises(helper.Problem):
            helper.validate_state(self.state, list(reversed(ADDRESSES)))
        self.state['entries'][0]['messageId'] = '<different@delodrug.ru>'
        with self.assertRaises(helper.Problem):
            helper.validate_state(self.state, ADDRESSES)

    def test_recipient_shape_and_duplicates(self):
        self.assertEqual(helper.recipients(ADDRESSES), ADDRESSES)
        for value in [[], [ADDRESSES[0]], [ADDRESSES[0]] * 2, ['x\r\n@y.ru', ADDRESSES[1]], ['Name <a@b.ru>', ADDRESSES[1]], [False, ADDRESSES[1]]]:
            with self.assertRaises(helper.Problem):
                helper.recipients(value)

    def test_private_permissions_and_symlinks(self):
        self.store.save(self.state)
        self.assertEqual(self.store.path.stat().st_mode & 0o777, 0o600)
        self.store.path.chmod(0o644)
        with self.assertRaises(helper.Problem):
            self.store.load()
        self.store.path.chmod(0o600)
        link = self.folder / 'alias.json'
        link.symlink_to(self.store.path)
        with self.assertRaises(OSError):
            helper.read_private(link, owner=self.owner)

    def test_stable_lock_blocks_second_process_despite_state_replacement(self):
        self.store.save(self.state)
        code = '''import importlib.util,sys,pathlib
spec=importlib.util.spec_from_file_location('helper',sys.argv[1]);mod=importlib.util.module_from_spec(spec);spec.loader.exec_module(mod)
try:
 with mod.Store(pathlib.Path(sys.argv[2]),owner=int(sys.argv[3])).locked():raise SystemExit(2)
except mod.Problem as error:
 raise SystemExit(0 if str(error)=='ANOTHER_TEST_HELPER_IS_RUNNING' else 3)
'''
        with self.store.locked():
            lock = self.store.path.with_suffix('.json.lock')
            inode = lock.stat().st_ino
            self.store.save(self.state)
            self.assertEqual(lock.stat().st_ino, inode)
            result = subprocess.run([sys.executable, '-c', code, str(SOURCE), str(self.store.path), str(self.owner)], capture_output=True, text=True)
            self.assertEqual(result.returncode, 0)

    def test_guard_must_pass_before_prepared_or_transport(self):
        self.store.save(self.state)
        def blocked():
            raise helper.Problem('DNS_NOT_READY')
        with self.assertRaisesRegex(helper.Problem, 'DNS_NOT_READY'):
            helper.send_remaining(self.state, self.store, transport=lambda _: self.fail('no network'), preflight=blocked)
        self.assertTrue(all(entry['status'] == 'pending' for entry in self.state['entries']))
        with self.assertRaisesRegex(helper.Problem, 'READINESS_GUARD_REQUIRED'):
            helper.send_remaining(self.state, self.store, transport=lambda _: self.fail('no network'))

    def test_provider_confirmation_fails_before_dns_or_other_network(self):
        self.state['syntheticVerifiedAtUtc'] = helper.now()
        approval = {'batchId': self.state['batchId'], 'bindingSha256': self.state['bindingSha256'], 'providerPort25Approved': False}
        with patch.object(helper, 'offline_guard', return_value=approval), patch.object(helper, 'check_dns', side_effect=AssertionError('must not query DNS')):
            with self.assertRaisesRegex(helper.Problem, 'ROOT_PROVIDER_PORT25_CONFIRMATION_REQUIRED'):
                helper.readiness(self.folder, self.state)

    def test_partial_prepare_cannot_enter_live_preflight(self):
        with patch.object(helper, 'offline_guard', side_effect=AssertionError('incomplete prepare must stop first')):
            with self.assertRaisesRegex(helper.Problem, 'COMPLETE_OFFLINE_PREPARE_FIRST'):
                helper.readiness(self.folder, self.state)

    def test_approval_template_does_not_enable_delivery(self):
        approval = helper.approval_template(self.state)
        self.assertFalse(approval['providerPort25Approved'])
        self.assertFalse(approval['externalNetworkApproved'])
        self.assertEqual(approval['bindingSha256'], self.state['bindingSha256'])

    def test_loaded_policy_must_match_client_and_exact_approved_set(self):
        client = {'username': 'fixture-app', 'password': 'fixture-password', 'fromAddress': helper.SENDER}
        policy = client | {'allowedRecipients': list(ADDRESSES)}
        helper.check_policy(policy, dict(policy), client, ADDRESSES)
        with self.assertRaisesRegex(helper.Problem, 'SMTP_POLICY_RESTART_REQUIRED'):
            helper.check_policy(policy, policy | {'allowedRecipients': []}, client, ADDRESSES)
        with self.assertRaisesRegex(helper.Problem, 'SMTP_POLICY_CLIENT_MISMATCH'):
            helper.check_policy(policy, dict(policy), client | {'password': 'rotated'}, ADDRESSES)
        other = policy | {'allowedRecipients': ['smtp-check@delodrug.ru', ADDRESSES[1]]}
        with self.assertRaisesRegex(helper.Problem, 'SMTP_RECIPIENT_POLICY_MISMATCH'):
            helper.check_policy(other, dict(other), client, ADDRESSES)

    def test_invalid_spf_version_does_not_pass_readiness(self):
        def records(name, kind):
            if kind == 'A': return [helper.PUBLIC_IP]
            if kind == 'AAAA': return []
            if kind == 'TXT': return ['v=spf10 ip4:' + helper.PUBLIC_IP + ' -all']
            raise AssertionError('must stop at malformed SPF')
        with patch.object(helper, 'dns_records', side_effect=records):
            with self.assertRaisesRegex(helper.Problem, 'EXPLICIT_FIRST_SPF_IP4_REQUIRED'):
                helper.check_dns({})

    def test_queue_header_detection_ignores_body_and_rejects_symlinks(self):
        queue = self.folder / 'queue'
        queue.mkdir()
        mime = b'Message-ID: <fixture@delodrug.ru>\r\nFrom: notifications@delodrug.ru\r\n\r\nMessage-ID: <body-text@delodrug.ru>\r\n'
        metadata = b'{}'
        path = queue / 'one'
        path.write_bytes(len(metadata).to_bytes(4, 'big') + metadata + mime)
        self.assertEqual(helper.queue_message_ids(queue), ['<fixture@delodrug.ru>'])
        (queue / 'two').symlink_to(path)
        with self.assertRaises(helper.Problem):
            helper.queue_message_ids(queue)

    def test_summary_does_not_expose_recipients(self):
        text = json.dumps(helper.summary(self.state))
        self.assertFalse(any(address in text for address in ADDRESSES))


if __name__ == '__main__':
    unittest.main(verbosity=2)
