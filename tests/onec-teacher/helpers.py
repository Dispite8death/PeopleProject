"""Проверки нового server-to-server контракта только на loopback/_test, без публикации реквизитов."""
import copy
import json
import urllib.error
import urllib.request

TEACHER_A = '11111111-1111-1111-1111-111111111111'
TEACHER_B = '22222222-2222-2222-2222-222222222222'
STUDENT = '33333333-3333-3333-3333-333333333333'
PREFIX = '/events/service/onec/v1'


def seed(h):
    """Вставляет только синтетические explicit mappings и external-only учителей в *_test."""
    h.db("INSERT INTO directory_sources(id,label) VALUES('teacher-test-directory','Synthetic only')")
    h.db("UPDATE users SET active=0 WHERE id='teacher'")
    h.db("INSERT INTO users(id,name,email,password_hash,active) SELECT 'teacher-b','Teacher B','teacher-b@example.test',password_hash,0 FROM users WHERE id='teacher'")
    h.db("INSERT INTO user_roles(user_id,role) VALUES('teacher-b','teacher')")
    h.db("INSERT INTO users(id,name,email,password_hash,active) SELECT 'student3','student3','student3@example.test',password_hash,1 FROM users WHERE id='student'")
    h.db("INSERT INTO user_roles(user_id,role) VALUES('student3','student')")
    h.db("INSERT INTO group_memberships(user_id,group_id) VALUES('outsider','g1'),('student3','g1')")
    h.db("UPDATE study_groups SET status='draft',curator_id=NULL,leader_id=NULL WHERE id='g1'")
    for external, local in [('catalog-person-a', 'teacher'), ('catalog-person-b', 'teacher-b'), ('catalog-student', 'student')]:
        h.db("INSERT INTO directory_users(provider_id,external_id,user_id,login_id,source_hash) VALUES('teacher-test-directory',?,?,?,?)", [external, local, external, '0' * 64])
    for source in ['teacher-test-source', 'other-source']:
        for external, local in [(TEACHER_A, 'teacher'), (TEACHER_B, 'teacher-b')]:
            h.php('scripts/sdo/onec-bind.php', '--source=' + source, '--platform-user=' + external, '--user=' + local, '--confirm')
    h.db("INSERT INTO onec_teacher_identities(source_id,platform_user_id,user_id,identity_kind) VALUES('teacher-test-source',?,'student','uuid')", [STUDENT])
    h.db("INSERT INTO study_groups(id,name,faculty,status) VALUES('draft-g','Synthetic draft','','draft'),('unmapped-g','Synthetic unmapped','','draft')")
    for external, local in [('group-one', 'g1'), ('group-draft', 'draft-g')]:
        h.db("INSERT INTO directory_groups(provider_id,external_id,group_id,source_hash) VALUES('teacher-test-directory',?,?,?)", [external, local, '0' * 64])


class ServiceClient:
    """Не имеет cookie jar или браузерного CSRF; Bearer хранится только в закрытом тестовом config."""
    def __init__(self, h, teacher=TEACHER_A):
        """h: изолированный Harness, teacher: синтетический server principal."""
        self.h, self.teacher = h, teacher

    def call(self, operation, extra=None, expected=200, key=None, headers=None, token=True, method='POST', raw=None):
        """Выполняет запрос и печатает только безопасные статусы при ошибке, не token/body."""
        body = {'schemaVersion': 1, 'instructorExternalId': self.teacher, 'instructorName': 'Synthetic Instructor ' + self.teacher}
        body.update(extra or {})
        values = {'Content-Type': 'application/json', 'Accept': 'application/json'}
        if token:
            values['Authorization'] = 'Bearer ' + self.h.config['integrations']['onec']['token']
        if key is not None:
            values['Idempotency-Key'] = key
        values.update(headers or {})
        request = urllib.request.Request(self.h.base + PREFIX + operation,
            data=json.dumps(body).encode() if raw is None else raw, headers=values, method=method)
        try:
            response = urllib.request.urlopen(request, timeout=20)
        except urllib.error.HTTPError as error:
            response = error
        payload = json.load(response)
        code = payload.get('error', {}).get('code', '')
        self.h.check(response.status == expected, f'teacherAPI {operation} expected {expected}, received {response.status}/{code}')
        self.h.check(payload.get('ok') is (expected < 400), 'Explicit v1 success/error envelope')
        self.h.check('Access-Control-Allow-Origin' not in response.headers, 'Service does not enable browser CORS')
        return payload.get('data', payload.get('error')), dict(response.headers)


