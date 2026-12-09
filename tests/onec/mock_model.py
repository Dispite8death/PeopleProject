"""Синтетическая teacher API fixture; не является сервером продукта и никогда не отправляет уведомления."""
from datetime import datetime
import hashlib
import json
import uuid


class MockError(Exception):
    """Фиксированный ответ fixture без реквизитов или текста исходного запроса."""
    def __init__(self, status, code):
        self.status, self.code = status, code


class Model:
    """Хранит только созданные в текущем процессе синтетические заявки и ключи повторов."""
    def __init__(self, instructor):
        self.instructor = instructor
        self.requests, self.keys = {}, {}
        self.calls, self.replays = 0, 0
        self.groups = [{'externalId': 'fixture-group-1', 'name': 'ТЕСТ-ГРУППА-1', 'selectable': True, 'reason': '', 'availability': 'unknown'},
                       {'externalId': 'fixture-group-2', 'name': 'ТЕСТ-ГРУППА-2', 'selectable': True, 'reason': '', 'availability': 'unknown'},
                       {'externalId': 'fixture-blocked', 'name': 'ТЕСТ-ПУСТАЯ-ГРУППА', 'selectable': False, 'reason': 'В группе нет активных студентов', 'availability': 'unknown'}]
        self.calendar = {'fixture-group-1': 'free', 'fixture-group-2': 'free', 'fixture-blocked': 'unknown'}

    def dispatch(self, method, packet, key):
        """Принимает только v1, совпадающий ожидаемый principal и явные поля конкретного метода."""
        if not isinstance(packet, dict) or type(packet.get('schemaVersion')) is not int or packet['schemaVersion'] != 1:
            raise MockError(422, 'VALIDATION_ERROR')
        name = packet.get('instructorName')
        if not isinstance(name, str) or not 1 <= len(name.strip()) <= 120 or any(ord(char) < 32 or ord(char) == 127 for char in name):
            raise MockError(422, 'VALIDATION_ERROR')
        if packet.get('instructorExternalId') != self.instructor:
            raise MockError(403, 'INSTRUCTOR_NOT_MAPPED')
        allowed = {'groups/query': ['offset', 'limit', 'search'], 'availability/query': ['startsAt', 'endsAt', 'offset', 'limit', 'search', 'onlyFree'],
                   'requests': ['externalId', 'request'], 'requests/query': ['offset', 'limit', 'lifecycle'],
                   'requests/detail': ['externalId'], 'requests/responses/query': ['externalId', 'offset', 'limit'], 'requests/update': ['externalId', 'request'], 'requests/lifecycle': ['externalId', 'action']}
        if method not in allowed:
            raise MockError(404, 'NOT_FOUND')
        if set(packet) - {'schemaVersion', 'instructorExternalId', 'instructorName', *allowed[method]}:
            raise MockError(422, 'VALIDATION_ERROR')
        self.calls += 1
        if method in ('requests', 'requests/update', 'requests/lifecycle'):
            return self.mutate(method, packet, key)
        if method == 'groups/query':
            return 200, self.page(self.groups, packet, 'groups')
        if method == 'availability/query':
            return 200, self.availability(packet)
        if method == 'requests/query':
            rows = [self.narrow(item) for item in self.requests.values() if packet.get('lifecycle') in (None, item['lifecycle'])]
            return 200, self.page(rows, packet, 'requests') | {'totals': {'total': len(self.requests), **{state: sum(item['lifecycle'] == state for item in self.requests.values()) for state in ('active', 'cancelled', 'completed')}}}
        if method == 'requests/responses/query':
            return 200, self.page(self.students(self.find(packet)), packet, 'students')
        return 200, self.detail(self.find(packet))

    def availability(self, packet):
        """onlyFree: bool, missing=false/null запрещён; фильтр free+состав применяется до страницы, без внешнего расписания."""
        if type(packet.get('onlyFree', False)) is not bool:
            raise MockError(422, 'VALIDATION_ERROR')
        starts, ends = self.interval(packet)
        rows = []
        for group in self.groups:
            status = self.calendar.get(group['externalId'], 'unknown')
            total = 3 if group['selectable'] else 0
            available = total if status == 'free' else 0
            selectable = group['selectable']
            rows.append(group | {'availability': status, 'selectable': selectable,
                'availableStudents': available, 'totalStudents': total})
        known = any(row['availability'] != 'unknown' for row in rows)
        if packet.get('onlyFree', False):
            rows = [row for row in rows if row['availability'] == 'free' and row['selectable'] and row['availableStudents'] > 0]
        return self.page(rows, packet, 'groups') | {'interval': {'startsAt': starts.isoformat(), 'endsAt': ends.isoformat()}, 'hasKnownSchedule': known}

    def mutate(self, method, packet, key):
        """Повтор того же UUID+содержимого не создаёт вторую заявку; другой пакет даёт409."""
        try:
            uuid.UUID(key)
        except (ValueError, TypeError, AttributeError):
            raise MockError(422, 'IDEMPOTENCY_KEY_REQUIRED')
        digest = hashlib.sha256(json.dumps([method, packet], sort_keys=True, ensure_ascii=False).encode()).hexdigest()
        if key in self.keys:
            old_digest, result = self.keys[key]
            if old_digest != digest:
                raise MockError(409, 'IDEMPOTENCY_CONFLICT')
            self.replays += 1
            return 200, result
        if method == 'requests':
            result = self.create(packet)
            status = 201
        else:
            item = self.find(packet)
            if item['lifecycle'] != 'active':
                raise MockError(409, 'REQUEST_NOT_OPEN')
            if method == 'requests/update':
                fields = packet.get('request')
                if not isinstance(fields, dict) or not fields or set(fields) - {'title', 'description', 'location', 'limit'}:
                    raise MockError(422, 'VALIDATION_ERROR')
                item.update(fields)
            else:
                action = packet.get('action')
                if action not in ('cancel', 'complete'):
                    raise MockError(422, 'VALIDATION_ERROR')
                item['lifecycle'] = 'cancelled' if action == 'cancel' else 'completed'
                item['allowedActions'] = []
            result, status = self.narrow(item), 200
        self.keys[key] = (digest, result.copy())
        return status, result

    def create(self, packet):
        """Создаёт синтетическую заявку; проверяет даты, тип, аудиторию и фиксированные группы fixture."""
        external = packet.get('externalId')
        fields = packet.get('request')
        if not isinstance(external, str) or not 1 <= len(external) <= 64 or external in self.requests or not isinstance(fields, dict):
            raise MockError(422, 'VALIDATION_ERROR')
        allowed = {'title', 'description', 'type', 'location', 'startsAt', 'endsAt', 'audience', 'limit', 'groupExternalIds'}
        if set(fields) - allowed or not all(isinstance(fields.get(name), str) and fields[name].strip() for name in ('title', 'description')):
            raise MockError(422, 'VALIDATION_ERROR')
        self.interval(fields)
        if fields.get('type') not in ('event', 'help') or fields.get('audience') not in ('selected', 'all', 'free'):
            raise MockError(422, 'VALIDATION_ERROR')
        limit = fields.get('limit')
        if limit is not None and (type(limit) is not int or limit < 1):
            raise MockError(422, 'VALIDATION_ERROR')
        groups = fields.get('groupExternalIds', [])
        selectable = {group['externalId'] for group in self.groups if group['selectable']}
        if not isinstance(groups, list) or not all(isinstance(group, str) for group in groups) or (fields['audience'] == 'selected' and (not groups or not set(groups) <= selectable)):
            raise MockError(422, 'VALIDATION_ERROR')
        item = dict(fields, externalId=external, requestId=str(uuid.uuid4()), lifecycle='active', recruitment='open',
                    participantCount=0, reservedCount=0, allowedActions=['edit', 'cancel', 'complete'], workflow='direct')
        self.requests[external] = item
        return self.narrow(item)

    def find(self, packet):
        """Нет общего каталога: неизвестный externalId возвращает404, чужой principal уже отсеян."""
        item = self.requests.get(packet.get('externalId'))
        if item is None:
            raise MockError(404, 'NOT_FOUND')
        return item

    @staticmethod
    def narrow(item):
        """Проекция соответствует teacher DTO и не возвращает токен/контакты/произвольные поля."""
        names = ('externalId', 'requestId', 'workflow', 'title', 'type', 'location', 'startsAt', 'endsAt', 'audience', 'limit', 'lifecycle',
                 'recruitment', 'participantCount', 'reservedCount', 'allowedActions')
        return {name: item.get(name) for name in names}

    def detail(self, item):
        """Краткая/детальная сводка содержит только заведомо тестовые счётчики и учебные группы."""
        request = self.narrow(item) | {'description': item['description']}
        groups = self.selected_groups(item)
        return {'request': request, 'summary': {'groups': {'total': len(groups)},
            'students': {'total': len(groups) * 3, 'pending': len(groups) * 3, 'accepted': 0, 'reserved': 0, 'declined': 0},
            'capacity': {'limit': item.get('limit'), 'accepted': 0, 'remaining': item.get('limit'), 'full': False}},
            'groups': [{'externalId': group['externalId'], 'name': group['name'], 'counts': {'total': 3, 'pending': 3, 'accepted': 0, 'reserved': 0, 'declined': 0}} for group in groups]}

    def selected_groups(self, item):
        """Возвращает только выбранные fixture-группы; без каких-либо ответственных/предварительного согласования."""
        return [group for group in self.groups if group['selectable'] and (item['audience'] != 'selected' or group['externalId'] in item['groupExternalIds'])]

    def students(self, item):
        """Создаёт только вымышленные подписи адресатов, без email, телефона или настоящих данных."""
        return [{'studentName': 'Синтетический студент ' + str(index + 1), 'groupName': group['name'], 'status': 'pending', 'reservePosition': None}
                for group in self.selected_groups(item) for index in range(3)]

    @staticmethod
    def interval(packet):
        """Даты только ISO8601 с явным offset; никакой связи с расписанием университета."""
        try:
            dates = [datetime.fromisoformat(packet[name].replace('Z', '+00:00')) for name in ('startsAt', 'endsAt')]
            if any(value.tzinfo is None for value in dates) or dates[0] >= dates[1]:
                raise ValueError()
            return dates
        except (ValueError, TypeError, KeyError, AttributeError):
            raise MockError(422, 'VALIDATION_ERROR')

    @staticmethod
    def page(rows, packet, name):
        """Ограничивает страницу, не подмешивая неизвестные поля в ответ."""
        offset, limit = packet.get('offset', 0), packet.get('limit', 100)
        if type(offset) is not int or type(limit) is not int or not 0 <= offset <= 100000 or not 1 <= limit <= 100:
            raise MockError(422, 'VALIDATION_ERROR')
        if isinstance(packet.get('search'), str):
            rows = [row for row in rows if packet['search'].casefold() in row.get('name', '').casefold()]
        return {name: rows[offset:offset + limit], 'pagination': {'offset': offset, 'limit': limit, 'total': len(rows)}}
