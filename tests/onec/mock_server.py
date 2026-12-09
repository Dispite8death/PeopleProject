#!/usr/bin/env python3
"""Переносимая loopback-fixture teacher API для Windows/учебной1С, без PHP/БД/уведомлений."""
import argparse
from collections import Counter
from datetime import datetime, timezone
import hmac
from http.server import BaseHTTPRequestHandler, HTTPServer
import json
import os
from pathlib import Path
import secrets
import tempfile
import uuid
from mock_model import Model, MockError

ROOT = Path(__file__).resolve().parents[2]
PREFIX = '/events/service/onec/v1/'
SYNTHETIC = '11111111-1111-4111-8111-111111111111'
MARKER = {'owner': 'PeopleProject', 'purpose': 'onec-loopback-fixture', 'version': 1}


def private_write(path, value):
    """Пишет JSON только в подготовленный приватный test-каталог; пароль/токен не выводятся."""
    descriptor, temporary = tempfile.mkstemp(prefix='.fixture-', dir=path.parent)
    try:
        if os.name != 'nt':
            os.fchmod(descriptor, 0o600)
        with os.fdopen(descriptor, 'w', encoding='utf-8') as file:
            json.dump(value, file, ensure_ascii=False, indent=2)
            file.write('\n')
        os.replace(temporary, path)
    finally:
        if os.path.exists(temporary):
            os.unlink(temporary)



def config_directory(value):
    """Запрещает публичный/чужой каталог: только .local проекта, пустой либо с нашим точным marker."""
    directory = (ROOT / value).resolve()
    if not directory.is_relative_to((ROOT / '.local').resolve()):
        raise ValueError('config-dir должен находиться внутри .local проекта')
    marker = directory / '.peopleproject-onec-fixture.json'
    if directory.exists() and any(directory.iterdir()):
        if not marker.is_file() or json.loads(marker.read_text(encoding='utf-8')) != MARKER:
            raise ValueError('Непустой каталог не принадлежит fixture; ничего не изменено')
    directory.mkdir(parents=True, mode=0o700, exist_ok=True)
    private_write(marker, MARKER)
    return directory


class Handler(BaseHTTPRequestHandler):
    """Отвечает только на POST своего префикса и только с случайным Bearer; cookie/Origin запрещены."""
    def log_message(self, format, *args):
        """Отключает штатный stderr-log, чтобы заголовки/URL с токеном не попали в терминал."""

    def do_GET(self):
        """GET не является teacher API и не выдаёт содержимое конфигов или обзор сервера."""
        self.reply(405, {'ok': False, 'error': {'code': 'METHOD_NOT_ALLOWED', 'message': 'Fixture: POST only', 'fields': {}}})

    def do_POST(self):
        """Проверяет границы запроса до обработки; в model поступает только ограниченный JSON-object."""
        try:
            self.connection.settimeout(5)
            if self.headers.get('Origin') is not None or self.headers.get('Cookie') is not None:
                raise MockError(403, 'SERVICE_REQUEST_REQUIRED')
            auth = self.headers.get('Authorization', '')
            if not hmac.compare_digest(auth, 'Bearer ' + self.server.token):
                raise MockError(401, 'UNAUTHORIZED')
            if not self.path.startswith(PREFIX) or '?' in self.path or '#' in self.path:
                raise MockError(404, 'NOT_FOUND')
            if self.headers.get('Content-Type', '').split(';')[0].strip().lower() != 'application/json':
                raise MockError(415, 'UNSUPPORTED_MEDIA_TYPE')
            length = int(self.headers.get('Content-Length', '-1'))
            if not 0 <= length <= 65536:
                raise MockError(413, 'PAYLOAD_TOO_LARGE')
            packet = json.loads(self.rfile.read(length).decode('utf-8-sig'))
            status, data = self.server.model.dispatch(self.path[len(PREFIX):], packet, self.headers.get('Idempotency-Key', ''))
            self.reply(status, {'ok': True, 'data': data})
        except MockError as error:
            self.reply(error.status, {'ok': False, 'error': {'code': error.code, 'message': 'Синтетический тестовый отказ', 'fields': {}}})
        except (ValueError, TypeError, UnicodeError, OSError):
            self.reply(400, {'ok': False, 'error': {'code': 'BAD_REQUEST', 'message': 'Нужен корректный JSON fixture', 'fields': {}}})

    def reply(self, status, packet):
        """Пишет только безопасные счётчики в report; исходные запросы/токен/почта не журналируются."""
        raw = json.dumps(packet, ensure_ascii=False).encode('utf-8')
        self.send_response(status)
        self.send_header('Content-Type', 'application/json; charset=utf-8')
        self.send_header('Content-Length', str(len(raw)))
        self.send_header('Cache-Control', 'no-store')
        self.end_headers()
        self.wfile.write(raw)
        self.server.statuses[str(status)] += 1
        method = self.path[len(PREFIX):] if self.path.startswith(PREFIX) else 'unknown'
        known = {'groups/query', 'availability/query', 'requests', 'requests/query', 'requests/detail', 'requests/responses/query', 'requests/update', 'requests/lifecycle'}
        self.server.methods[method if method in known else 'unknown'] += 1
        self.server.save_report()


