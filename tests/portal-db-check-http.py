#!/usr/bin/env python3
"""Проверяет 404 до чтения приватного конфига: только временный loopback HTTP-сервер."""
from pathlib import Path
import os
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.request

ROOT = Path(__file__).resolve().parents[1]


def check_http_guard():
    """Создаёт тестовый PHP-маркер, но HTTP-вызов не должен его выполнить; всё временное удаляется."""
    with tempfile.TemporaryDirectory(prefix='portal-probe-http-') as folder:
        directory = Path(folder)
        marker = directory / 'config-was-read'
        private = directory / 'private.php'
        private.write_text('<?php file_put_contents(' + repr(str(marker)) + ", 'read'); return [];", encoding='utf8')
        private.chmod(0o600)
        with socket.socket() as listener:
            listener.bind(('127.0.0.1', 0))
            port = listener.getsockname()[1]
        env = os.environ | {'EVENTS_PORTAL_CONFIG': str(private)}
        command = ['bash', 'scripts/php.sh', '-S', f'127.0.0.1:{port}', 'scripts/sdo/portal-db-check.php']
        with (directory / 'server.log').open('wb') as log:
            process = subprocess.Popen(command, cwd=ROOT, env=env, stdout=log, stderr=log)
            try:
                result = None
                opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
                for _ in range(50):
                    try:
                        response = opener.open(f'http://127.0.0.1:{port}/?profile=students', timeout=1)
                        result = (response.status, response.read())
                        break
                    except urllib.error.HTTPError as error:
                        result = (error.code, error.read())
                        break
                    except urllib.error.URLError:
                        time.sleep(0.1)
                assert result == (404, b''), 'HTTP entry did not return empty 404'
                assert not marker.exists(), 'HTTP entry executed private config'
            finally:
                process.terminate()
                try:
                    process.wait(timeout=5)
                except subprocess.TimeoutExpired:
                    process.kill()
                    process.wait(timeout=5)
        print('PASS: 2 portal DB probe HTTP guard checks (loopback, no DB)')


if __name__ == '__main__':
    check_http_guard()