def create_body(start, end, external='teacher-event-a'):
    """Контракт формы, не содержащий локального authorId; UUID учителя добавляет server-side клиент."""
    return {'externalId': external, 'request': {'title': 'Synthetic teacher event', 'description': 'No real people', 'type': 'event',
        'location': 'Synthetic room', 'startsAt': start.isoformat(), 'endsAt': end.isoformat(), 'audience': 'selected',
        'limit': 1, 'groupExternalIds': ['group-one']}}


def privacy(h, value):
    """Проверяет рекурсивно, что teacherAPI не возвращает широкий workspace или персональные контакты."""
    if isinstance(value, dict):
        h.check(not set(value).intersection({'authorId', 'viewer', 'users', 'email', 'phone', 'phone_number', 'password_hash'}), 'No broad/user/contact fields in service DTO')
        for child in value.values():
            privacy(h, child)
    elif isinstance(value, list):
        for child in value:
            privacy(h, child)


def workflow(h, start, end):
    """Конечные операции A/B, расписание, резерв, изменения и отзыв доступа проверяют настоящий PHP/PDO."""
    a, b = ServiceClient(h), ServiceClient(h, TEACHER_B)
    authentication_cases(h, a)
    groups, headers = a.call('/groups/query')
    h.check('Set-Cookie' not in headers, 'Standalone service route does not create browser session')
    by_id = {g['externalId']: g for g in groups['groups']}
    h.check(by_id['group-one']['selectable'] and not by_id['group-draft']['selectable'], 'Mapped group with students needs no curator/leader, empty roster stays disabled with reason')
    h.check(bool(by_id['group-draft']['reason']) and not by_id[None]['selectable'], 'Unmapped groups explain unavailable selection')
    privacy(h, groups)
    interval = {'startsAt': start.isoformat(), 'endsAt': end.isoformat()}
    unknown, _ = a.call('/availability/query', interval)
    h.check(not unknown['hasKnownSchedule'] and all(g['availability'] == 'unknown' for g in unknown['groups']), 'No schedule is unknown, never implicitly free')
    body = create_body(start, end)
    request, _ = a.call('/requests', body, expected=201, key='teacher-create-key-0001')
    h.check(request['workflow'] == 'direct' and h.db("SELECT COUNT(*) AS n FROM group_approvals WHERE request_id=? AND (decision<>'approved' OR decided_by IS NOT NULL OR decided_role IS NOT NULL OR decided_at IS NOT NULL)", [request['requestId']])[0]['n'] == 0, 'Direct technical group registry has no pending approval or human decision')
    h.check(h.db('SELECT COUNT(*) AS n FROM invitations WHERE request_id=?', [request['requestId']])[0]['n'] == 4, 'Personal invitations exist immediately for source roster')
    count = h.count('notifications')
    a.call('/requests', body, key='teacher-create-key-0001')
    a.call('/requests', body, key='teacher-create-key-0002')
    h.check(h.count('requests') == 1 and h.count('notifications') == count, 'Create replay deduplicates request and notifications with stable externalId/key')
    changed = copy.deepcopy(body)
    changed['request']['title'] = 'Changed under same external id'
    a.call('/requests', changed, expected=409, key='teacher-create-key-0003')
    b.call('/requests/detail', {'externalId': body['externalId']}, expected=404)
    b.call('/requests/responses/query', {'externalId': body['externalId']}, expected=404)
    b.call('/requests', body, expected=404, key='teacher-other-key-0001')
    a.call('/requests', {**body, 'authorId': 'admin'}, expected=422, key='teacher-spoof-key-0001')
    a.call('/requests', body, expected=400)
    ServiceClient(h, STUDENT).call('/requests/query')
    ServiceClient(h, 'missing-map').call('/requests/query', expected=422)
    list_b, _ = b.call('/requests/query')
    h.check(list_b['requests'] == [], 'Knowing another externalId cannot list their origin')
    body_b = create_body(start, end, 'teacher-event-b')
    b.call('/requests', body_b, expected=201, key='teacher-b-create-key-0001')
    source_and_pagination(h, a, b, body)
    summary_and_commands(h, a, b, body, request)
    scheduling(h, a, interval, start, end)
    revocation(h, a, body)
    return a


