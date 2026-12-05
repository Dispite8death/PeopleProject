#!/usr/bin/env python3
"""Exercise nginx statistics against disposable log fixtures, never a server."""
import collections
import fcntl
import gzip
import importlib.util
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location('site_stats_core', ROOT / 'scripts/site_stats_core.py')
core = importlib.util.module_from_spec(spec)
sys.modules[spec.name] = core
spec.loader.exec_module(core)

NOW = '2026-11-26T12:00:00+00:00'
BROWSER = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/156.0.0.0 Safari/537.36'


def line(path='/', code=200, method='GET', when='26/Nov/2026:11:00:00 +0000',
         ip='198.51.100.10', ua=BROWSER, ref='-', size=100):
    return f'{ip} - - [{when}] "{method} {path} HTTP/2.0" {code} {size} "{ref}" "{ua}"\n'


class SiteStatistics(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix='peopleproject-site-stat-tests-')
        self.directory = Path(self.temp.name)
        self.app = self.directory / 'peopleproject-access.log'
        self.generic = self.directory / 'access.log'

    def tearDown(self):
        self.temp.cleanup()

    def write(self, *rows, file=None):
        target = file or self.app
        target.write_text(''.join(rows), encoding='utf-8')
        return target

    def append(self, *rows, file=None):
        with (file or self.app).open('a', encoding='utf-8') as stream:
            stream.write(''.join(rows))

    def collect(self, checkpoint=None, hours=24, now=NOW):
        return core.collect(str(self.directory), checkpoint, hours=hours, now_iso=now)

    def metric(self, result, key, section='total'):
        return result[section]['metrics'][key]

    def cli(self, *options):
        return subprocess.run([
            sys.executable, str(ROOT / 'scripts/site-stats.py'), '--local',
            '--log-dir', str(self.directory), '--state-dir', str(self.directory / 'state'),
            '--json', *options,
        ], capture_output=True, text=True, timeout=10, check=False)

    def test_login_success_is_distinct_from_session_check_and_workspace(self):
        self.write(
            line('/'),
            line('/api/v1/auth/session'),
            line('/api/v1/workspace', 401),
            line('/api/v1/auth/login', 200, 'POST'),
            line('/api/v1/workspace'),
            line('/api/v1/workspace'),
            line('/api/v1/auth/login', 401, 'POST'),
            line('/api/v1/auth/logout', 200, 'POST'),
        )
        result = self.collect()
        self.assertTrue(result['firstRun'])
        self.assertIsNone(result['new'])
        self.assertEqual(result['total']['requests'], 8)
        for key, value in {'pageLoads': 1, 'sessionChecks': 1, 'loginSubmissions': 2,
                           'loginSuccess': 1, 'loginRejected': 1,
                           'workspaceAuthorized': 2, 'workspaceAnonymous': 1,
                           'logoutSuccess': 1}.items():
            with self.subTest(key=key):
                self.assertEqual(self.metric(result, key), value)
        self.assertEqual(result['total']['lastSuccessfulLogin']['status'], 200)

    def test_auth_validation_rate_limit_csrf_and_access_are_not_successful_logins(self):
        self.write(
            line('/api/v1/auth/login', 422, 'POST'),
            line('/api/v1/auth/login', 429, 'POST'),
            line('/api/v1/auth/login', 403, 'POST'),
            line('/api/v1/auth/login', 500, 'POST'),
            line('/api/v1/auth/access', 200, 'POST'),
            line('/api/v1/auth/access', 422, 'POST'),
            line('/api/v1/auth/login', 200, 'GET'),
        )
        result = self.collect()
        self.assertEqual(self.metric(result, 'loginSubmissions'), 4)
        self.assertEqual(self.metric(result, 'loginSuccess'), 0)
        self.assertEqual(self.metric(result, 'loginValidationErrors'), 1)
        self.assertEqual(self.metric(result, 'loginRateLimited'), 1)
        self.assertEqual(self.metric(result, 'loginCsrfRejected'), 1)
        self.assertEqual(self.metric(result, 'loginServerErrors'), 1)
        self.assertEqual(self.metric(result, 'accessSubmissions'), 2)
        self.assertEqual(self.metric(result, 'accessSuccess'), 1)
        self.assertIsNone(result['total']['lastSuccessfulLogin'])

    def test_heuristics_do_not_call_an_unknown_browser_a_human(self):
        self.write(line(), line('/api/v1/workspace', 401))
        result = self.collect()['total']
        self.assertEqual(result['uniqueSources'], 1)
        self.assertEqual(result['automationSources'], 0)
        self.assertEqual(result['otherSources'], 1)
        self.assertNotIn('humanVisitors', result)

    def test_spoofed_browser_scanning_and_declared_automation_are_separate_signals(self):
        self.write(
            line('/.env?ignored=1'),
            line('/.git/HEAD'),
            line('/wp-login.php'),
            line('/xmlrpc.php', method='POST'),
            line('/', ua='Mozilla/5.0 (compatible; ExampleBot/1.0)'),
            line('/', ua='curl/8.0.0'),
            line('/', ip='203.0.113.20'),
        )
        result = self.collect()['total']
        self.assertGreaterEqual(result['metrics']['scanRequests'], 4)
        self.assertGreaterEqual(result['metrics']['declaredAutomationRequests'], 2)
        self.assertEqual(result['metrics']['automationRequests'], 6)
        self.assertEqual(result['uniqueSources'], 4)
        self.assertEqual(result['automationSources'], 3)
        self.assertEqual(result['otherSources'], 1)
        self.assertTrue(result['topScanTargets'])

    def test_query_strings_and_referrers_are_not_exported(self):
        secret = 'never-export-this-token-1234567890'
        self.write(
            line('/api/v1/auth/login?token=' + secret, method='POST', ref='https://example.invalid/?reset=' + secret),
            line('/.env?password=' + secret),
            line('/api/v1/max/webhook/' + secret, method='POST'),
            line('/api/v1/invitations/' + secret + '/respond', method='POST'),
        )
        result = self.collect()
        self.assertNotIn(secret, json.dumps(result))
        self.assertEqual(self.metric(result, 'loginSuccess'), 1)
        self.assertEqual(result['total']['apiActions'].get('invitations'), 1)

    def test_encoded_or_uppercase_probe_is_not_the_real_login_route(self):
        self.write(
            line('/API/v1/auth/login', 404, 'POST'),
            line('/api/v1/auth/%6cogin', 404, 'POST'),
            line('/.%65nv', 404),
        )
        result = self.collect()['total']
        self.assertEqual(result['metrics']['loginSubmissions'], 0)
        self.assertEqual(result['recentAuth'], [])
        self.assertEqual(result['metrics']['scanRequests'], 1)

    def test_root_resources_statuses_and_service_api_are_not_people(self):
        self.write(
            line('/'), line('/index.php'), line('/', method='HEAD'),
            line('/assets/app.js'), line('/assets/app.js', 304),
            line('/missing', 404), line('/api/v1/max/webhook', method='POST'),
        )
        self.write(line('/', 308), file=self.generic)
        result = self.collect()
        self.assertEqual(result['total']['requests'], 8)
        self.assertEqual(self.metric(result, 'pageLoads'), 2)
        self.assertEqual(self.metric(result, 'redirects'), 1)
        self.assertEqual(self.metric(result, 'notFound'), 1)
        self.assertEqual(result['total']['statuses']['200'], 5)
        self.assertEqual(result['total']['apiActions'].get('maxWebhook'), 1)

    def test_successful_max_webhook_is_service_traffic_not_a_visitor_source(self):
        self.write(
            line('/api/v1/max/webhook', method='POST', ip='192.0.2.1', ua='curl/8.0.0'),
            line('/api/v1/max/webhook', 403, 'POST', ip='192.0.2.2', ua='curl/8.0.0'),
            line('/api/v1/max/webhook', method='GET', ip='192.0.2.3'),
        )
        result = self.collect()['total']
        self.assertEqual(result['requests'], 3)
        self.assertEqual(result['apiActions']['maxWebhook'], 1)
        self.assertEqual(result['uniqueSources'], 2)
        self.assertEqual(result['automationSources'], 1)
        self.assertEqual(result['otherSources'], 1)
        self.assertEqual(result['metrics']['automationRequests'], 1)
        self.assertEqual(result['metrics']['declaredAutomationRequests'], 1)

    def test_malformed_protocol_requests_are_counted_without_leaking_payload(self):
        self.write('198.51.100.10 - - [26/Nov/2026:11:00:00 +0000] "\\x16\\x03\\x01\\x00\\xF2" 400 150 "-" "-"\n')
        result = self.collect()
        self.assertEqual(result['total']['requests'], 1)
        self.assertEqual(result['total']['statuses']['400'], 1)
        self.assertEqual(self.metric(result, 'invalidRequests'), 1)

    def test_unchanged_log_has_no_new_records_and_append_has_exact_delta(self):
        self.write(line())
        first = self.collect()
        unchanged = self.collect(first['checkpoint'])
        self.assertFalse(unchanged['firstRun'])
        self.assertEqual(unchanged['new']['requests'], 0)
        self.append(line('/api/v1/auth/login', method='POST'))
        second = self.collect(unchanged['checkpoint'])
        self.assertEqual(second['total']['requests'], 2)
        self.assertEqual(second['new']['requests'], 1)
        self.assertEqual(self.metric(second, 'loginSuccess', 'new'), 1)
        self.assertEqual(self.collect(second['checkpoint'])['new']['requests'], 0)

    def test_old_and_new_summaries_preserve_overlapping_sources(self):
        self.write(line())
        first = self.collect()
        self.append(line('/api/v1/auth/login', method='POST'))
        # Exercise the same JSON state round-trip as the SSH CLI uses.
        checkpoint = json.loads(json.dumps(first['checkpoint']))
        second = self.collect(checkpoint)
        self.assertEqual(second['total']['requests'], 2)
        self.assertEqual(second['old']['requests'], 1)
        self.assertEqual(second['new']['requests'], 1)
        self.assertEqual(second['total']['uniqueSources'], 1)
        self.assertEqual(second['old']['uniqueSources'], 1)
        self.assertEqual(second['new']['uniqueSources'], 1)
        self.assertEqual(self.metric(second, 'loginSuccess', 'old'), 0)
        self.assertEqual(self.metric(second, 'loginSuccess', 'new'), 1)

    def test_identical_new_line_is_still_a_new_request(self):
        same = line()
        self.write(same)
        first = self.collect()
        self.append(same)
        second = self.collect(first['checkpoint'])
        self.assertEqual(second['total']['requests'], 2)
        self.assertEqual(second['new']['requests'], 1)

    def test_renaming_rotation_then_gzip_keeps_checkpoint(self):
        self.write(line(), line('/assets/app.js'))
        first = self.collect()
        rotated = self.directory / 'peopleproject-access.log.1'
        self.app.rename(rotated)
        self.app.write_text('')
        rotation = self.collect(first['checkpoint'])
        self.assertEqual(rotation['new']['requests'], 0)
        self.assertEqual(rotation['total']['requests'], 2)
        compressed = rotated.with_suffix(rotated.suffix + '.gz')
        with gzip.open(compressed, 'wb') as stream:
            stream.write(rotated.read_bytes())
        rotated.unlink()
        compression = self.collect(rotation['checkpoint'])
        self.assertEqual(compression['new']['requests'], 0)
        self.append(line('/api/v1/auth/login', method='POST', when='26/Nov/2026:11:05:00 +0000'))
        appended = self.collect(compression['checkpoint'])
        self.assertEqual(appended['new']['requests'], 1)
        self.assertEqual(appended['total']['requests'], 3)

    def test_copytruncate_and_duplicate_snapshot_do_not_double_old_records(self):
        self.write(line(), line('/assets/app.js'))
        first = self.collect()
        rotated = self.directory / 'peopleproject-access.log.1'
        shutil.copyfile(self.app, rotated)
        duplicate = self.collect(first['checkpoint'])
        self.assertEqual(duplicate['total']['requests'], 2)
        self.assertEqual(duplicate['new']['requests'], 0)
        self.write(line('/api/v1/auth/login', method='POST', when='26/Nov/2026:11:03:00 +0000'))
        truncated = self.collect(duplicate['checkpoint'])
        self.assertEqual(truncated['total']['requests'], 3)
        self.assertEqual(truncated['new']['requests'], 1)
        self.assertEqual(self.metric(truncated, 'loginSuccess', 'new'), 1)

    def test_prefix_snapshots_use_longest_and_ambiguous_segments_fail(self):
        first_line = line()
        self.write(first_line, line('/assets/app.js'))
        first = self.collect()
        rotated = self.directory / 'peopleproject-access.log.1'
        shutil.copyfile(self.app, rotated)
        self.append(line('/api/v1/auth/login', method='POST'))
        longest = self.collect(first['checkpoint'])
        self.assertEqual(longest['total']['requests'], 3)
        self.assertEqual(longest['new']['requests'], 1)
        rotated.write_text(first_line + line('/divergent-snapshot', 404))
        with self.assertRaises((ValueError, RuntimeError, OSError)):
            self.collect(longest['checkpoint'])

    def test_partial_line_is_counted_only_after_completion(self):
        partial = line('/api/v1/auth/login', method='POST').rstrip('\n')
        self.write(line(), partial)
        first = self.collect()
        self.assertEqual(first['total']['requests'], 1)
        self.append('\n')
        second = self.collect(first['checkpoint'])
        self.assertEqual(second['new']['requests'], 1)
        self.assertEqual(self.metric(second, 'loginSuccess', 'new'), 1)

    def test_initial_partial_or_empty_log_can_later_receive_first_record(self):
        self.app.write_text('')
        first = self.collect()
        self.assertEqual(first['total']['requests'], 0)
        partial = line().rstrip('\n')
        self.write(partial)
        second = self.collect(first['checkpoint'])
        self.assertEqual(second['new']['requests'], 0)
        self.append('\n')
        third = self.collect(second['checkpoint'])
        self.assertEqual(third['new']['requests'], 1)

    def test_newness_uses_cursor_not_timestamp_and_window_uses_timestamp(self):
        self.write(line())
        first = self.collect()
        self.append(line('/api/v1/auth/login', method='POST', when='24/Nov/2026:11:00:00 +0000'))
        second = self.collect(first['checkpoint'])
        self.assertEqual(second['new']['requests'], 1)
        self.assertEqual(self.metric(second, 'loginSuccess', 'new'), 1)
        self.assertEqual(self.metric(second, 'loginSuccess', 'window'), 0)
        self.assertEqual(self.metric(second, 'loginSuccess', 'total'), 1)

    def test_timezone_offsets_and_exact_window_boundary(self):
        self.write(
            line(when='25/Nov/2026:12:00:00 +0000'),
            line(when='25/Nov/2026:11:59:59 +0000'),
            line(when='26/Nov/2026:22:00:00 +1100'),
        )
        result = self.collect()
        self.assertEqual(result['total']['requests'], 3)
        self.assertEqual(result['window']['requests'], 2)

    def test_changed_anchor_and_disappeared_history_are_reported(self):
        first_line = line()
        self.write(first_line, line('/assets/app.js'), line('/api/v1/workspace'))
        first = self.collect()
        self.write(first_line, line('/changed', 404), line('/another', 404))
        changed = self.collect(first['checkpoint'])
        self.assertTrue(changed['warnings'])
        self.app.unlink()
        self.generic.write_text(line('/', 308))
        missing = self.collect(changed['checkpoint'])
        self.assertTrue(missing['warnings'])

    def test_corrupt_checkpoint_never_silently_becomes_first_run(self):
        self.write(line())
        for invalid in [{}, {'version': 999}, {'capturedAtUtc': 'not-a-date'}, []]:
            with self.subTest(invalid=invalid):
                with self.assertRaises((ValueError, RuntimeError, TypeError)):
                    self.collect(invalid)

    def test_missing_directory_and_corrupt_gzip_fail_instead_of_advancing(self):
        with self.assertRaises((ValueError, RuntimeError, OSError)):
            core.collect(str(self.directory / 'missing'), now_iso=NOW)
        self.write(line())
        (self.directory / 'peopleproject-access.log.1.gz').write_bytes(b'not a gzip archive')
        with self.assertRaises((ValueError, RuntimeError, OSError, EOFError)):
            self.collect()

    @unittest.skipIf(os.geteuid() == 0, 'root can read mode000; this checks ordinary-user access failure')
    def test_unreadable_matching_log_is_not_silently_skipped(self):
        self.write(line())
        self.generic.write_text(line('/', 308))
        self.generic.chmod(0)
        try:
            with self.assertRaises((ValueError, RuntimeError, OSError)):
                self.collect()
        finally:
            self.generic.chmod(0o600)

    def test_cli_no_save_preserves_cursor_and_saved_runs_advance_once(self):
        self.write(line())
        preview = self.cli('--no-save')
        self.assertEqual(preview.returncode, 0, preview.stderr)
        self.assertFalse(json.loads(preview.stdout)['stateSaved'])
        state = self.directory / 'state/state.json'
        self.assertFalse(state.exists())
        first = self.cli()
        self.assertEqual(first.returncode, 0, first.stderr)
        self.assertTrue(json.loads(first.stdout)['firstRun'])
        before = state.read_bytes()
        self.append(line('/api/v1/auth/login', method='POST'))
        preview = self.cli('--no-save')
        self.assertEqual(preview.returncode, 0, preview.stderr)
        self.assertEqual(json.loads(preview.stdout)['new']['requests'], 1)
        self.assertEqual(state.read_bytes(), before)
        saved = self.cli()
        self.assertEqual(saved.returncode, 0, saved.stderr)
        self.assertEqual(json.loads(saved.stdout)['new']['metrics']['loginSuccess'], 1)
        repeated = self.cli()
        self.assertEqual(repeated.returncode, 0, repeated.stderr)
        self.assertEqual(json.loads(repeated.stdout)['new']['requests'], 0)
        self.assertEqual(state.stat().st_mode & 0o777, 0o600)
        self.assertEqual(state.parent.stat().st_mode & 0o777, 0o700)
        for path in state.parent.glob('*.json'):
            self.assertEqual(path.stat().st_mode & 0o777, 0o600)

    def test_cli_corrupt_state_is_preserved_until_explicit_reset(self):
        self.write(line())
        first = self.cli()
        self.assertEqual(first.returncode, 0, first.stderr)
        state = self.directory / 'state/state.json'
        damaged = b'{not valid JSON'
        state.write_bytes(damaged)
        failed = self.cli()
        self.assertEqual(failed.returncode, 1)
        self.assertEqual(state.read_bytes(), damaged)
        reset = self.cli('--reset-baseline')
        self.assertEqual(reset.returncode, 0, reset.stderr)
        self.assertTrue(json.loads(reset.stdout)['firstRun'])
        self.assertEqual((state.parent / 'previous-state.json').read_bytes(), damaged)

    def test_cli_target_mismatch_and_concurrent_run_do_not_change_state(self):
        self.write(line())
        first = self.cli()
        self.assertEqual(first.returncode, 0, first.stderr)
        state = self.directory / 'state/state.json'
        before = state.read_bytes()
        other = self.directory / 'other'
        other.mkdir()
        (other / 'peopleproject-access.log').write_text(line())
        mismatch = self.cli('--log-dir', str(other))
        self.assertEqual(mismatch.returncode, 1)
        self.assertEqual(state.read_bytes(), before)
        with (state.parent / '.lock').open('rb') as stream:
            fcntl.flock(stream.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
            blocked = self.cli()
            self.assertEqual(blocked.returncode, 1)
            self.assertEqual(state.read_bytes(), before)


if __name__ == '__main__':
    unittest.main(verbosity=2)
