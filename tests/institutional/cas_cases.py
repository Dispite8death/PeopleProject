"""Проверяет CAS browser round trip с настоящим loopback HTTP и синтетическими билетами."""
from urllib.parse import parse_qs, urlencode, urlparse
from .harness import Client


def callback(client, ticket, state_override=None):
    """Начинает новую browser-state попытку и вручную возвращает билет fake-CAS."""
    status, _body, headers = client.call('/auth/institutional/start')
    client.h.check(status == 303, 'Institutional start redirects to approved CAS')
    location = next(value for key, value in headers.items() if key.lower() == 'location')
    service = parse_qs(urlparse(location).query)['service'][0]
    parts = urlparse(service)
    state = parse_qs(parts.query)['state'][0]
    query = urlencode({'state': state_override or state, 'ticket': ticket})
    return client.call(parts.path.removeprefix('/api/v1') + '?' + query)


def cas_cases(h, fake_state):
    """Проверяет вход нового студента, запрет teacher-only и отсутствие header trust."""
    new = Client(h)
    status, _body, headers = callback(new, 'ST-new-student')
    h.check(status == 303 and next(v for k, v in headers.items() if k.lower() == 'location') == '/', 'Successful CAS returns to own site root')
    workspace = new.data('/workspace')
    h.check(workspace['viewer']['email'] == 'external.student@example.test', 'CAS uses explicit principal mapping')
    h.check(workspace['viewer']['active'] is True, 'Validated CAS activates first institutional login without local password')
    h.check(any(c.name == 'pokemon_sdo_session' for c in new.jar), 'SDO uses isolated session cookie')
    guest = Client(h)
    guest.data('/workspace', expected=401, headers={'X-Forwarded-User': 'admin-principal'})
    initial = h.count('users')
    status, data, _headers = callback(Client(h), 'ST-unknown')
    h.check(status == 403 and data['error']['code'] == 'DIRECTORY_MAPPING_REQUIRED', 'Unknown valid CAS principal is not automatically registered')
    h.check(h.count('users') == initial, 'CAS never creates an email-matched account')
    status, data, _headers = callback(Client(h), 'ST-teacher-only')
    h.check(status == 403 and data['error']['code'] == 'EXTERNAL_TEACHER_PORTAL', 'Teacher-only stays in 1C')
    teacher = h.db("SELECT active FROM users WHERE email='external.teacher@example.test'")[0]
    h.check(int(teacher['active']) == 0, 'Forbidden teacher CAS does not activate local password access')
    status, _data, _headers = callback(Client(h), 'ST-disabled-student')
    h.check(status == 403, 'Directory-disabled identity cannot enter via CAS')
    attempts = fake_state['validations']
    status, _data, _headers = callback(Client(h), 'ST-never-validated', 'wrong-browser-state')
    h.check(status == 403 and fake_state['validations'] == attempts, 'Bad state rejected before contacting source')
    h.php('tests/backend-fixture.php', 'activate-user', h.db("SELECT id FROM users WHERE email='external.teacher@example.test'")[0]['id'])
    Client(h, 'external.teacher@example.test', expected=403)
    h.check(h.count('email_outbox') == 0 and h.count('max_outbox') == 0, 'SSO/activation/sync did not queue messages')