def authentication_cases(h, a):
    """Cookie/Origin/TLS/version/unknownfields/contenttype не обходят отдельную сервисную границу."""
    a.call('/groups/query', expected=403, token=False)
    a.call('/groups/query', expected=403, headers={'Authorization': 'Bearer wrong'})
    a.call('/groups/query', expected=403, headers={'Cookie': 'pokemon_session=synthetic'})
    a.call('/groups/query', expected=403, headers={'Origin': 'http://127.0.0.1'})
    a.call('/groups/query', expected=405, method='GET')
    a.call('/groups/query', {'schemaVersion': 2}, expected=422)
    a.call('/groups/query', {'instructorName': None}, expected=422)
    a.call('/groups/query', {'instructorName': ''}, expected=422)
    a.call('/groups/query', {'instructorName': 'x' * 121}, expected=422)
    a.call('/groups/query', {'instructorExternalId': '00000000-0000-0000-0000-000000000000'}, expected=422)
    a.call('/groups/query', {'principal': {'id': TEACHER_A}}, expected=422)
    a.call('/groups/query', {'limit': 101}, expected=422)
    a.call('/groups/query', {'offset': -1}, expected=422)
    a.call('/groups/query', {'limit': None}, expected=422)
    a.call('/groups/query', expected=400, raw=b'[]')
    a.call('/groups/query', expected=415, headers={'Content-Type': 'text/plain'})
    a.call('/groups/query', expected=413, raw=b'{' + b'a' * 1048576)
    a.call('/unknown', expected=404)


def source_and_pagination(h, a, b, body):
    """Источник и реальный локальный author ограничивают список даже при известном ID и роли admin."""
    own, _ = a.call('/requests/query', {'limit': 1, 'offset': 0})
    h.check(own['pagination']['total'] == 1 and len(own['requests']) == 1, 'Own requests are paginated and scoped by teacher')
    h.check(own['totals'] == {'total': 1, 'active': 1, 'cancelled': 0, 'completed': 0}, 'Own dashboard aggregates the whole source/principal scope')
    none, _ = a.call('/requests/query', {'offset': 1})
    h.check(none['requests'] == [], 'Offset does not reset to first page')
    h.check(none['totals'] == own['totals'], 'Dashboard totals do not depend on current page')
    h.config['integrations']['onec']['source'] = 'other-source'
    h.save()
    a.call('/requests/detail', {'externalId': body['externalId']}, expected=404)
    list_a, _ = a.call('/requests/query')
    h.check(list_a['requests'] == [], 'Other source requests remain hidden even for same local author')
    h.config['integrations']['onec']['source'] = 'teacher-test-source'
    h.save()
    h.db("UPDATE requests SET author_id='teacher-b' WHERE id=(SELECT request_id FROM integration_requests WHERE external_id=?)", [body['externalId']])
    a.call('/requests/detail', {'externalId': body['externalId']}, expected=404)
    h.db("UPDATE requests SET author_id='teacher' WHERE id=(SELECT request_id FROM integration_requests WHERE external_id=?)", [body['externalId']])


def summary_and_commands(h, a, b, body, request):
    """Reserve/declines/pending и групповые решения отражаются точными счётчиками без имён."""
    request_id = request['requestId']
    h.db("UPDATE invitations SET response=CASE user_id WHEN 'student' THEN 'accepted' WHEN 'student2' THEN 'reserved' WHEN 'outsider' THEN 'declined' ELSE 'pending' END WHERE request_id=?", [request_id])
    h.db("UPDATE invitations SET reserved_at=UTC_TIMESTAMP() WHERE request_id=? AND user_id='student2'", [request_id])
    detail, _ = a.call('/requests/detail', {'externalId': body['externalId']})
    h.check(detail['summary']['students'] == {'total': 4, 'pending': 1, 'accepted': 1, 'reserved': 1, 'declined': 1}, 'Own summary counts pending/reserve separately from accepted/declined')
    h.check(detail['summary']['groups'] == {'total': 1} and detail['summary']['capacity']['full'], 'Direct summary never labels dispatch as approved')
    h.check(detail['groups'][0]['counts'] == detail['summary']['students'], 'Per-group detailed dispatch statistics match student summary')
    privacy(h, detail)
    students, _ = a.call('/requests/responses/query', {'externalId': body['externalId'], 'limit': 2})
    h.check(students['pagination']['total'] == 4 and len(students['students']) == 2, 'Personal detailed rows are bounded and available only to their author')
    tail, _ = a.call('/requests/responses/query', {'externalId': body['externalId'], 'offset': 2})
    h.check(len(tail['students']) == 2 and tail['students'][0]['status'] == 'reserved' and tail['students'][0]['reservePosition'] == 1 and tail['students'][1]['status'] == 'pending', 'Reserve position, pending status and next page are stable')
    privacy(h, students)
    update = {'externalId': body['externalId'], 'request': {'location': 'Changed synthetic room'}}
    b.call('/requests/update', update, expected=404, key='teacher-update-other-0001')
    a.call('/requests/update', update, key='teacher-update-own-0001')
    count = h.count('notifications')
    a.call('/requests/update', update, key='teacher-update-own-0001')
    h.check(h.count('notifications') == count, 'Update replay does not repeat notifications')
    update['request']['location'] = 'Conflict using same key'
    a.call('/requests/update', update, expected=409, key='teacher-update-own-0001')
    a.call('/requests/update', {'externalId': body['externalId'], 'request': {'startsAt': '2026-12-31T00:00:00Z'}}, expected=422, key='teacher-update-time-0001')
    a.call('/requests/update', {'externalId': body['externalId'], 'request': {'limit': 0}}, expected=422, key='teacher-update-limit-0001')
    lifecycle = {'externalId': body['externalId'], 'action': 'cancel'}
    b.call('/requests/lifecycle', lifecycle, expected=404, key='teacher-cancel-other-0001')
    a.call('/requests/lifecycle', lifecycle, key='teacher-cancel-own-0001')
    count = h.count('notifications')
    a.call('/requests/lifecycle', lifecycle, key='teacher-cancel-own-0001')
    h.check(h.count('notifications') == count, 'Lifecycle replay does not repeat cancellation notifications')
    a.call('/requests/update', {'externalId': body['externalId'], 'request': {'title': 'Closed edit'}}, expected=409, key='teacher-update-closed-0001')


