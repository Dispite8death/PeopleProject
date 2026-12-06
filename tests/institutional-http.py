#!/usr/bin/env python3
"""Run SDO HTTP/database scenarios only on an explicitly configured *_test database."""
from http.server import ThreadingHTTPServer
import json
import os
from pathlib import Path
import signal
import socket
import subprocess
import tempfile
import threading
import time
import urllib.request
from institutional.harness import Harness, PHP, ROOT
from institutional.directory_cases import directory_cases, source_document
from institutional.onec_cases import onec_cases
from institutional.cas_cases import cas_cases
from institutional.fake_source import handler_class


def free_port():
    """Reserves an unused loopback port number for a private test server."""
    with socket.socket() as probe:
        probe.bind(('127.0.0.1', 0))
        return probe.getsockname()[1]


def main():
    """Creates private config, fake services and PHP workers; always stops its processes."""
    path = os.environ.get('POKEMON_CONFIG')
    if not path:
        raise SystemExit('POKEMON_CONFIG must point to isolated test JSON.')
    settings = json.loads(Path(path).read_text())
    if not settings['database']['name'].endswith('_test'):
        raise SystemExit('Refusing a non-test database.')
    token = 'test-only-' + 'x' * 48
    state = {'document': source_document(), 'token': token, 'validations': 0, 'used': set()}
    source = ThreadingHTTPServer(('127.0.0.1', 0), handler_class(state))
    thread = threading.Thread(target=source.serve_forever, daemon=True)
    thread.start()
    port = free_port()
    with tempfile.TemporaryDirectory(prefix='sdo-http-') as temporary, tempfile.TemporaryFile() as log:
        folder = Path(temporary)
        config_path = folder / 'config.json'
        base = f'http://127.0.0.1:{port}'
        origin = f'http://127.0.0.1:{source.server_port}'
        settings.update(mode='http', portal={'mode': 'sdo'}, mail={'enabled': False}, max={'enabled': False})
        settings['integrations'] = {'onec': {'enabled': True, 'source': 'onec-test', 'authorProvider': 'svgu-directory', 'token': token, 'allowLoopbackHttp': True},
            'directory': {'enabled': True, 'provider': 'svgu-directory', 'endpoint': origin + '/directory', 'token': token, 'allowLoopbackHttp': True},
            'cas': {'enabled': True, 'provider': 'svgu-directory', 'serverUrl': origin + '/cas', 'serviceUrl': base + '/api/v1/auth/institutional/callback', 'allowLoopbackHttp': True}}
        h = Harness(base, settings, config_path)
        h.save()
        h.php('scripts/migrate.php')
        h.php('tests/backend-fixture.php', 'prepare')
        env = dict(os.environ, POKEMON_CONFIG=str(config_path), PHP_CLI_SERVER_WORKERS='4')
        process = subprocess.Popen(PHP + ['-d', 'session.save_path=' + str(folder), '-S', f'127.0.0.1:{port}', '-t', 'public', 'scripts/serve.php'], env=env, cwd=ROOT, stdout=log, stderr=log, start_new_session=True)
        try:
            wait_server(base, process)
            admin, student, document = directory_cases(h)
            fetched = admin.data('/admin/integrations/directory/fetch-preview', 'POST', {})
            h.check(fetched['counts']['users'] == 4, 'Read-only source adapter retrieves configured canonical export')
            onec_cases(h, admin, student, document)
            cas_cases(h, state)
            print(f'PASS: {h.checks} institutional HTTP/database checks (loopback, no external deliveries)')
        except Exception:
            log.seek(0)
            diagnostic = ROOT / '.local/sdo/institutional-http-error.log'
            diagnostic.write_bytes(log.read())
            diagnostic.chmod(0o600)
            raise
        finally:
            os.killpg(process.pid, signal.SIGTERM)
            process.wait(timeout=10)
            source.shutdown()
            source.server_close()


def wait_server(base, process):
    """Waits for the own server only, fails if PHP exits before readiness."""
    for _ in range(100):
        if process.poll() is not None:
            raise RuntimeError('PHP test server exited.')
        try:
            urllib.request.urlopen(base, timeout=.3).close()
            return
        except OSError:
            time.sleep(.05)
    raise RuntimeError('PHP test server readiness timeout.')


if __name__ == '__main__':
    main()
