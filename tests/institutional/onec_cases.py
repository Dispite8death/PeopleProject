"""Проверки входа 1С: сервисный секрет, внешние ID, атомарность и идемпотентность."""
import copy
from datetime import datetime, timedelta, timezone
from .harness import Client
from .directory_cases import preview, apply


def request_document():
    """Создаёт синтетическую будущую заявку от преподавателя без локального пароля."""
    start = datetime.now(timezone.utc).replace(microsecond=0) + timedelta(days=7)
    return {'schemaVersion': 1, 'externalId': 'sdo-event-001', 'instructorExternalId': 't-new',
        'request': {'title': 'SDO loopback event', 'description': 'Synthetic test only', 'type': 'event',
            'location': 'Test room', 'startsAt': start.isoformat(), 'endsAt': (start + timedelta(hours=2)).isoformat(),
            'audience': 'selected', 'limit': 4, 'groupExternalIds': ['g-one']}}


def post(client, body, key='sdo-create-event-0001', expected=201, authenticated=True):
    """Передаёт Bearer исключительно из тестового конфига, не печатает его."""
    headers = {'Authorization': 'Bearer ' + client.h.config['integrations']['onec']['token']} if authenticated else {}
    return client.data('/integrations/onec/requests', 'POST', body, headers=headers, csrf=False, key=key, expected=expected)


def onec_cases(h, admin, student, doc):
    """Проверяет создание от 1С и неизменность данных при повторениях/подменах."""
    service = Client(h)
    body = request_document()
    post(service, body, expected=403, authenticated=False)
    h.check(h.count('requests') == 0, 'Browser cookie alone cannot create integration request')
    result = post(service, body)
    h.check(h.count('requests') == 1 and result['externalId'] == body['externalId'], '1C creates exactly one request')
    teacher = h.db("SELECT u.* FROM users u JOIN directory_users d ON d.user_id=u.id WHERE d.external_id='t-new'")[0]
    h.check(int(teacher['active']) == 0 and int(teacher['directory_enabled']) == 1, 'External-only teacher does not need website password')
    notifications = h.count('notifications')
    post(service, body, expected=200)
    post(service, body, key='sdo-second-key-0002', expected=200)
    h.check(h.count('requests') == 1 and h.count('notifications') == notifications and h.count('integration_receipts') == 2, 'Both stable business ID and request keys deduplicate without notifications')
    bad = copy.deepcopy(body); bad['externalId'] = 'different-id'
    post(service, bad, key='sdo-second-key-0002', expected=409)
    bad = copy.deepcopy(body); bad['request']['title'] = 'Changed under same ID'
    post(service, bad, key='sdo-third-key-0003', expected=409)
    bad = copy.deepcopy(body); bad['externalId'] = 'draft-group'; bad['request']['groupExternalIds'] = ['g-new']
    post(service, bad, key='sdo-draft-group-0004', expected=422)
    bad = copy.deepcopy(body); bad['externalId'] = 'missing-person'; bad['instructorExternalId'] = 'not-mapped'
    post(service, bad, key='sdo-person-0005', expected=422)
    bad = copy.deepcopy(body); bad['externalId'] = 'student-spoof'; bad['instructorExternalId'] = 's-one'
    post(service, bad, key='sdo-student-0006', expected=403)
    bad = copy.deepcopy(body); bad['authorId'] = 'admin'
    post(service, bad, key='sdo-author-spoof-0007', expected=422)
    h.check(h.count('requests') == 1 and h.count('integration_requests') == 1, 'Invalid commands leave no partial origin or request')
    participation_and_disabling(h, admin, student, doc, result['requestId'])
    return teacher


def participation_and_disabling(h, admin, student, doc, request_id):
    """Прогоняет прежнее согласование и проверяет управляемое отключение источником."""
    teacher = Client(h, 'teacher@example.test')
    teacher.data('/requests', 'POST', request_document()['request'], expected=403)
    pending = teacher.data('/workspace')['approvals']
    approval = next(item['id'] for item in pending if item['requestId'] == request_id)
    teacher.data('/group-approvals/' + approval + '/decision', 'POST', {'decision': 'approved'})
    invitation = next(i for i in student.data('/workspace')['invitations'] if i['requestId'] == request_id)
    student.data('/invitations/' + invitation['id'] + '/response', 'POST', {'action': 'accept'})
    change = copy.deepcopy(doc)
    change.update(snapshotId='role-conflict-v3', complete=False, groups=[], users=[copy.deepcopy(doc['users'][1])])
    change['users'][0].update(roles=['teacher'], groupExternalId=None)
    plan = preview(admin, change)
    h.check(bool(plan['conflicts']), 'Removing student role with active participation is blocked in preview')
    apply(admin, change, plan, expected=422)
    disable = copy.deepcopy(doc)
    disable.update(snapshotId='disable-student-v3', complete=False, groups=[], users=[copy.deepcopy(doc['users'][1])])
    disable['users'][0]['enabled'] = False
    apply(admin, disable, preview(admin, disable))
    student.data('/workspace', expected=401)
    state = h.db("SELECT u.active,u.directory_enabled FROM users u WHERE u.id='student'")[0]
    h.check(int(state['active']) == 1 and int(state['directory_enabled']) == 0, 'Directory revocation is separate from password activation')
    h.check(h.db("SELECT response FROM invitations WHERE id=?", [invitation['id']])[0]['response'] == 'accepted', 'Directory revocation preserves accepted participation history')
    protect_local_admin(h, admin)


def protect_local_admin(h, admin):
    """Источник не может отключить или изменить уже привязанного локального администратора."""
    admin.data('/admin/integrations/directory/bind', 'POST', {'provider': 'svgu-directory', 'kind': 'user', 'externalId': 'admin-one', 'localId': 'admin', 'login': 'admin-principal', 'confirm': True})
    document = {'schemaVersion': 1, 'provider': 'svgu-directory', 'snapshotId': 'admin-protected', 'generatedAt': '2026-12-06T12:00:00+11:00', 'complete': False, 'groups': [],
        'users': [{'externalId': 'admin-one', 'login': 'admin-principal', 'name': 'Do not overwrite', 'email': 'admin@example.test', 'roles': ['teacher'], 'groupExternalId': None, 'enabled': False}]}
    plan = preview(admin, document)
    h.check(plan['users'][0]['action'] == 'retain-local-admin', 'Preview identifies protected local administrator')
    result = apply(admin, document, plan)
    h.check(result['localAdminsRetained'] == 1, 'Protected admin appears in summary')
    admin.data('/workspace')
    h.check(h.db("SELECT name,directory_enabled FROM users WHERE id='admin'")[0] == {'name': 'admin', 'directory_enabled': 1}, 'Local admin credentials and availability remain intact')
