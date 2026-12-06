"""Сценарии справочника: preview, ручные привязки, атомарность и сохранение истории."""
from .harness import Client


def source_document():
    """Возвращает синтетическую выгрузку с существующими и новыми людьми/группой."""
    return {'schemaVersion': 1, 'provider': 'svgu-directory', 'snapshotId': 'sdo-roster-v1',
        'generatedAt': '2026-12-06T12:00:00+11:00', 'complete': True,
        'groups': [{'externalId': 'g-one', 'name': 'ИВТ', 'faculty': ''}, {'externalId': 'g-new', 'name': 'НОВАЯ-SDO', 'faculty': 'Тест'}],
        'users': [
            {'externalId': 't-one', 'login': 'teacher-principal', 'name': 'teacher', 'email': 'teacher@example.test', 'roles': ['teacher', 'curator'], 'groupExternalId': None, 'enabled': True},
            {'externalId': 's-one', 'login': 'student-principal', 'name': 'student', 'email': 'student@example.test', 'roles': ['student'], 'groupExternalId': 'g-one', 'enabled': True},
            {'externalId': 't-new', 'login': 'teacher-new-principal', 'name': 'External teacher', 'email': 'external.teacher@example.test', 'roles': ['teacher'], 'groupExternalId': None, 'enabled': True},
            {'externalId': 's-new', 'login': 'student-new-principal', 'name': 'External student', 'email': 'external.student@example.test', 'roles': ['student'], 'groupExternalId': 'g-one', 'enabled': True},
        ]}


def preview(admin, document):
    """Планирует документ через настоящий административный HTTP endpoint."""
    return admin.data('/admin/integrations/directory/preview', 'POST', {'document': document})


def apply(admin, document, plan, expected=200):
    """Подтверждает ровно документ из preview и возвращает сводку без паролей."""
    return admin.data('/admin/integrations/directory/apply', 'POST', {'document': document, 'expectedHash': plan['hash']}, expected=expected)


def directory_cases(h):
    """Проверяет ограничения доступа, конфликт совпавшего имени/email и явную привязку."""
    admin = Client(h, 'admin@example.test')
    student = Client(h, 'student@example.test')
    Client(h).data('/admin/integrations/directory', expected=401)
    student.data('/admin/integrations/directory', expected=403)
    admin.data('/admin/integrations/directory/preview', 'POST', {'document': source_document()}, expected=403, csrf=False)
    initial = h.count('users')
    doc = source_document()
    plan = preview(admin, doc)
    h.check(plan['counts']['conflicts'] == 3, 'Matching local group/email requires three explicit mappings')
    h.check(h.count('users') == initial and h.count('directory_sync_runs') == 0, 'Preview has no side effects')
    for kind, external, local, login in [('group', 'g-one', 'g1', None), ('user', 't-one', 'teacher', 'teacher-principal'), ('user', 's-one', 'student', 'student-principal')]:
        body = {'provider': 'svgu-directory', 'kind': kind, 'externalId': external, 'localId': local, 'confirm': True}
        if login:
            body['login'] = login
        admin.data('/admin/integrations/directory/bind', 'POST', body)
    plan = preview(admin, doc)
    h.check(not plan['conflicts'], 'Explicit mappings resolve conflicts')
    summary = apply(admin, doc, plan)
    h.check(summary['usersProcessed'] == 4 and summary['groupsProcessed'] == 2, 'All canonical entities are processed')
    h.check(h.count('users') == initial + 2, 'Only two new profiles created')
    h.check(h.count('notifications') == 0 and h.count('email_outbox') == 0 and h.count('max_outbox') == 0, 'Sync creates no notifications')
    apply(admin, doc, plan)
    h.check(h.count('directory_sync_runs') == 1 and h.count('users') == initial + 2, 'Same snapshot is idempotent')
    repeat_after_local_edit(h, admin, doc, plan, summary)
    directory_edge_cases(h, admin, doc)
    return admin, student, doc


def repeat_after_local_edit(h, admin, doc, plan, summary):
    """Повтор snapshot с новым HTTP-ключом возвращает сводку, не перетирая поздние локальные изменения."""
    h.db('UPDATE study_groups SET name=? WHERE id=?', ['ИВТ-local-edit', 'g1'])
    h.db("INSERT INTO study_groups(id,name,faculty,status) VALUES(?,?,?,'draft')", ['repeat-collision', 'ИВТ', 'Тест'])
    h.check(bool(preview(admin, doc)['conflicts']), 'Later local changes may conflict with a new synchronization')
    repeated = apply(admin, doc, plan)
    h.check(repeated == summary and h.count('directory_sync_runs') == 1, 'Applied snapshot returns its saved summary despite later conflicts')
    h.check(h.db('SELECT name FROM study_groups WHERE id=?', ['g1'])[0]['name'] == 'ИВТ-local-edit', 'Repeated snapshot preserves later local changes')
    h.db('DELETE FROM study_groups WHERE id=?', ['repeat-collision'])
    h.db('UPDATE study_groups SET name=? WHERE id=?', ['ИВТ', 'g1'])


def directory_edge_cases(h, admin, doc):
    """Проверяет неизвестные поля, атомарный отказ и политику отсутствующих людей."""
    import copy
    bad = copy.deepcopy(doc)
    bad['users'][0]['roles'] = ['admin']
    admin.data('/admin/integrations/directory/preview', 'POST', {'document': bad}, expected=422)
    bad = copy.deepcopy(doc)
    bad['users'][0]['password'] = 'test-only-forbidden-field'
    admin.data('/admin/integrations/directory/preview', 'POST', {'document': bad}, expected=422)
    changed = copy.deepcopy(doc)
    changed['snapshotId'] = 'changed-v2'
    apply(admin, changed, preview(admin, doc), expected=409)
    before = h.count('users')
    bad = copy.deepcopy(doc)
    bad['snapshotId'] = 'bad-v2'
    bad['users'][0]['email'] = 'student2@example.test'
    blocked = preview(admin, bad)
    h.check(bool(blocked['conflicts']), 'Conflicting email is visible before writes')
    apply(admin, bad, blocked, expected=422)
    h.check(h.count('users') == before, 'Rejected document leaves users untouched')
    stale = copy.deepcopy(doc)
    stale.update(snapshotId='stale-document', generatedAt='2020-01-01T00:00:00Z')
    apply(admin, stale, preview(admin, stale), expected=409)
    missing = copy.deepcopy(doc)
    missing.update(snapshotId='missing-v2', groups=[], users=[])
    result = apply(admin, missing, preview(admin, missing))
    h.check(result['missingUsersRetained'] == 4 and h.count('users') == before, 'Missing people retained even in complete snapshot')
