#!/usr/bin/env python3
"""Реальный loopback HTTP MVC-стенд: только синтетическая *_test БД, никакого ЛК/почты.

POKEMON_CONFIG=/absolute/test-config.json python3 tests/portal-http.py
--serve оставляет три тестовых представления до Ctrl+C для просмотра в браузере.
Очищает только явно указанную тестовую БД; параллельно с другими DB runner не запускать.
"""
import argparse
from contextlib import ExitStack
import hashlib
import http.cookiejar
import json
import os
from pathlib import Path
import re
import signal
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

ROOT = Path(__file__).resolve().parents[1]
PHP = ['bash', str(ROOT / 'scripts/php.sh')]


class NoRedirect(urllib.request.HTTPRedirectHandler):
    """Сохраняет 303 для проверки native POST/redirect/GET вместо скрытого перехода."""
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


class Browser:
    """Один независимый cookie jar синтетического host; личность фиксируется сервером."""
    def __init__(self, base):
        self.base = base
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()), NoRedirect())

    def request(self, path, fields=None, *, json_mode=False, headers=None):
        """Возвращает status/body/headers; произвольные внешние URL не принимает."""
        assert path.startswith('/') and not path.startswith('//')
        request_headers = dict(headers or {})
        body = None
        if json_mode:
            request_headers['Accept'] = 'application/json'
        if fields is not None:
            if json_mode:
                body = json.dumps(fields).encode()
                request_headers['Content-Type'] = 'application/json'
            else:
                body = urllib.parse.urlencode(fields).encode()
                request_headers['Content-Type'] = 'application/x-www-form-urlencoded'
        request = urllib.request.Request(self.base + path, body, request_headers)
        try:
            response = self.opener.open(request, timeout=8)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            return response.status, response.read().decode(), response.headers


def check(condition, message):
    """Считает только прошедшие проверки, при ошибке останавливает прогон."""
    if not condition:
        raise AssertionError(message)
    check.count += 1


check.count = 0


def php(env, *args):
    """Запускает CLI с явным тестовым конфигом; секреты stdout не печатаются."""
    return subprocess.run(PHP + list(args), cwd=ROOT, env=env, check=True, text=True, capture_output=True).stdout


def launch(stack, directory, env, actor):
    """Поднимает отдельный loopback host со статической синтетической личностью."""
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        port = sock.getsockname()[1]
    session_dir = directory / actor
    session_dir.mkdir()
    process_env = env | {'POKEMON_MVC_TEST_MODE': 'synthetic-only', 'POKEMON_MVC_TEST_ACTOR': actor}
    log = stack.enter_context((directory / (actor + '.log')).open('w+'))
    process = subprocess.Popen(PHP + ['-d', f'session.save_path={session_dir}', '-S', f'127.0.0.1:{port}',
                                     'tests/portal/serve.php'], cwd=ROOT, env=process_env, stdout=log, stderr=log,
                               start_new_session=True)
    stack.callback(stop, process)
    client = Browser(f'http://127.0.0.1:{port}')
    for _ in range(80):
        try:
            if client.request('/events')[0] == 200:
                return client
        except (OSError, urllib.error.URLError):
            pass
        if process.poll() is not None:
            break
        time.sleep(0.05)
    raise RuntimeError('Синтетический MVC HTTP-стенд не запустился; проверьте локальный runtime/БД.')


def stop(process):
    """Освобождает только собственную группу PHP-сервера после теста/Ctrl+C."""
    if process.poll() is None:
        os.killpg(process.pid, signal.SIGTERM)
        try:
            process.wait(timeout=5)
        except subprocess.TimeoutExpired:
            os.killpg(process.pid, signal.SIGKILL)
            process.wait()


def csrf(client, path='/events/requests/portal-event'):
    """Извлекает CSRF своей формы, не реальной университетской сессии."""
    status, body, _ = client.request(path)
    check(status == 200, 'Own page opens.')
    return re.search(r'name="_csrf" value="([a-f0-9]+)"', body)[1]


def event_cases(student, outsider):
    """Проверяет браузерную цепочку собственных/чужих приглашений и ответа."""
    _, body, _ = student.request('/events')
    check('&lt;script&gt;' in body and '<script>alert(1)</script>' not in body, 'Untrusted title is escaped in list.')
    check('/events/requests/portal-event' in body, 'Personal invitation has module link.')
    check('/requests/portal-event' not in outsider.request('/events')[1], 'Same group and authorship do not expose event.')
    check(outsider.request('/events/requests/portal-event')[0] == 404, 'Direct foreign event is hidden.')
    check(student.request('/events/invitations/portal-invite/respond')[0] == 405, 'GET cannot perform command.')
    token = csrf(student)
    target = '/events/invitations/portal-invite/respond'
    command = {'action': 'accept', '_csrf': token, 'operationKey': 'portal-http-accept'}
    check(student.request(target, command | {'_csrf': 'wrong'}, json_mode=True)[0] == 403, 'Invalid CSRF rejected.')
    check(student.request(target, command | {'userId': 'admin'}, json_mode=True)[0] == 422, 'Forged identity field rejected.')
    first = student.request(target, command, json_mode=True)
    check(first[0] == 200 and json.loads(first[1])['redirect'].endswith('/portal-event'), 'JSON accept succeeds.')
    check(student.request(target, command, json_mode=True)[:2] == first[:2], 'Exact retry returns same result.')
    check(student.request(target, command | {'action': 'withdraw'}, json_mode=True)[0] == 409, 'Changed retry conflicts.')
    status, _, headers = student.request(target, {'action': 'withdraw', '_csrf': token, 'operationKey': 'portal-http-withdraw'})
    check(status == 303 and headers['Location'] == '/events/requests/portal-event', 'No-JS form redirects after withdrawal.')
    check(student.request(target, command | {'operationKey': 'portal-http-return'}, json_mode=True)[0] == 409, 'Withdrawal remains final.')


