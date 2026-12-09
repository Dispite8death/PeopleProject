"""Серверная матрица закрытых заявок: собственная *_test БД, новые ключи и отдельная проверка replay."""


def snapshot(h, external_id):
    """Читает точное тело/состояние своей synthetic заявки и счётчики побочных эффектов, без внешней сети."""
    request = h.db("SELECT r.* FROM integration_requests x JOIN requests r ON r.id=x.request_id WHERE x.provider_id='teacher-test-source' AND x.external_id=?", [external_id])[0]
    invitations = h.db('SELECT * FROM invitations WHERE request_id=? ORDER BY id', [request['id']])
    return {'request': request, 'invitations': invitations, 'notifications': h.count('notifications'),
        'email': h.count('email_outbox'), 'max': h.count('max_outbox'),
        'idempotency': h.db('SELECT COUNT(*) AS n FROM idempotency_results')[0]['n']}


def cases(h, client):
    """cancelled/completed × update/cancel/complete с новыми ключами →409; прежний успешный ключ допустимо replay=200."""
    rows = [('teacher-event-a', 'cancelled', 'cancel', 'teacher-cancel-own-0001'),
        ('teacher-edge-all', 'completed', 'complete', 'teacher-complete-own-0001')]
    for external, state, previous_action, previous_key in rows:
        before = snapshot(h, external)
        h.check(before['request']['lifecycle'] == state, 'Closed-state fixture has expected existing lifecycle')
        commands = [('update', {'request': {'title': 'MUST NOT SAVE CLOSED REQUEST'}}),
            ('cancel', {'action': 'cancel'}), ('complete', {'action': 'complete'})]
        for command, fields in commands:
            path = '/requests/update' if command == 'update' else '/requests/lifecycle'
            client.call(path, {'externalId': external, **fields}, expected=409,
                key='teacher-closed-' + state + '-' + command + '-0001')
            h.check(snapshot(h, external) == before,
                'Fresh command on ' + state + ' cannot change body, lifecycle, invitations, jobs or idempotency ledger')
        replay, _ = client.call('/requests/lifecycle', {'externalId': external, 'action': previous_action}, key=previous_key)
        h.check(replay['lifecycle'] == state, 'Same successful lifecycle key returns its previous result')
        h.check(snapshot(h, external) == before, 'Successful replay leaves all closed-request state and queues unchanged')
