"""Точный фильтр доступности нового teacher API: только синтетические группы собственной *_test БД."""
import json


GROUPS = ['only-free-busy', 'only-free-unknown', 'only-free-tail']


def prepare(h):
    """Добавляет три source-mapped группы с активным составом; busy/unknown/free берутся из нашего расписания."""
    original = h.db("SELECT * FROM group_schedules WHERE group_id='g1'")[0]
    for group in GROUPS:
        h.db("INSERT INTO study_groups(id,name,faculty,status) VALUES(?,?,?,'draft')", [group, group, 'Synthetic only'])
        h.db("INSERT INTO directory_groups(provider_id,external_id,group_id,source_hash) VALUES('teacher-test-directory',?,?,?)", [group, group, '0' * 64])
        h.db("INSERT INTO users(id,name,email,password_hash,active) SELECT ?,?,NULL,password_hash,1 FROM users WHERE id='student'", [group, group])
        h.db("INSERT INTO user_roles(user_id,role) VALUES(?,'student')", [group])
        h.db('INSERT INTO group_memberships(user_id,group_id) VALUES(?,?)', [group, group])
        if group == 'only-free-unknown':
            continue
        document = json.loads(original['document_json'])
        if group == 'only-free-tail':
            document['datedLessons'] = []
        h.db("INSERT INTO group_schedules(group_id,revision,status,valid_from,valid_to,document_json,updated_by) VALUES(?,1,'published',?,?,?,'admin')",
            [group, original['valid_from'], original['valid_to'], json.dumps(document)])
    document = json.loads(original['document_json'])
    document['datedLessons'] = []
    h.db("UPDATE group_schedules SET document_json=? WHERE group_id='g1'", [json.dumps(document)])
    return original['document_json']


def cleanup(h, original):
    """Удаляет только созданные fixture-строки и возвращает прежний документ g1; другие данные не меняет."""
    for group in GROUPS:
        h.db('DELETE FROM group_schedules WHERE group_id=?', [group])
        h.db('DELETE FROM group_memberships WHERE user_id=?', [group])
        h.db('DELETE FROM user_roles WHERE user_id=?', [group])
        h.db('DELETE FROM users WHERE id=?', [group])
        h.db('DELETE FROM directory_groups WHERE group_id=?', [group])
        h.db('DELETE FROM study_groups WHERE id=?', [group])
    h.db("UPDATE group_schedules SET document_json=? WHERE group_id='g1'", [original])


def cases(h, client, start, end):
    """Проверяет PHP/PDO: default/all, строгий bool, busy/unknown, search и offset применённые после onlyFree."""
    interval = {'startsAt': start.isoformat(), 'endsAt': end.isoformat()}
    unknown, _ = client.call('/availability/query', dict(interval, onlyFree=True))
    h.check(unknown['groups'] == [] and unknown['pagination']['total'] == 0,
        'onlyFree excludes all groups while the current timetable is busy')
    original = prepare(h)
    try:
        all_groups, _ = client.call('/availability/query', interval)
        catalogue, _ = client.call('/groups/query')
        h.check(all_groups['pagination']['total'] == catalogue['pagination']['total']
            and {(g['externalId'], g['name']) for g in all_groups['groups']} == {(g['externalId'], g['name']) for g in catalogue['groups']}
            and {g['availability'] for g in all_groups['groups']} == {'free', 'busy', 'unknown'},
            'Missing onlyFree preserves free, busy and unknown annotations')
        by_id = {g['externalId']: g for g in all_groups['groups']}
        h.check(not by_id['group-draft']['selectable'] and bool(by_id['group-draft']['reason'])
            and not by_id[None]['selectable'] and bool(by_id[None]['reason']), 'Empty and unmapped groups remain visible with unavailable reasons')
        h.check(by_id['only-free-busy']['selectable'] and by_id['only-free-unknown']['selectable'],
            'Ready busy and unknown groups remain selectable in manual audience mode')
        explicit, _ = client.call('/availability/query', dict(interval, onlyFree=False))
        h.check(explicit['groups'] == all_groups['groups'], 'Explicit false matches missing filter flag')
        page, _ = client.call('/availability/query', dict(interval, onlyFree=True, offset=1, limit=1))
        expected = [g['externalId'] for g in all_groups['groups'] if g['availability'] == 'free' and g['selectable'] and g['availableStudents'] > 0]
        h.check(set(expected) == {'group-one', 'only-free-tail'} and page['pagination'] == {'offset': 1, 'limit': 1, 'total': 2}
            and [g['externalId'] for g in page['groups']] == expected[1:2],
            'onlyFree excludes busy and unknown before counting and paginating')
        h.check(page['groups'][0]['selectable'] and page['groups'][0]['availableStudents'] > 0,
            'Filtered group has positive eligible student composition')
        searched, _ = client.call('/availability/query', dict(interval, onlyFree=True, search='tail'))
        h.check(searched['pagination']['total'] == 1 and len(searched['groups']) == 1,
            'Search intersects onlyFree before pagination')
        for invalid in [None, 1, 'true']:
            client.call('/availability/query', dict(interval, onlyFree=invalid), expected=422)
    finally:
        cleanup(h, original)