def settings_cases(admin, student, stored):
    """Проверяет HTML/JSON настройки, секрет только на диске и запрет незаданных адресов."""
    path = '/events/admin/source'
    check(student.request(path)[0] == 403, 'Source settings are admin-only.')
    token = csrf(admin, path)
    fields = {'_csrf': token, 'host': 'mysql.example.test', 'port': '3306', 'database': 'catalog',
              'username': 'readonly_test', 'tls': '1', 'password': 'synthetic-never-a-real-password'}
    result = admin.request(path, fields)
    check(result[0] == 303, 'Native source form converts port and missing checkbox.')
    saved = json.loads(stored.read_text())['settings']
    check(saved['enabled'] is False and saved['port'] == 3306 and saved['tls'] is True, 'Strict stored types preserved.')
    check(saved['password'] == fields['password'] and stored.stat().st_mode & 0o777 == 0o600, 'Secret file is private.')
    check(fields['password'] not in admin.request(path)[1], 'Saved password is never rendered.')
    check(admin.request(path, fields | {'password': ''})[0] == 303, 'Blank password preserves saved secret.')
    check(json.loads(stored.read_text())['settings']['password'] == fields['password'], 'Empty input does not erase secret.')
    before = stored.read_bytes()
    result = admin.request(path + '/test', fields, json_mode=False)
    check(result[0] == 403 and 'SOURCE_HOST_NOT_ALLOWED' not in result[1], 'Default-deny policy returns safe HTML.')
    check(stored.read_bytes() == before, 'Testing a candidate never saves it.')
    check(fields['password'] not in result[1], 'Failure response has no password.')
    strict = {key: value for key, value in fields.items() if key != 'password'} | {'enabled': False, 'tls': True}
    check(admin.request(path, strict, json_mode=True)[0] == 422, 'JSON string port is not coerced.')
    check(admin.request(path, fields | {'password': '', 'clearPassword': '1'})[0] == 303, 'Explicit password removal succeeds.')
    check(json.loads(stored.read_text())['settings']['password'] == '', 'Explicit removal clears secret.')


def main():
    """Готовит изолированные fixtures, выполняет HTTP-проверки и освобождает ресурсы."""
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--serve', action='store_true')
    args = parser.parse_args()
    config_file = Path(os.environ.get('POKEMON_CONFIG', ''))
    if not config_file.is_file():
        raise SystemExit('Set POKEMON_CONFIG to an isolated *_test JSON configuration.')
    original = config_file.read_bytes()
    config = json.loads(original)
    if not config['database']['name'].endswith('_test'):
        raise SystemExit('Only an explicitly selected *_test database may be reset.')
    for key in ['mail', 'max']:
        config.setdefault(key, {})['enabled'] = False
    config['integrations'] = {}
    with tempfile.TemporaryDirectory(prefix='portal-mvc-') as name, ExitStack() as stack:
        directory = Path(name)
        private = directory / 'config.json'
        private.write_text(json.dumps(config))
        private.chmod(0o600)
        stored = directory / 'source.json'
        env = os.environ | {'POKEMON_CONFIG': str(private), 'POKEMON_EVENTS_SETTINGS_FILE': str(stored)}
        for script in [('scripts/migrate.php',), ('tests/backend-fixture.php', 'prepare'), ('tests/portal/fixture.php',)]:
            php(env, *script)
        clients = {actor: launch(stack, directory, env, actor) for actor in ['student', 'outsider', 'admin']}
        if args.serve:
            print('\n'.join(f'{actor}: {client.base}/events' for actor, client in clients.items()), flush=True)
            try:
                while True:
                    time.sleep(1)
            except KeyboardInterrupt:
                return
        event_cases(clients['student'], clients['outsider'])
        settings_cases(clients['admin'], clients['student'], stored)
        check(hashlib.sha256(config_file.read_bytes()).digest() == hashlib.sha256(original).digest(), 'Original config unchanged.')
        print(f'Portal MVC HTTP: PASS {check.count} checks; synthetic loopback only.')


if __name__ == '__main__':
    main()
