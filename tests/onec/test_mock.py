#!/usr/bin/env python3
"""Тесты синтетического контракта fixture; отдельного mock-сервера продукта не создают."""
import json
from pathlib import Path
import secrets
import tempfile
import threading
import unittest
import urllib.error
import urllib.request
import uuid
from mock_model import Model, MockError
from mock_server import ROOT, FixtureServer, SYNTHETIC, PREFIX


class ModelTests(unittest.TestCase):
    """Проверяет маршруты, fixed identity, сводки и идемпотентность на вымышленных данных."""
    def setUp(self):
        """Каждый тест получает отдельное состояние без файлов/почтовых адресов/реальных людей."""
        self.model = Model(SYNTHETIC)
        self.common = {'schemaVersion': 1, 'instructorExternalId': SYNTHETIC, 'instructorName': 'Тестовый преподаватель'}
        self.packet = self.common | {'externalId': str(uuid.uuid4()), 'request': {'title': '[ТЕСТ] Заявка', 'description': 'Fixture only',
            'type': 'event', 'location': 'Fixture', 'startsAt': '2027-03-15T10:00:00+11:00', 'endsAt': '2027-03-15T11:00:00+11:00',
            'audience': 'selected', 'limit': 1, 'groupExternalIds': ['fixture-group-1']}}

    def test_principal_and_fields(self):
        """Подмена автора и неизвестное поле отклоняются без создания заявок."""
        for packet, status in [(self.common | {'instructorExternalId': 'other'}, 403), (self.common | {'authorId': 'injected'}, 422)]:
            with self.assertRaises(MockError) as error:
                self.model.dispatch('groups/query', packet, '')
            self.assertEqual(error.exception.status, status)
        self.assertEqual(self.model.requests, {})

    def test_idempotency_and_detail(self):
        """Повтор команды сохраняет requestId, другой пакет с тем же ключом даёт409."""
        key = str(uuid.uuid4())
        status, created = self.model.dispatch('requests', self.packet, key)
        self.assertEqual(status, 201)
        self.assertEqual(self.model.dispatch('requests', self.packet, key), (200, created))
        with self.assertRaises(MockError) as error:
            self.model.dispatch('requests', self.packet | {'externalId': 'changed'}, key)
        self.assertEqual(error.exception.status, 409)
        _, detail = self.model.dispatch('requests/detail', self.common | {'externalId': self.packet['externalId']}, '')
        self.assertIn('reserved', detail['summary']['students'])
        self.assertEqual(detail['summary']['capacity']['limit'], 1)
        self.assertEqual(len(self.model.requests), 1)

    def test_cancelled_lifecycle(self):
        """После отмены повторная lifecycle-команда не возобновляет набор."""
        self.model.dispatch('requests', self.packet, str(uuid.uuid4()))
        _, item = self.model.dispatch('requests/lifecycle', self.common | {'externalId': self.packet['externalId'], 'action': 'cancel'}, str(uuid.uuid4()))
        self.assertEqual(item['lifecycle'], 'cancelled')
        with self.assertRaises(MockError) as error:
            self.model.dispatch('requests/lifecycle', self.common | {'externalId': self.packet['externalId'], 'action': 'complete'}, str(uuid.uuid4()))
        self.assertEqual(error.exception.status, 409)

    def test_groups_and_availability(self):
        """В fixture видна запрещённая группа с причиной; свободность явно синтетическая."""
        _, data = self.model.dispatch('groups/query', self.common, '')
        self.assertEqual(len(data['groups']), 3)
        self.assertFalse(data['groups'][-1]['selectable'])
        self.assertTrue(data['groups'][-1]['reason'])
        _, data = self.model.dispatch('availability/query', self.common | {key: self.packet['request'][key] for key in ('startsAt', 'endsAt')}, '')
        self.assertTrue(data['hasKnownSchedule'])
        with self.assertRaises(MockError):
            self.model.dispatch('availability/query', self.common | {'startsAt': '2027-03-15T10:00:00', 'endsAt': '2027-03-15T11:00:00'}, '')

    def test_only_free_filters_before_page(self):
        """busy/unknown/пустые исключаются до подсчёта total/offset, отсутствие флага сохраняет весь каталог."""
        interval = {key: self.packet['request'][key] for key in ('startsAt', 'endsAt')}
        self.model.calendar['fixture-group-2'] = 'busy'
        self.model.calendar['fixture-blocked'] = 'free'
        self.model.groups += [{'externalId': name, 'name': name, 'selectable': True, 'reason': '', 'availability': 'unknown'}
            for name in ['unknown-extra', 'free-last']]
        self.model.calendar['free-last'] = 'free'
        _, data = self.model.dispatch('availability/query', self.common | interval | {'onlyFree': True, 'offset': 1, 'limit': 1}, '')
        self.assertEqual(data['pagination'], {'offset': 1, 'limit': 1, 'total': 2})
        self.assertEqual([row['externalId'] for row in data['groups']], ['free-last'])
        for flag in [None, 'true', 1]:
            with self.assertRaises(MockError) as error:
                self.model.dispatch('availability/query', self.common | interval | {'onlyFree': flag}, '')
            self.assertEqual(error.exception.status, 422)
        _, all_groups = self.model.dispatch('availability/query', self.common | interval, '')
        self.assertEqual(all_groups['pagination']['total'], 5)
        by_id = {group['externalId']: group for group in all_groups['groups']}
        self.assertTrue(by_id['fixture-group-2']['selectable'])
        self.assertTrue(by_id['unknown-extra']['selectable'])
        self.assertFalse(by_id['fixture-blocked']['selectable'])
        self.assertTrue(by_id['fixture-blocked']['reason'])


class HttpTests(unittest.TestCase):
    """Настоящий loopback HTTP с отказами без Origin/Cookie/CORS и без публикации секрета."""
    def test_http_boundary(self):
        """Проверяет отсутствующий Bearer, запрос браузера и правильный машинный POST."""
        with tempfile.TemporaryDirectory(prefix='onec-http-unit-', dir=ROOT / '.local') as folder:
            token = secrets.token_urlsafe(36)
            server = FixtureServer(0, SYNTHETIC, token, Path(folder))
            thread = threading.Thread(target=server.serve_forever, daemon=True)
            thread.start()
            try:
                for headers, expected in [({}, 401), ({'Authorization': 'Bearer ' + token, 'Origin': 'https://example.test'}, 403),
                                          ({'Authorization': 'Bearer ' + token}, 200)]:
                    body = json.dumps({'schemaVersion': 1, 'instructorExternalId': SYNTHETIC, 'instructorName': 'Тестовый преподаватель'}).encode()
                    request = urllib.request.Request('http://127.0.0.1:' + str(server.server_address[1]) + PREFIX + 'groups/query', data=body,
                        headers=headers | {'Content-Type': 'application/json'}, method='POST')
                    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
                    try:
                        response = opener.open(request, timeout=2)
                    except urllib.error.HTTPError as error:
                        response = error
                    with response:
                        self.assertEqual(response.status, expected)
                        self.assertNotIn(token, response.read().decode())
                self.assertNotIn(token, (Path(folder) / 'report.json').read_text())
            finally:
                server.shutdown()
                thread.join(timeout=3)
                server.server_close()


if __name__ == '__main__':
    unittest.main()