def scheduling(h, a, interval, start, end):
    """Использует только нашу уже реализованную схему расписания, не догадки о внешней университетской БД."""
    payload = {'validFrom': (start.date()).isoformat(), 'validTo': (end.date()).isoformat(), 'day': start.date().isoformat()}
    h.php('tests/onec-teacher/fixture.php', input=json.dumps({**payload, 'mode': 'free'}))
    free, _ = a.call('/availability/query', interval)
    target = next(g for g in free['groups'] if g['externalId'] == 'group-one')
    h.check(free['hasKnownSchedule'] and target['availability'] == 'free' and target['selectable'], 'Published known free timetable is eligible')
    audience_edges(h, a, start, end)
    h.php('tests/onec-teacher/fixture.php', input=json.dumps({**payload, 'mode': 'busy'}))
    busy, _ = a.call('/availability/query', interval)
    target = next(g for g in busy['groups'] if g['externalId'] == 'group-one')
    h.check(target['availability'] == 'busy' and target['selectable'], 'Busy timetable is informative and does not block manual group selection')
    bad = dict(interval, endsAt='not-a-date')
    a.call('/availability/query', bad, expected=422)


def audience_edges(h, a, start, end):
    """All/free вычисляются только из mapped-каталога и не приглашают неизвестные этому источнику группы."""
    h.db("INSERT INTO study_groups(id,name,faculty,leader_id,status) VALUES('unmapped-active','Synthetic active without mapping','','student2','active')")
    h.db("UPDATE group_memberships SET group_id='unmapped-active' WHERE user_id='outsider'")
    h.db("INSERT INTO group_schedules(group_id,revision,status,valid_from,valid_to,document_json,updated_by) SELECT 'unmapped-active',revision,status,valid_from,valid_to,document_json,updated_by FROM group_schedules WHERE group_id='g1'")
    groups, _ = a.call('/groups/query')
    disabled = next(g for g in groups['groups'] if g['name'] == 'Synthetic active without mapping')
    h.check(not disabled['selectable'] and disabled['externalId'] is None, 'Active group without external mapping is disabled in DTO')
    before = h.count('requests')
    for audience in ['all', 'free']:
        body = create_body(start, end, 'teacher-edge-' + audience)
        body['request'].update(audience=audience, groupExternalIds=[])
        result, _ = a.call('/requests', body, expected=201, key='teacher-edge-key-' + audience)
        h.check(h.db("SELECT COUNT(*) AS n FROM invitations WHERE request_id=? AND group_id='unmapped-active'", [result['requestId']])[0]['n'] == 0, 'Automatic audience never dispatches to unmapped disabled group')
    h.check(h.count('requests') == before + 2, 'Automatic requests use only safe source catalogue')
    h.db("DELETE FROM group_schedules WHERE group_id='unmapped-active'")
    h.db("UPDATE group_memberships SET group_id='g1' WHERE user_id='outsider'")
    h.db("DELETE FROM study_groups WHERE id='unmapped-active'")
    a.call('/requests/lifecycle', {'externalId': 'teacher-edge-all', 'action': 'complete'}, key='teacher-complete-own-0001')
    filtered, _ = a.call('/requests/query', {'lifecycle': 'completed', 'limit': 1})
    h.check(filtered['pagination']['total'] == 1 and filtered['totals'] == {'total': 3, 'active': 1, 'cancelled': 1, 'completed': 1}, 'Full personal lifecycle dashboard ignores current filter/page')