class FixtureServer(HTTPServer):
    """Синтетический процесс с последовательной обработкой запросов и без побочных сервисов."""
    def __init__(self, port, instructor, token, directory):
        super().__init__(('127.0.0.1', port), Handler)
        self.model = Model(instructor)
        self.token, self.directory = token, directory
        self.statuses, self.methods = Counter(), Counter()

    def save_report(self):
        """Доказательства хранят только методы/коды/количество заявок, без payload и реквизитов."""
        private_write(self.directory / 'report.json', {'fixtureOnly': True, 'realUniversitySystemsUsed': False,
            'mailOrMaxSent': False, 'requestsCreated': len(self.model.requests), 'acceptedCalls': self.model.calls,
            'idempotentReplays': self.model.replays, 'httpStatuses': dict(self.statuses), 'methods': dict(self.methods),
            'updatedAt': datetime.now(timezone.utc).isoformat()})


def main():
    """Создаёт случайный закрытый токен и service JSON; --instructor-id включает реальную платформенную учётку."""
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--config-dir', default='.local/onec-test')
    parser.add_argument('--port', type=int, default=18865)
    parser.add_argument('--instructor-id', help='UUID текущего пользователя учебной/ПРОФ; отсутствие включает явную синтетическую fixture')
    args = parser.parse_args()
    if not 0 <= args.port <= 65535:
        parser.error('port должен быть 0..65535; bind выполняется только на127.0.0.1')
    try:
        instructor = str(uuid.UUID(args.instructor_id)) if args.instructor_id else SYNTHETIC
        directory = config_directory(args.config_dir)
    except (ValueError, OSError) as error:
        parser.error(str(error))
    token = secrets.token_urlsafe(36)
    server = FixtureServer(args.port, instructor, token, directory)
    config = {'enabled': True, 'testMode': True, 'identityAdapter': 'platform-user' if args.instructor_id else 'synthetic',
        'host': '127.0.0.1', 'port': server.server_address[1], 'basePath': PREFIX.rstrip('/'), 'token': token,
        'protocol': 'http', 'allowPlainHttpFixture': True, 'timezoneOffsetMinutes': 660}
    if not args.instructor_id:
        config['syntheticInstructorExternalId'] = instructor
        config['syntheticInstructorName'] = 'Тестовый преподаватель'
    private_write(directory / 'peopleproject-onec.json', config)
    ready = {'fixtureOnly': True, 'baseUrl': 'http://127.0.0.1:' + str(server.server_address[1]),
        'configFile': str(directory / 'peopleproject-onec.json'), 'identityAdapter': config['identityAdapter'], 'instructorExternalId': instructor}
    private_write(directory / 'ready.json', ready)
    server.save_report()
    print(json.dumps({'ready': True, **ready}, ensure_ascii=False), flush=True)
    try:
        server.serve_forever(poll_interval=0.2)
    except KeyboardInterrupt:
        pass
    finally:
        server.save_report()
        server.server_close()


if __name__ == '__main__':
    main()
