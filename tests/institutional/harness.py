"""HTTP/SQL стенд SDO без внешних библиотек и без вывода секретов."""
import http.cookiejar
import json
import os
from pathlib import Path
import subprocess
import urllib.error
import urllib.request
import uuid

ROOT = Path(__file__).resolve().parents[2]
PHP = ['bash', str(ROOT / 'scripts/php.sh')]


class NoRedirect(urllib.request.HTTPRedirectHandler):
    """Оставляет CAS redirect наблюдаемым, не имитирует браузер за границы стенда."""
    def redirect_request(self, request, file, code, message, headers, newurl):
        """Возвращает None: тест сам проверяет Location и продолжает нужной сессией."""
        return None


class Harness:
    """Объединяет тестовую конфигурацию, счётчик проверок и доступ к своей БД."""
    def __init__(self, base, config, config_path):
        """base: loopback URL; config: приватный dict; config_path: временный файл."""
        self.base, self.config, self.path = base, config, config_path
        self.checks = 0

    def check(self, condition, message):
        """Увеличивает счётчик или выдаёт безопасное описание нарушения без payload."""
        if not condition:
            raise AssertionError(message)
        self.checks += 1

    def save(self):
        """Записывает только тестовый конфиг 0600; новый PHP-запрос читает его заново."""
        self.path.write_text(json.dumps(self.config))
        self.path.chmod(0o600)

    def php(self, *args, input=None):
        """Запускает собственный PHP CLI с тем же *_test конфигом, возвращает stdout."""
        env = dict(os.environ, POKEMON_CONFIG=str(self.path))
        result = subprocess.run(PHP + list(args), input=input, env=env, cwd=ROOT, capture_output=True, text=True)
        if result.returncode:
            raise RuntimeError('Test PHP operation failed: ' + result.stderr[-700:])
        return result.stdout

    def db(self, sql, params=()):
        """Выполняет подготовленный SQL только в *_test; параметры идут по stdin."""
        code = '''require 'app/database.php';
if (!str_ends_with(app_config()['database']['name'], '_test')) exit(1);
$v=json_decode(stream_get_contents(STDIN),true,64,JSON_THROW_ON_ERROR);
$q=database()->prepare($v['sql']);$q->execute($v['params']);
echo json_encode($q->columnCount()?$q->fetchAll():[],JSON_THROW_ON_ERROR);'''
        return json.loads(self.php('-r', code, input=json.dumps({'sql': sql, 'params': list(params)})))

    def count(self, table):
        """Считает строки одной из заранее фиксированных таблиц сценария."""
        allowed = {'users', 'requests', 'notifications', 'email_outbox', 'max_outbox', 'integration_requests', 'integration_receipts', 'directory_sync_runs'}
        if table not in allowed:
            raise ValueError('Unexpected table')
        return int(self.db('SELECT COUNT(*) AS n FROM ' + table)[0]['n'])


class Client:
    """Независимая HTTP-сессия с cookie jar и CSRF, не печатающая токены."""
    def __init__(self, harness, email=None, password='test-only-password', expected=200):
        """Создаёт гостевую сессию и при email выполняет вход с ожидаемым статусом."""
        self.h = harness
        self.jar = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar), NoRedirect())
        self.csrf = self.data('/auth/session')['csrfToken']
        if email:
            body = self.data('/auth/login', 'POST', {'email': email, 'password': password}, expected=expected)
            if expected == 200:
                self.csrf = body['csrfToken']

    def call(self, path, method='GET', body=None, headers=None, csrf=True, key=None):
        """Возвращает status/data/headers; авторизация сервиса задаётся отдельно от cookie."""
        values = {'Accept': 'application/json'}
        if body is not None:
            values.update({'Content-Type': 'application/json', 'Idempotency-Key': key or str(uuid.uuid4())})
            if csrf:
                values['X-CSRF-Token'] = self.csrf
        values.update(headers or {})
        request = urllib.request.Request(self.h.base + '/api/v1' + path, data=json.dumps(body).encode() if body is not None else None, headers=values, method=method)
        try:
            response = self.opener.open(request, timeout=20)
        except urllib.error.HTTPError as error:
            response = error
        text = response.read().decode()
        data = json.loads(text) if text.lstrip().startswith('{') else None
        return response.status, data, dict(response.headers)

    def data(self, path, method='GET', body=None, expected=200, **options):
        """Проверяет статус, выдаёт data либо error без вывода исходного запроса."""
        status, payload, _headers = self.call(path, method, body, **options)
        code = (payload or {}).get('error', {}).get('code', '')
        self.h.check(status == expected, f'{method} {path.split("?")[0]} expected {expected}, received {status}/{code}')
        return payload.get('data', payload.get('error')) if payload else None