def revocation(h, a, body):
    """Свежая проверка directory_enabled/teacher блокирует и чтение, и повтор кэшированной команды."""
    h.db("UPDATE users SET directory_enabled=0 WHERE id='teacher'")
    a.call('/requests/query', expected=422)
    a.call('/requests/lifecycle', {'externalId': body['externalId'], 'action': 'cancel'}, expected=422, key='teacher-cancel-own-0001')
    h.db("UPDATE users SET directory_enabled=1 WHERE id='teacher'")
    h.db("DELETE FROM user_roles WHERE user_id='teacher' AND role='teacher'")
    a.call('/requests/query')
    h.config['integrations']['onec']['provisionPolicy'] = 'explicit-bindings'
    h.save()
    a.call('/requests/query', expected=403)
    a.call('/requests/lifecycle', {'externalId': body['externalId'], 'action': 'cancel'}, expected=403, key='teacher-cancel-own-0001')
    h.config['integrations']['onec']['provisionPolicy'] = 'admitted-platform-users'
    h.save()
    h.db("INSERT INTO user_roles(user_id,role) VALUES('teacher','teacher')")
    h.check(h.db("SELECT active FROM users WHERE id='teacher'")[0]['active'] == 0, 'Service does not activate external-only local password/login')


def provisioning(h):
    """Any admitted platform user becomes an external-only author; names never match/reassign existing people."""
    first = ServiceClient(h, 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa')
    second = ServiceClient(h, 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb')
    before = h.count('users')
    first.call('/groups/query', {'instructorName': 'Same synthetic full name'})
    second.call('/groups/query', {'instructorName': 'Same synthetic full name'})
    h.check(h.count('users') == before + 2, 'Equal names and distinct platform UUIDs create distinct authors without email matching')
    rows = h.db("SELECT u.id,u.name,u.email,u.active,m.origin_owned FROM onec_teacher_identities m JOIN users u ON u.id=m.user_id WHERE m.source_id='teacher-test-source' AND m.platform_user_id IN (?,?)", [first.teacher, second.teacher])
    h.check(len(rows) == 2 and all(r['email'] is None and r['active'] == 0 and r['origin_owned'] == 1 for r in rows), 'Auto authors use NULL email, no active local login, own-source flag')
    first_id = h.db("SELECT user_id FROM onec_teacher_identities WHERE source_id='teacher-test-source' AND platform_user_id=?", [first.teacher])[0]['user_id']
    h.check(h.db('SELECT role FROM user_roles WHERE user_id=?', [first_id]) == [{'role': 'teacher'}], 'Auto provisioning assigns teacher only, never admin')
    first.call('/groups/query', {'instructorName': 'Changed full name'})
    h.check(h.db('SELECT name FROM users WHERE id=?', [first_id])[0]['name'] == 'Changed full name', 'Only source-owned display name updates for same platform UUID')
    h.db("INSERT INTO directory_users(provider_id,external_id,user_id,login_id,source_hash) VALUES('teacher-test-directory','person-linked',?,'person-linked',?)", [first_id, '0' * 64])
    first.call('/groups/query', {'instructorName': 'Do not overwrite catalog person'})
    h.check(h.db('SELECT name FROM users WHERE id=?', [first_id])[0]['name'] == 'Changed full name', 'Catalog-bound auto profile is retained instead of renamed by source')
    h.db("INSERT INTO user_roles(user_id,role) VALUES(?,'admin')", [first_id])
    first.call('/groups/query', {'instructorName': 'Do not overwrite admin'})
    h.check(h.db('SELECT name FROM users WHERE id=?', [first_id])[0]['name'] == 'Changed full name', 'Local admin profile is retained and API gains no admin DTO')
    h.db('UPDATE users SET directory_enabled=0 WHERE id=?', [first_id])
    first.call('/groups/query', {'instructorName': 'Do not revive'}, expected=422)
    h.check(h.db('SELECT directory_enabled FROM users WHERE id=?', [first_id])[0]['directory_enabled'] == 0, 'Platform admission cannot revive revoked local/directory access')
    ServiceClient(h).call('/groups/query', {'instructorName': 'Do not overwrite manual binding'})
    h.check(h.db("SELECT name FROM users WHERE id='teacher'")[0]['name'] == 'teacher', 'Explicit CLI-bound local profile is not renamed')
