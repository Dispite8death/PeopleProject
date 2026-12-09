"""Проверяет CLI-only границу без БД/реальных конфигов и без открытия браузера."""
from pathlib import Path
import http.client
import os
import socket
import subprocess
import tempfile
import time

ROOT = Path(__file__).resolve().parents[1]


def main():
    """Открывает только loopback PHP-server; HTTP должен вернуть404 до чтения конфигов."""
    with tempfile.TemporaryDirectory(prefix='source-groups-http-') as folder:
        marker = Path(folder) / 'config-was-read'
        config = Path(folder) / 'private.php'
        config.write_text('<?php file_put_contents(' + repr(str(marker)) + ', "read"); return [];')
        config.chmod(0o600)
        with socket.socket() as probe:
            probe.bind(('127.0.0.1', 0))
            port = probe.getsockname()[1]
        env = dict(os.environ, EVENTS_PORTAL_CONFIG=str(config))
        process = subprocess.Popen(['bash', str(ROOT / 'scripts/php.sh'), '-S', f'127.0.0.1:{port}', '-t', str(ROOT)],
                                   env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        try:
            for _ in range(50):
                try:
                    connection = http.client.HTTPConnection('127.0.0.1', port, timeout=2)
                    connection.request('GET', '/scripts/sdo/source-groups.php?apply=1')
                    response = connection.getresponse()
                    body = response.read()
                    connection.close()
                    break
                except OSError:
                    time.sleep(.05)
            else:
                raise RuntimeError('Loopback test server did not start')
            assert response.status == 404 and body == b'', 'CLI endpoint exposed HTTP output'
            assert not marker.exists(), 'HTTP read private config before rejecting request'
            print('PASS: 2 source CLI HTTP guard checks (loopback only)')
        finally:
            process.terminate()
            process.wait(timeout=5)


if __name__ == '__main__':
    main()
