#!/usr/bin/env python3
"""Реальные HTTP + MariaDB проверки. Только отдельная БД с суффиксом _test.
POKEMON_CONFIG=/absolute/test-config.json python3 tests/backend-http.py
Использует системный php или scripts/php.sh; очищает ТОЛЬКО тестовую БД.
"""
import concurrent.futures
from datetime import datetime, timedelta, timezone
import hashlib
import http.client
import http.cookiejar
import json
import os
from pathlib import Path
import socket
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request
import uuid
from urllib.parse import urlencode

ROOT = Path(__file__).resolve().parent.parent
os.chdir(ROOT)
config_path = os.environ.get('POKEMON_CONFIG')
if not config_path or not json.loads(Path(config_path).read_text())['database']['name'].endswith('_test'):
    raise SystemExit('Укажите POKEMON_CONFIG на отдельную БД с суффиксом _test.')
PHP = ['bash', str(ROOT / 'scripts/php.sh')] if os.name != 'nt' else ['php']

def php(*args):
    return subprocess.run(PHP + list(args), check=True, capture_output=True, text=True).stdout

def fixture(*args):
    return php('tests/backend-fixture.php', *args)

php('scripts/migrate.php')
fixture('prepare')
with socket.socket() as sock:
    sock.bind(('127.0.0.1', 0))
    port = sock.getsockname()[1]
BASE = f'http://127.0.0.1:{port}'
checks = 0
future_day = (datetime.now(timezone.utc) + timedelta(days=7)).date()
def future_time(day, hour):
    return f'{future_day + timedelta(days=day)}T{hour}:00:00+11:00'

def check(condition, message):
    global checks
    if not condition:
        raise AssertionError(message)
    checks += 1

def login_limits(reset=False):
    # Тестовая инспекция счётчиков без паролей, разрешена только для *_test.
    code = '''require 'app/database.php';
if (!str_ends_with(app_config()['database']['name'], '_test')) exit(1);
$db = database();
if ($argv[1] === 'reset') $db->exec('DELETE FROM login_attempts');
echo json_encode($db->query('SELECT bucket, attempts, window_started FROM login_attempts')->fetchAll(), JSON_THROW_ON_ERROR);
'''
    return {item['bucket']: int(item['attempts']) for item in json.loads(php('-r', code, 'reset' if reset else 'read'))}

def login_bucket(kind, value):
    return hashlib.sha256(f'{kind}:{value}'.encode()).hexdigest()

def test_db(sql, params=()):
    """Only the isolated *_test database; parameters go over stdin, never argv/logs."""
    code = '''require 'app/database.php';
if (!str_ends_with(app_config()['database']['name'], '_test')) exit(1);
$input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$query = database()->prepare($input['sql']);
$query->execute($input['params']);
echo json_encode($query->columnCount() ? $query->fetchAll(PDO::FETCH_ASSOC) : [], JSON_THROW_ON_ERROR);
'''
    result = subprocess.run(PHP + ['-r', code], input=json.dumps({'sql': sql, 'params': list(params)}), check=True, capture_output=True, text=True)
    return json.loads(result.stdout)

def safe_payload(payload):
    """Failed assertions must not print issued access tokens or session secrets."""
    if isinstance(payload, dict):
        return {key: '[redacted]' if key in {'token', 'password', 'csrfToken'} else safe_payload(value) for key, value in payload.items()}
    if isinstance(payload, list):
        return [safe_payload(value) for value in payload]
    return payload

class SourceHTTPHandler(urllib.request.HTTPHandler):
    def __init__(self, source_ip):
        super().__init__()
        self.source_ip = source_ip

    def http_open(self, request):
        return self.do_open(lambda host, **kwargs: http.client.HTTPConnection(host, source_address=(self.source_ip, 0), **kwargs), request)

class Client:
    def __init__(self, user=None, email=None, source_ip=None, password='test-only-password'):
        self.jar = http.cookiejar.CookieJar()
        handlers = [urllib.request.HTTPCookieProcessor(self.jar)]
        if source_ip:
            handlers.append(SourceHTTPHandler(source_ip))
        self.opener = urllib.request.build_opener(*handlers)
        status, data = self.call('/auth/session')
        self.csrf = data['data']['csrfToken']
        if user or email:
            status, data = self.call('/auth/login', 'POST', {'email': email or f'{user}@example.test', 'password': password})
            check(status == 200, f'login {user}: {safe_payload(data)}')
            self.csrf = data['data']['csrfToken']

    def call(self, path, method='GET', body=None, key=None, csrf=True):
        headers = {'Accept': 'application/json'}
        if body is not None:
            headers.update({'Content-Type': 'application/json', 'Idempotency-Key': key or str(uuid.uuid4())})
            if csrf:
                headers['X-CSRF-Token'] = self.csrf
        request = urllib.request.Request(BASE + '/api/v1' + path, json.dumps(body).encode() if body is not None else None, headers, method=method)
        try:
            response = self.opener.open(request, timeout=15)
        except urllib.error.HTTPError as error:
            response = error
        return response.status, json.load(response)

    def data(self, path, method='GET', body=None, key=None, expected=200):
        status, payload = self.call(path, method, body, key)
        check(status == expected, f'{method} {path}: {status} {safe_payload(payload)}')
        return payload['data']

    def error(self, path, method, body, status, code, **kwargs):
        actual, payload = self.call(path, method, body, **kwargs)
        check(actual == status and payload['error']['code'] == code, f'expected {status}/{code}, got {actual} {safe_payload(payload)}')

def notification_preference_tests(admin, student):
    """New profile endpoint preserves authenticated ownership and the chosen channel."""
    path = '/profile/notifications'
    anonymous = Client()
    anonymous.error(path, 'GET', None, 401, 'UNAUTHORIZED')
    anonymous.error(path, 'POST', {'channel': 'none'}, 401, 'UNAUTHORIZED')
    initial = student.data(path)
    check(set(initial) == {'channel', 'email', 'emailAvailable', 'maxLinked', 'maxAvailable'}, 'notification status exposes only own address, channel and availability')
    check(initial['channel'] == 'email' and initial['email'] == 'student@example.test', 'unconfigured profile defaults to its own email channel')
    check(all(isinstance(initial[key], bool) for key in ['emailAvailable', 'maxLinked', 'maxAvailable']), 'notification availability fields are booleans')
    admin_initial = admin.data(path)
    check(admin_initial['email'] == 'admin@example.test', 'administrator also receives only its own notification profile')
    student.error(path, 'POST', {'channel': 'none'}, 403, 'CSRF_FAILED', csrf=False)
    for value in [None, False, 0, [], {}, '', 'smtp', 'MAX']:
        student.error(path, 'POST', {'channel': value}, 422, 'VALIDATION_ERROR')
    for body in [{}, {'channel': 'none', 'userId': 'admin'}, {'channel': 'email', 'email': 'other@example.test'}]:
        student.error(path, 'POST', body, 422, 'VALIDATION_ERROR')
    student.error(path, 'PATCH', {'channel': 'none'}, 404, 'NOT_FOUND')
    key = str(uuid.uuid4())
    disabled = student.data(path, 'POST', {'channel': 'none'}, key)
    check(disabled['channel'] == 'none', 'authenticated student can disable external notifications')
    check(student.data(path, 'POST', {'channel': 'none'}, key) == disabled, 'notification preference retry is idempotent')
    check(student.data(path)['channel'] == 'none', 'preference persists after another request')
    check(admin.data(path) == admin_initial, 'student preference changes do not change another account')
    student.error(path, 'POST', {'channel': 'email'}, 409, 'IDEMPOTENCY_CONFLICT', key=key)
    student.error(path, 'POST', {'channel': 'max'}, 409 if initial['maxAvailable'] else 503, 'MAX_NOT_LINKED' if initial['maxAvailable'] else 'MAX_UNAVAILABLE')
    restored = student.data(path, 'POST', {'channel': 'email'})
    check(restored['channel'] == 'email' and restored['email'] == initial['email'], 'email channel restored without changing account address')


def ended_event_tests(teacher, student, student2):
    """An active lifecycle does not allow decisions after the actual event end."""
    path_ids = []
    start = datetime.now(timezone.utc) + timedelta(days=10)
    source = {
        'title': 'Проверка окончания времени мероприятия', 'description': 'Изолированная проверка API.',
        'type': 'help', 'location': 'Тестовая аудитория', 'audience': 'selected', 'groupIds': ['g1'],
        'startsAt': start.isoformat(timespec='seconds'), 'endsAt': (start + timedelta(hours=1)).isoformat(timespec='seconds'), 'limit': None,
    }

    def expire(request_id):
        test_db('UPDATE requests SET starts_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 HOUR), ends_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE id = ?', [request_id])

    try:
        pending = teacher.data('/requests', 'POST', source, expected=201)
        path_ids.append(pending['id'])
        approval = teacher.data('/requests/' + pending['id'])['approvals'][0]['id']
        expire(pending['id'])
        exposed = next(item for item in teacher.data('/workspace')['approvals'] if item['id'] == approval)
        check(exposed['allowedActions'] == [], 'expired event hides representative decision actions')
        for decision in ['approved', 'rejected']:
            teacher.error('/group-approvals/' + approval + '/decision', 'POST', {'decision': decision}, 409, 'EVENT_ENDED')
        check(test_db('SELECT decision FROM group_approvals WHERE id = ?', [approval])[0]['decision'] == 'pending', 'expired decision attempts preserve pending approval')

        approved = teacher.data('/requests', 'POST', dict(source, title='Ответы после времени окончания'), expected=201)
        path_ids.append(approved['id'])
        approval = teacher.data('/requests/' + approved['id'])['approvals'][0]['id']
        teacher.data('/group-approvals/' + approval + '/decision', 'POST', {'decision': 'approved'})
        invitations = {}
        for name, client in [('student', student), ('student2', student2)]:
            invitations[name] = next(item['id'] for item in client.data('/workspace')['invitations'] if item['requestId'] == approved['id'])
        student.data('/invitations/' + invitations['student'] + '/response', 'POST', {'action': 'accept'})
        expire(approved['id'])
        for name, client in [('student', student), ('student2', student2)]:
            view = next(item for item in client.data('/workspace')['invitations'] if item['id'] == invitations[name])
            check(view['allowedActions'] == [], f'expired event hides student actions for {name}')
        for action in ['accept', 'decline']:
            student2.error('/invitations/' + invitations['student2'] + '/response', 'POST', {'action': action}, 409, 'EVENT_ENDED')
        student.error('/invitations/' + invitations['student'] + '/response', 'POST', {'action': 'withdraw'}, 409, 'EVENT_ENDED')
        responses = {item['user_id']: item['response'] for item in test_db('SELECT user_id, response FROM invitations WHERE request_id = ?', [approved['id']])}
        check(responses == {'student': 'accepted', 'student2': 'pending'}, 'expired responses preserve participation history')
        closed = teacher.data('/requests/' + approved['id'] + '/complete', 'POST', {})
        check(closed['lifecycle'] == 'completed', 'author can mark an expired event completed')
    finally:
        # Only rows created by this test, only the guarded *_test database.
        for request_id in path_ids:
            for table in ['max_outbox', 'email_outbox']:
                test_db('DELETE FROM ' + table + ' WHERE notification_id IN (SELECT id FROM notifications WHERE request_id = ?)', [request_id])
            for table in ['notifications', 'invitations', 'group_approvals']:
                test_db('DELETE FROM ' + table + ' WHERE request_id = ?', [request_id])
            test_db('DELETE FROM requests WHERE id = ?', [request_id])


def account_access_tests(admin, teacher, student):
    """Activation/recovery is exercised over HTTP, without real users or MAX."""
    valid_password = 'new-site-password-2026'

    def create(label, active=False):
        account = admin.data('/admin/users', 'POST', {'name': 'Access ' + label, 'email': f'access-{label}@example.test', 'roles': ['teacher'], 'groupId': None}, expected=201)
        if active:
            fixture('activate-user', account['id'])
        return account

    def account_state(user_id):
        return test_db('SELECT active, password_hash, session_version, email FROM users WHERE id = ?', [user_id])[0]

    def token_state(user_id):
        rows = test_db('SELECT token_hash, purpose, session_version, expires_at, created_at FROM account_access_tokens WHERE user_id = ?', [user_id])
        return rows[0] if rows else None

    def age_code(user_id):
        test_db('UPDATE account_access_tokens SET created_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 31 SECOND) WHERE user_id = ?', [user_id])

    def issue(account, key=None):
        response = admin.data('/admin/users/' + account['id'] + '/access', 'POST', {}, key, expected=201)
        check(set(response) == {'token', 'expiresAt', 'purpose'}, 'access issue returns only token, expiry and purpose')
        check(isinstance(response['token'], str) and len(response['token']) == 64 and all(c in '0123456789abcdef' for c in response['token']), 'access token has 256 random bits encoded as lowercase hex')
        seconds_left = datetime.fromisoformat(response['expiresAt'].replace('Z', '+00:00')).timestamp() - time.time()
        ttl = 86400 if response['purpose'] == 'activation' else 3600
        check(ttl - 60 <= seconds_left <= ttl + 5, 'activation lasts 24 hours; recovery lasts one hour')
        return response

    def redeem(client, token, password=valid_password):
        return client.data('/auth/access', 'POST', {'token': token, 'password': password})

    def invalid_token(client, token):
        status, payload = client.call('/auth/access', 'POST', {'token': token, 'password': valid_password})
        check(status == 422 and payload['error']['code'] == 'INVALID_ACCESS_TOKEN', 'invalid access token has a generic validation response')
        check(set(payload['error']['fields']) == {'token'}, 'invalid token response points only to token field')
        return payload['error']

    notifications_before = {table: test_db(f'SELECT COUNT(*) AS n FROM {table}')[0]['n'] for table in ['notifications', 'email_outbox', 'max_outbox']}
    inactive = create('activation')
    target = '/admin/users/' + inactive['id'] + '/access'
    Client().error(target, 'POST', {}, 401, 'UNAUTHORIZED')
    student.error(target, 'POST', {}, 403, 'FORBIDDEN')
    teacher.error(target, 'POST', {}, 403, 'FORBIDDEN')
    admin.error(target, 'POST', {}, 403, 'CSRF_FAILED', csrf=False)
    admin.error(target, 'POST', {'email': 'another@example.test'}, 422, 'VALIDATION_ERROR')
    admin.error('/admin/users/nonexistent/access', 'POST', {}, 404, 'NOT_FOUND')
    before = account_state(inactive['id'])
    check(token_state(inactive['id']) is None and not int(before['active']), 'rejected issuance creates no token or activation')

    issue_key = str(uuid.uuid4())
    first = issue(inactive, issue_key)
    stored = token_state(inactive['id'])
    check(first['purpose'] == 'activation' and stored['purpose'] == 'activation', 'new inactive account receives activation purpose')
    check(stored['token_hash'] == hashlib.sha256(first['token'].encode()).hexdigest() and stored['token_hash'] != first['token'], 'only hash of the issued token is stored')
    check(int(stored['session_version']) == int(before['session_version']), 'issued token is bound to current credential version')
    check(account_state(inactive['id']) == before, 'issuing activation does not change credentials or active flag')
    check(test_db('SELECT result_json FROM idempotency_results WHERE operation_key = ?', [issue_key]) == [], 'plain access token is excluded from idempotency storage')
    check(first['token'] not in json.dumps(admin.data('/workspace')), 'access token does not leak into workspace or user directory')
    check(all(test_db(f'SELECT COUNT(*) AS n FROM {table}')[0]['n'] == count for table, count in notifications_before.items()), 'profile creation and access issuance do not create notifications or deliveries')
    admin.error(target, 'POST', {}, 429, 'TOO_MANY_ATTEMPTS', key=issue_key)
    check(token_state(inactive['id']) == stored, 'cooldown keeps the existing token usable')

    age_code(inactive['id'])
    current = issue(inactive)
    check(current['token'] != first['token'], 'reissue rotates the secret')
    check(token_state(inactive['id'])['token_hash'] == hashlib.sha256(current['token'].encode()).hexdigest(), 'reissue leaves only current token hash')
    bad_client = Client(source_ip='127.20.0.1')
    generic_error = invalid_token(bad_client, first['token'])
    for invalid in [None, '', 'short', 'g' * 64, 123, False, [], {}, 'f' * 64]:
        check(invalid_token(bad_client, invalid) == generic_error, 'malformed, revoked and unknown tokens reveal no account information')
    bad_client.error('/auth/access', 'POST', {'password': valid_password}, 422, 'INVALID_ACCESS_TOKEN')
    bad_client.error('/auth/access', 'POST', {'token': current['token'], 'password': valid_password}, 403, 'CSRF_FAILED', csrf=False)
    bad_client.error('/auth/access', 'POST', {'token': current['token'], 'password': valid_password, 'userId': 'admin'}, 422, 'VALIDATION_ERROR')

    password_client = Client(source_ip='127.20.0.2')
    for password in [None, False, 123, [], {}, 'a' * 11, 'a' * 73, '🙂' * 19, 'valid-password\x00with-nul']:
        status, payload = password_client.call('/auth/access', 'POST', {'token': current['token'], 'password': password})
        check(status == 422 and payload['error']['code'] == 'VALIDATION_ERROR' and 'password' in payload['error']['fields'], 'invalid password is reported as password field error')
        check(token_state(inactive['id']) is not None and account_state(inactive['id']) == before, 'invalid password neither consumes token nor alters credentials')
    password_client.error('/auth/access', 'POST', {'token': current['token']}, 422, 'VALIDATION_ERROR')

    test_db('UPDATE account_access_tokens SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE user_id = ?', [inactive['id']])
    check(invalid_token(Client(source_ip='127.20.0.3'), current['token']) == generic_error, 'expired token uses the same generic error')
    check(account_state(inactive['id']) == before, 'expired token does not activate user')
    age_code(inactive['id'])
    live = issue(inactive)
    redeemer = Client(source_ip='127.20.0.4')
    old_cookie = next(cookie.value for cookie in redeemer.jar if cookie.name == 'pokemon_session')
    old_csrf = redeemer.csrf
    result = redeem(redeemer, live['token'])
    check(set(result) == {'csrfToken'} and isinstance(result['csrfToken'], str) and result['csrfToken'] != old_csrf, 'redemption returns a rotated CSRF token without account internals')
    check(next(cookie.value for cookie in redeemer.jar if cookie.name == 'pokemon_session') != old_cookie, 'redemption rotates session identifier')
    redeemer.csrf = result['csrfToken']
    redeemer.error('/workspace', 'GET', None, 401, 'UNAUTHORIZED')
    after = account_state(inactive['id'])
    check(int(after['active']) == 1 and int(after['session_version']) == int(before['session_version']) + 1 and after['password_hash'] != before['password_hash'], 'redemption activates user and revokes previous credential version')
    check(token_state(inactive['id']) is None, 'success consumes the token')
    Client(email=inactive['email'], password=valid_password)
    check(invalid_token(redeemer, live['token']) == generic_error, 'used token cannot be redeemed again')

    # Simulate the recipient opening the first-login invitation after a busy day.
    delayed = create('delayed-activation')
    delayed_code = issue(delayed)
    test_db('UPDATE account_access_tokens SET created_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 13 HOUR), expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 11 HOUR) WHERE user_id = ?', [delayed['id']])
    redeem(Client(source_ip='127.20.0.11'), delayed_code['token'])
    check(int(account_state(delayed['id'])['active']) == 1 and token_state(delayed['id']) is None, 'first-login link still activates once after 13 hours')

    # Explicit character/byte boundaries prevent accidental bcrypt truncation.
    for label, password in [('unicode-min', 'Ж' * 12), ('bcrypt-max', '🙂' * 18)]:
        boundary = create(label)
        boundary_code = issue(boundary)
        redeem(Client(source_ip='127.20.0.5'), boundary_code['token'], password)
        Client(email=boundary['email'], password=password)

    recovery = create('recovery', active=True)
    old_session = Client(email=recovery['email'])
    old_session2 = Client(email=recovery['email'])
    recovery_before = account_state(recovery['id'])
    reset_code = issue(recovery)
    check(reset_code['purpose'] == 'reset', 'active account receives recovery purpose')
    check(account_state(recovery['id']) == recovery_before, 'issuing recovery keeps current password and credential version')
    Client(email=recovery['email'])
    old_session.data('/workspace')
    redeem(Client(source_ip='127.20.0.6'), reset_code['token'])
    old_session.error('/workspace', 'GET', None, 401, 'UNAUTHORIZED')
    old_session2.error('/workspace', 'GET', None, 401, 'UNAUTHORIZED')
    Client().error('/auth/login', 'POST', {'email': recovery['email'], 'password': 'test-only-password'}, 401, 'INVALID_CREDENTIALS')
    recovered_session = Client(email=recovery['email'], password=valid_password)

    # Two independent browser sessions can redeem one token only once.
    race_code = issue(recovery)
    contenders = [Client(source_ip='127.20.0.7'), Client(source_ip='127.20.0.8')]
    with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
        outcomes = list(pool.map(lambda client: client.call('/auth/access', 'POST', {'token': race_code['token'], 'password': 'race-password-2026'}), contenders))
    check(sorted(status for status, _ in outcomes) == [200, 422], 'only one concurrent redemption succeeds')
    check(next(payload for status, payload in outcomes if status == 422)['error']['code'] == 'INVALID_ACCESS_TOKEN', 'losing concurrent redemption gets generic token error')
    recovered_session.error('/workspace', 'GET', None, 401, 'UNAUTHORIZED')
    check(int(account_state(recovery['id'])['session_version']) == int(recovery_before['session_version']) + 2, 'concurrent redemption changes credential version exactly once')
    Client(email=recovery['email'], password='race-password-2026')

    # Changing email and using the administrator CLI each revoke pending links.
    email_code = issue(recovery)
    new_email = 'access-recovery-changed@example.test'
    admin.data('/admin/users/' + recovery['id'], 'PATCH', {'email': new_email})
    check(token_state(recovery['id']) is None, 'email change deletes pending access token')
    check(invalid_token(Client(source_ip='127.20.0.9'), email_code['token']) == generic_error, 'link issued for previous email cannot be redeemed')
    pre_cli_session = Client(email=new_email, password='race-password-2026')
    cli_code = issue(recovery)
    cli_output = php('scripts/user-access.php', recovery['id'])
    # The CLI's randomly generated password is deliberately never read or logged.
    credentials_path = Path(cli_output.split('Учётные данные: ', 1)[1].splitlines()[0])
    check(credentials_path.resolve().parent == (ROOT / '.local/account-access').resolve(), 'CLI credentials stay in local private directory')
    credentials_path.unlink()
    check(token_state(recovery['id']) is None, 'CLI reset deletes pending web token')
    pre_cli_session.error('/workspace', 'GET', None, 401, 'UNAUTHORIZED')
    check(invalid_token(Client(source_ip='127.20.0.10'), cli_code['token']) == generic_error, 'link issued before CLI reset cannot be redeemed')

    # Failure limits are separate from login, apply before costly verification,
    # and successful use releases its own reservation without clearing failures.
    rate_target = create('rate')
    rate_code = issue(rate_target)
    rate_client = Client(source_ip='127.21.0.1')
    rate_bucket = login_bucket('ip', '127.21.0.1')
    for _ in range(20):
        invalid_token(rate_client, 'e' * 64)
    rate_client.error('/auth/access', 'POST', {'token': rate_code['token'], 'password': valid_password}, 429, 'TOO_MANY_ATTEMPTS')
    check(int(test_db('SELECT attempts FROM account_access_attempts WHERE bucket = ?', [rate_bucket])[0]['attempts']) == 20, 'access failure limit is exact and blocks even a known token')
    check(token_state(rate_target['id']) is not None, 'rate rejection does not consume valid token')
    redeem(Client(source_ip='127.21.0.2'), rate_code['token'])
    check(int(test_db('SELECT attempts FROM account_access_attempts WHERE bucket = ?', [login_bucket('ip', '127.21.0.2')])[0]['attempts']) == 0, 'successful redemption releases only its own reservation')
    check(int(test_db('SELECT attempts FROM account_access_attempts WHERE bucket = ?', [rate_bucket])[0]['attempts']) == 20, 'success from another IP does not clear accumulated failures')
    test_db('UPDATE account_access_attempts SET window_started = ? WHERE bucket = ?', [int(time.time()) - 901, rate_bucket])
    invalid_token(rate_client, 'e' * 64)
    check(int(test_db('SELECT attempts FROM account_access_attempts WHERE bucket = ?', [rate_bucket])[0]['attempts']) == 1, 'expired access-rate window starts again')

    parallel_ip = '127.21.0.3'
    parallel = [Client(source_ip=parallel_ip) for _ in range(24)]
    with concurrent.futures.ThreadPoolExecutor(max_workers=8) as pool:
        outcomes = list(pool.map(lambda client: client.call('/auth/access', 'POST', {'token': 'd' * 64, 'password': valid_password}), parallel))
    check(sorted(status for status, _ in outcomes) == [422] * 20 + [429] * 4, 'concurrent access failures cannot bypass the twenty-attempt limit')
    check(int(test_db('SELECT attempts FROM account_access_attempts WHERE bucket = ?', [login_bucket('ip', parallel_ip)])[0]['attempts']) == 20, 'concurrent access failure count is exact')

def analytics_tests(admin, teacher, student):
    """Reports keep group permission, student answers, lifecycle and recruitment separate."""
    path = '/admin/analytics'
    Client().error(path, 'GET', None, 401, 'UNAUTHORIZED')
    teacher.error(path, 'GET', None, 403, 'FORBIDDEN')
    student.error(path, 'GET', None, 403, 'FORBIDDEN')
    for query in [{'lifecycle': 'full'}, {'type': 'bad'}, {'from': '2031-02-30'}, {'to': '2031-5-10'}, {'from': '2031-05-11', 'to': '2031-05-10'}, {'page': 0}, {'page': -1}, {'page': '1.5'}, {'perPage': 0}, {'perPage': 101}, {'other': 'unknown'}]:
        admin.error(path + '?' + urlencode(query), 'GET', None, 422, 'VALIDATION_ERROR')
    admin.error(path + '?type[]=event', 'GET', None, 422, 'VALIDATION_ERROR')

    groups = ['g1']
    leaders = []
    for label in ['report-two', 'report-three']:
        group = admin.data('/admin/groups', 'POST', {'name': label, 'faculty': 'Отчёты', 'curatorId': None, 'leaderId': None}, expected=201)
        user = admin.data('/admin/users', 'POST', {'name': label + ' leader', 'email': label + '@example.test', 'roles': ['student', 'leader'], 'groupId': group['id']}, expected=201)
        fixture('activate-user', user['id'])
        admin.data('/admin/groups/' + group['id'], 'PATCH', {'leaderId': user['id']})
        groups.append(group['id'])
        leaders.append((user, Client(email=user['email'])))
    main = teacher.data('/requests', 'POST', {'title': 'Отчёт по решениям и ответам', 'description': 'Проверка разных этапов', 'type': 'help', 'location': 'Библиотека', 'startsAt': '2031-05-10T00:00:00+11:00', 'endsAt': '2031-05-10T01:00:00+11:00', 'audience': 'selected', 'groupIds': groups, 'limit': 2}, expected=201)
    initial = teacher.data('/requests/' + main['id'])
    check(initial['summary']['groups'] == {'total': 3, 'pending': 3, 'approved': 0, 'rejected': 0}, 'creator summary starts with three pending group permissions')
    check(initial['summary']['students'] == {'total': 0, 'pending': 0, 'accepted': 0, 'reserved': 0, 'declined': 0}, 'pending group decisions do not create student responses')
    approvals = {item['groupId']: item['id'] for item in initial['approvals']}
    teacher.data('/group-approvals/' + approvals['g1'] + '/decision', 'POST', {'decision': 'approved'})
    leaders[0][1].data('/group-approvals/' + approvals[groups[1]] + '/decision', 'POST', {'decision': 'rejected'})
    report = teacher.data('/requests/' + main['id'])
    check(report['summary']['groups'] == {'total': 3, 'pending': 1, 'approved': 1, 'rejected': 1}, 'creator reports pending, approved and rejected group decisions independently')
    check(report['request']['groupDecisionCounts'] == {'pending': 1, 'approved': 1, 'rejected': 1}, 'request cards receive the same group decision counts')
    records = {item['groupId']: item for item in report['approvals']}
    curator = records['g1']
    leader = records[groups[1]]
    waiting = records[groups[2]]
    check(curator['responsibleId'] == 'teacher' and curator['responsibleName'] == 'teacher' and curator['responsibleRole'] == 'curator', 'current curator is identified by role and display name')
    check(curator['decidedBy'] == 'teacher' and curator['decidedByName'] == 'teacher' and curator['decidedRole'] == 'curator' and curator['decidedAt'].endswith('Z'), 'new curator decision records actual role, author and UTC time')
    check(leader['decidedBy'] == leaders[0][0]['id'] and leader['decidedByName'] == leaders[0][0]['name'] and leader['decidedRole'] == 'leader' and leader['decidedAt'].endswith('Z'), 'leader decision records acting leader rather than generic account role')
    check(waiting['decision'] == 'pending' and waiting['decidedBy'] is None and waiting['decidedRole'] is None and waiting['decidedAt'] is None, 'pending decisions have no invented audit values')
    admin.data('/admin/groups/g1', 'PATCH', {'curatorId': None})
    reassigned = next(item for item in teacher.data('/requests/' + main['id'])['approvals'] if item['groupId'] == 'g1')
    check(reassigned['responsibleId'] == 'student2' and reassigned['responsibleRole'] == 'leader' and reassigned['decidedBy'] == 'teacher' and reassigned['decidedRole'] == 'curator' and reassigned['decidedAt'] == curator['decidedAt'], 'current representative changes without rewriting historical decision audit')
    admin.data('/admin/groups/g1', 'PATCH', {'curatorId': 'teacher'})
    test_db('UPDATE group_approvals SET decided_role = NULL, decided_at = NULL WHERE id = ?', [leader['id']])
    legacy = next(item for item in teacher.data('/requests/' + main['id'])['approvals'] if item['id'] == leader['id'])
    check(legacy['decidedByName'] == leaders[0][0]['name'] and legacy['decidedRole'] is None and legacy['decidedAt'] is None, 'old decisions keep unknown audit values even when current roles are known')

    invites = test_db('SELECT id, user_id FROM invitations WHERE request_id = ? ORDER BY user_id', [main['id']])
    check(len(invites) >= 4, 'report fixture has four distinct invited users')
    pool = [item['user_id'] for item in invites[:4]]
    for item, response in zip(invites, ['accepted', 'declined', 'withdrawn', 'pending']):
        test_db('UPDATE invitations SET response = ? WHERE id = ?', [response, item['id']])
    main_total = len(invites)
    report = teacher.data('/requests/' + main['id'])
    main_students = {'total': main_total, 'pending': main_total - 3, 'accepted': 1, 'reserved': 0, 'declined': 2}
    check(report['summary']['students'] == main_students, 'creator student summary combines withdrawn into declined without leaking reasons')
    check(report['summary']['capacity'] == {'limit': 2, 'accepted': 1, 'remaining': 1, 'full': False}, 'capacity reports accepted invitations rather than group approvals')
    check(len(report['responses']) == main_total and all(set(item) == {'id', 'userId', 'name', 'groupId', 'response', 'reservationPosition'} for item in report['responses']), 'detailed response report provides names and only safe response fields')
    check({item['response'] for item in report['responses']} == {'pending', 'accepted', 'declined'}, 'detailed responses never expose withdrawn or automatic-refusal metadata')
    non_owner = student.data('/requests/' + main['id'])
    check('summary' not in non_owner and non_owner['responses'] == [] and non_owner['approvals'] == [], 'other participants receive no creator summary or other students identities')
    admin.error('/requests/' + main['id'], 'GET', None, 404, 'NOT_FOUND')
    admin.error('/requests/' + main['id'], 'PATCH', {'title': 'No global write access'}, 403, 'FORBIDDEN')
    admin_report = admin.data('/admin/analytics/requests/' + main['id'])
    check(admin_report['summary'] == report['summary'] and admin_report['responses'] == report['responses'] and admin_report['author'] == 'teacher' and admin_report['authorId'] == 'teacher', 'separate administrative drilldown provides complete read-only creator report')
    check(admin_report['request']['allowedActions'] == [], 'administrative report advertises no mutation actions')
    teacher.error('/admin/analytics/requests/' + main['id'], 'GET', None, 403, 'FORBIDDEN')
    student.error('/admin/analytics/requests/' + main['id'], 'GET', None, 403, 'FORBIDDEN')
    admin.error('/admin/analytics/requests/missing', 'GET', None, 404, 'NOT_FOUND')

    # Compact SQL fixtures isolate calendar, pagination and transparent insight signals.
    # Every accepted active interval is separate: no impossible overlapping bookings.
    fixtures = []
    def add(label, starts, kind='event', lifecycle='active', limit=None, age=1, decisions=('approved',), responses=(), author='teacher'):
        request_id = 'analytics-' + label
        start = datetime.fromisoformat(starts)
        end = start + timedelta(seconds=30)
        created = (datetime.now(timezone.utc) - timedelta(hours=age)).strftime('%Y-%m-%d %H:%M:%S')
        test_db('INSERT INTO requests (id, author_id, title, description, type, location, starts_at, ends_at, audience, participant_limit, lifecycle, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [request_id, author, label, 'Synthetic analytics fixture', kind, '', start.astimezone(timezone.utc).strftime('%Y-%m-%d %H:%M:%S'), end.astimezone(timezone.utc).strftime('%Y-%m-%d %H:%M:%S'), 'selected', limit, lifecycle, created, created])
        for index, decision in enumerate(decisions):
            test_db('INSERT INTO group_approvals (id, request_id, group_id, decision) VALUES (?, ?, ?, ?)', [request_id + '-g' + str(index), request_id, groups[index], decision])
        for index, response in enumerate(responses):
            test_db('INSERT INTO invitations (id, request_id, user_id, group_id, response) VALUES (?, ?, ?, ?, ?)', [request_id + '-i' + str(index), request_id, pool[index], 'g1', response])
        fixtures.append({'id': request_id, 'lifecycle': lifecycle, 'decisions': decisions, 'responses': responses})
        return request_id

    full_id = add('full', '2031-05-10T23:59:59+11:00', limit=2, responses=('accepted', 'accepted', 'pending'))
    empty_completed = add('completed-zero', '2031-05-11T00:00:00+11:00', lifecycle='completed', age=72, decisions=('pending',))
    cancelled_id = add('cancelled-full', '2031-05-09T12:00:00+11:00', kind='help', lifecycle='cancelled', limit=1, age=72, responses=('accepted',))
    positive_id = add('high-accept', '2031-05-11T12:00:00+11:00', kind='help', responses=('accepted', 'accepted', 'accepted', 'declined'))
    declined_id = add('high-decline', '2031-05-11T14:00:00+11:00', lifecycle='completed', responses=('accepted', 'declined', 'withdrawn', 'withdrawn'), author='admin')
    fresh_id = add('fresh-zero', '2031-05-11T15:00:00+11:00', decisions=('pending', 'pending'), responses=('pending', 'pending'))
    stale_group_id = add('stale-groups', '2031-05-11T16:00:00+11:00', kind='help', age=72, decisions=('pending', 'pending', 'rejected'))
    stale_students_id = add('stale-zero', '2031-05-11T17:00:00+11:00', kind='help', age=72, responses=('pending', 'pending', 'pending'))
    sample_id = add('small-sample', '2031-05-11T18:00:00+11:00', limit=5, responses=('accepted', 'declined'))
    for index in range(30):
        responses = ('accepted', 'accepted') if index < 6 else (('accepted', 'declined', 'declined', 'withdrawn') if index < 12 else ())
        add('page-' + str(index), '2031-06-01T00:' + str(index).zfill(2) + ':00+11:00', limit=2 if index < 6 else None, responses=responses)

    scope = {'from': '2031-05-01', 'to': '2031-06-01'}
    def get(**extra):
        return admin.data(path + '?' + urlencode(scope | extra))
    all_report = get()
    requests_expected = {'total': 40, 'active': 37, 'cancelled': 1, 'completed': 2}
    groups_expected = {'total': 3, 'pending': 1, 'approved': 1, 'rejected': 1}
    students_expected = dict(main_students)
    for item in fixtures:
        groups_expected['total'] += len(item['decisions'])
        for decision in item['decisions']:
            groups_expected[decision] += 1
        students_expected['total'] += len(item['responses'])
        for response in item['responses']:
            students_expected['declined' if response == 'withdrawn' else response] += 1
    check(all_report['summary'] == {'requests': requests_expected, 'groups': groups_expected, 'students': students_expected}, 'administrative aggregates count the entire filtered set without multiplying joins or counting unique people')
    check(all_report['pagination'] == {'page': 1, 'perPage': 25, 'total': 40, 'pages': 2} and len(all_report['items']) == 25, 'default page size is twenty-five with explicit full total')
    second = get(page=2)
    first_ids = {item['request']['id'] for item in all_report['items']}
    second_ids = {item['request']['id'] for item in second['items']}
    check(len(second['items']) == 15 and not first_ids & second_ids and len(first_ids | second_ids) == 40, 'stable pages expose every filtered request exactly once')
    check(second['summary'] == all_report['summary'] and second['insights'] == all_report['insights'], 'summary and insights are independent of list pagination')
    out_of_range = get(page=999)
    check(out_of_range['items'] == [] and out_of_range['pagination']['total'] == 40 and out_of_range['summary'] == all_report['summary'], 'out-of-range page stays explicit without truncating aggregate totals')
    check(all(item['request']['allowedActions'] == [] and set(item['author']) == {'id', 'name'} for item in all_report['items']), 'analytics list is read-only and includes only safe author identity')

    day = admin.data(path + '?' + urlencode({'from': '2031-05-10', 'to': '2031-05-10'}))
    check({item['request']['id'] for item in day['items']} == {main['id'], full_id}, 'Magadan calendar filter includes local midnight and last second, excludes following midnight')
    check(day['summary']['requests'] == {'total': 2, 'active': 2, 'cancelled': 0, 'completed': 0}, 'full recruitment stays active rather than completed')
    event_day = admin.data(path + '?' + urlencode({'from': '2031-05-10', 'to': '2031-05-10', 'type': 'event'}))
    check([item['request']['id'] for item in event_day['items']] == [full_id], 'type and date filters combine')
    completed = get(lifecycle='completed')
    check(completed['summary']['requests'] == {'total': 2, 'active': 0, 'cancelled': 0, 'completed': 2}, 'lifecycle filtering uses actual stored lifecycle')
    check({item['request']['id'] for item in completed['items']} == {empty_completed, declined_id}, 'completed filter contains only completed requests')
    empty = admin.data(path + '?from=2099-01-01&to=2099-01-01')
    check(empty['summary']['requests'] == {'total': 0, 'active': 0, 'cancelled': 0, 'completed': 0} and empty['items'] == [] and empty['pagination']['pages'] == 0, 'empty filters return numeric zero summaries and no artificial rows')

    # A small date scope makes every insight visible; full scope checks top limits.
    insights = admin.data(path + '?from=2031-05-09&to=2031-05-11&perPage=1')['insights']
    positive = {item['request']['id']: item for item in insights['successful']}
    attention = {item['request']['id']: item for item in insights['attention']}
    check(set(positive) == {full_id, positive_id} and set(attention) == {main['id'], declined_id, stale_group_id, stale_students_id}, 'insights use stated evidence signals from all filtered requests rather than one list item')
    check(positive[full_id]['summary']['capacity']['full'] and positive[full_id]['request']['lifecycle'] == 'active', 'filled limit is a recruitment signal without auto-completion')
    check([reason['code'] for reason in positive[positive_id]['reasons']] == ['high_acceptance'] and positive[positive_id]['metrics']['acceptanceRate'] == .75, 'unlimited request can have strong acceptance among at least three responders')
    check(attention[declined_id]['summary']['students']['declined'] == 3 and attention[declined_id]['metrics']['responded'] == 4 and attention[declined_id]['metrics']['declineRate'] == .75, 'withdrawn is counted as ordinary declined in aggregate insights')
    check([reason['code'] for reason in attention[stale_group_id]['reasons']] == ['awaiting_group_approvals'], 'old request with majority of undecided groups is identified by factual approval signal')
    check([reason['code'] for reason in attention[stale_students_id]['reasons']] == ['no_responses'] and attention[stale_students_id]['metrics']['acceptanceRate'] is None, 'old unanswered invitations do not divide by zero')
    check(not ({cancelled_id, fresh_id, empty_completed, sample_id} & (set(positive) | set(attention))), 'cancelled, fresh zero-response, empty completed and insufficient-sample requests are not invented successes or failures')
    check(insights['thresholds'] == {'minResponses': 3, 'positiveAcceptanceRate': .7, 'highDeclineRate': .5, 'staleAfterHours': 48, 'pendingApprovalMajority': .5, 'ageSignalsActiveOnly': True, 'maxItems': 5}, 'insight thresholds are explicit metadata for explanation')
    check(all_report['insights']['totals'] == {'successful': 8, 'attention': 10} and len(all_report['insights']['successful']) == 5 and len(all_report['insights']['attention']) == 5, 'top-five presentation reports total qualifying requests across all pages')
    serialized = json.dumps(all_report, ensure_ascii=False)
    check(not any(private in serialized for private in ['password_hash', 'session_version', 'max_user_id', 'token_hash', 'withdrawn', 'TIME_CONFLICT']), 'analytics payload excludes credentials, MAX identifiers and private refusal causes')

def terminal_response_tests():
    """Real HTTP/SQL: refusal is final for one invitation, with no privileged bypass."""
    teacher, student, admin = [Client(user) for user in ['teacher', 'student', 'admin']]
    case_number = 0
    for privileged in [False, True]:
        if privileged:
            admin.data('/admin/users/student', 'PATCH', {'roles': ['student', 'admin']})
            check('admin' in student.data('/workspace')['viewer']['roles'], 'test participant also has current administrator rights')
        creator = student if privileged else teacher
        for action in ['decline', 'withdraw']:
            case_number += 1
            source = {'title': 'Окончательный ответ ' + str(case_number), 'description': 'Изолированный HTTP-сценарий отказа.',
                      'type': 'help', 'location': 'Тестовая аудитория', 'audience': 'selected', 'groupIds': ['g1'], 'limit': 2,
                      'startsAt': f'2031-06-{case_number:02d}T10:00:00+11:00', 'endsAt': f'2031-06-{case_number:02d}T11:00:00+11:00'}
            event = creator.data('/requests', 'POST', source, expected=201)
            if privileged:
                check(event['authorId'] == 'student', 'privileged participant is also the request author')
            approval = next(item['id'] for item in teacher.data('/workspace')['approvals'] if item['requestId'] == event['id'])
            teacher.data('/group-approvals/' + approval + '/decision', 'POST', {'decision': 'approved'})
            invitation = next(item['id'] for item in student.data('/workspace')['invitations'] if item['requestId'] == event['id'])
            path = '/invitations/' + invitation + '/response'
            accept_key = str(uuid.uuid4())
            if action == 'withdraw':
                student.data(path, 'POST', {'action': 'accept'}, key=accept_key)
            terminal_key = str(uuid.uuid4())
            terminal = student.data(path, 'POST', {'action': action}, key=terminal_key)
            expected = 'declined' if action == 'decline' else 'withdrawn'
            check(terminal['response'] == expected and terminal['allowedActions'] == [], 'final refusal hides all participation actions')
            before = test_db('SELECT id FROM notifications WHERE request_id = ? ORDER BY id', [event['id']])
            check(student.data(path, 'POST', {'action': action}, key=terminal_key) == terminal, 'same idempotency key returns the original refusal result')
            if action == 'withdraw':
                check(student.data(path, 'POST', {'action': 'accept'}, key=accept_key)['response'] == 'accepted', 'retry of an old successful accept returns its cached first result')
            student.error(path, 'POST', {'action': 'accept'}, 409, 'STATE_CHANGED')
            student.error(path, 'POST', {'action': 'reserve'}, 409, 'STATE_CHANGED')
            current = next(item for item in student.data('/workspace')['invitations'] if item['id'] == invitation)
            check(current['response'] == expected and current['allowedActions'] == [], 'fresh accept and cached replay cannot change the final database response')
            check(creator.data('/requests/' + event['id'])['request']['participantCount'] == 0, 'rejected reaccept does not occupy a place')
            check(test_db('SELECT id FROM notifications WHERE request_id = ? ORDER BY id', [event['id']]) == before, 'rejected reaccept and repeated key create no domain notifications')
            # A new non-overlapping event is still open to the same person.
            other_source = dict(source, title='Другая заявка ' + str(case_number),
                                startsAt=f'2031-06-{case_number:02d}T13:00:00+11:00', endsAt=f'2031-06-{case_number:02d}T14:00:00+11:00')
            other = creator.data('/requests', 'POST', other_source, expected=201)
            approval = next(item['id'] for item in teacher.data('/workspace')['approvals'] if item['requestId'] == other['id'])
            teacher.data('/group-approvals/' + approval + '/decision', 'POST', {'decision': 'approved'})
            other_invitation = next(item['id'] for item in student.data('/workspace')['invitations'] if item['requestId'] == other['id'])
            check(student.data('/invitations/' + other_invitation + '/response', 'POST', {'action': 'accept'})['response'] == 'accepted', 'refusal belongs to one request and does not block other invitations')


def reservation_tests():
    """Opt-in reserve, FIFO, atomic replacement, terminal answers and no broadcasts."""
    teacher, admin = Client('teacher'), Client('admin')
    users = [('student', Client('student')), ('student2', Client('student2'))]
    for index in range(3):
        email = f'reserve-{index}@example.test'
        user = admin.data('/admin/users', 'POST', {'name': f'Reserve {index}', 'email': email, 'roles': ['student'], 'groupId': 'g1'}, expected=201)
        fixture('activate-user', user['id'])
        users.append((user['id'], Client(email=email)))
    (a_id, a), (b_id, b), (c_id, c), (d_id, d), (e_id, e) = users
    serial = 0

    def event(label, limit=1, same_time=None):
        nonlocal serial
        serial += 1
        start = same_time or f'2033-07-{serial:02d}T10:00:00+11:00'
        end = (datetime.fromisoformat(start.replace('Z', '+00:00')) + timedelta(hours=2)).isoformat()
        body = {'title': label, 'description': 'Изолированная проверка резервной очереди.', 'type': 'help', 'location': 'Тест', 'audience': 'selected', 'groupIds': ['g1'], 'limit': limit, 'startsAt': start, 'endsAt': end}
        item = teacher.data('/requests', 'POST', body, expected=201)
        approval = teacher.data('/requests/' + item['id'])['approvals'][0]['id']
        teacher.data('/group-approvals/' + approval + '/decision', 'POST', {'decision': 'approved'})
        invites = {uid: next(i['id'] for i in client.data('/workspace')['invitations'] if i['requestId'] == item['id']) for uid, client in users}
        return item, invites

    def respond(client, invitation, action, key=None):
        return client.data('/invitations/' + invitation + '/response', 'POST', {'action': action}, key=key)

    def denied(client, invitation, action, code='STATE_CHANGED'):
        client.error('/invitations/' + invitation + '/response', 'POST', {'action': action}, 409, code)

    def full_notices(request_id):
        return test_db("SELECT id FROM notifications WHERE request_id = ? AND (event_key = ? OR event_key LIKE ?) ORDER BY id", [request_id, 'full:' + request_id, 'full:' + request_id + ':%'])

    def pending_external(user_id, event_key):
        """Legacy synthetic queue rows only; new self-action notices are deliberately not delivered."""
        notice = test_db('SELECT id FROM notifications WHERE user_id=? AND event_key=?', [user_id, event_key])[0]['id']
        result = []
        for table in ['max_outbox', 'email_outbox']:
            existing = test_db(f'SELECT id FROM {table} WHERE notification_id=?', [notice])
            if existing:
                oid = existing[0]['id']
            else:
                oid = uuid.uuid4().hex
                if table == 'max_outbox':
                    test_db('INSERT INTO max_outbox(id,event_key,user_id,notification_id,max_user_id,text) VALUES(?,?,?,?,?,?)', [oid, 'fixture:'+oid, user_id, notice, '999999999', 'Synthetic queue fixture'])
                else:
                    test_db('INSERT INTO email_outbox(id,event_key,user_id,notification_id,recipient_email) VALUES(?,?,?,?,?)', [oid, 'fixture:'+oid, user_id, notice, 'queue@example.invalid'])
            result.append((table, oid))
        return result

    def assert_cancelled(copies, label):
        check(all(test_db(f'SELECT state FROM {table} WHERE id=?', [oid])[0]['state'] == 'cancelled' for table, oid in copies), label)

    item, inv = event('FIFO replacement')
    respond(a, inv[a_id], 'accept')
    denied(e, inv[e_id], 'accept', 'CAPACITY_FULL')
    full = next(i for i in b.data('/workspace')['invitations'] if i['id'] == inv[b_id])
    check(full['allowedActions'] == ['reserve', 'decline'], 'full invitation offers explicit reserve, never a silent conversion')
    key = str(uuid.uuid4())
    first = respond(b, inv[b_id], 'reserve', key)
    second = respond(c, inv[c_id], 'reserve')
    first_copies = pending_external(b_id, 'reservation:' + inv[b_id])
    check(first['response'] == 'reserved' and first['reservationPosition'] == 1 and first['reservedAt'], 'first explicit reserve has FIFO position and timestamp')
    check(second['response'] == 'reserved' and second['reservationPosition'] == 2, 'second explicit reserve is queued behind first')
    before = test_db('SELECT id FROM notifications WHERE request_id = ? ORDER BY id', [item['id']])
    check(respond(b, inv[b_id], 'reserve', key) == first, 'reserve command replay is idempotent')
    respond(b, inv[b_id], 'reserve')
    check(test_db('SELECT id FROM notifications WHERE request_id = ? ORDER BY id', [item['id']]) == before, 'fresh duplicate reserve creates no notifications or queue reset')
    admin.error('/admin/users/' + c_id, 'PATCH', {'roles': ['teacher'], 'groupId': None}, 422, 'VALIDATION_ERROR')
    respond(d, inv[d_id], 'reserve')
    withdrawn_copies = pending_external(d_id, 'reservation:' + inv[d_id])
    check(respond(d, inv[d_id], 'withdraw')['response'] == 'withdrawn', 'leaving reserve is a terminal withdrawal')
    assert_cancelled(withdrawn_copies, 'leaving reserve cancels obsolete pending email/MAX confirmation')
    denied(d, inv[d_id], 'reserve'); denied(d, inv[d_id], 'accept')
    e.error('/invitations/' + inv[b_id] + '/response', 'POST', {'action': 'reserve'}, 404, 'NOT_FOUND')
    notices = full_notices(item['id'])
    respond(a, inv[a_id], 'withdraw')
    assert_cancelled(first_copies, 'promotion cancels the old pending reserve confirmation on both channels')
    current = {i['user_id']: i['response'] for i in test_db('SELECT user_id, response FROM invitations WHERE request_id = ?', [item['id']])}
    check(current[b_id] == 'accepted' and current[c_id] == 'reserved', 'vacancy atomically promotes the oldest valid reserve only')
    report = teacher.data('/requests/' + item['id'])
    check(report['request']['status'] == 'full' and report['request']['participantCount'] == 1 and report['request']['reservedCount'] == 1 and not report['request']['needsRefill'], 'replacement keeps capacity full with no stale refill flag')
    check(report['summary']['students'] == {'total': 5, 'pending': 1, 'accepted': 1, 'reserved': 1, 'declined': 2}, 'creator summary separates reserve and preserves total invariant')
    check(next(r for r in report['responses'] if r['userId'] == c_id)['reservationPosition'] == 1, 'creator sees safe FIFO position of remaining reserve')
    check(full_notices(item['id']) == notices, 'atomic replacement sends no repeated full broadcast')
    denied(a, inv[a_id], 'accept'); denied(a, inv[a_id], 'reserve')
    promoted_copies = pending_external(b_id, 'reservation-promoted:' + inv[b_id])
    full_copies = pending_external(item['authorId'], 'full:' + item['id'])
    respond(b, inv[b_id], 'withdraw')
    assert_cancelled(promoted_copies, 'withdrawal after promotion cancels obsolete pending promotion notices')
    respond(c, inv[c_id], 'withdraw')
    assert_cancelled(full_copies, 'real vacancy cancels pending full announcements on both channels')
    vacant = teacher.data('/requests/' + item['id'])['request']
    check(vacant['participantCount'] == 0 and vacant['needsRefill'] and vacant['status'] == 'refill', 'unfilled vacancy is marked only after the reserve is exhausted')
    respond(e, inv[e_id], 'accept')
    check(not teacher.data('/requests/' + item['id'])['request']['needsRefill'], 'manual refill clears the flag')
    check(full_notices(item['id']) == notices, 'later refill still does not repeat already-announced full notices')

    for leaving in [1, 2]:
        order, pi = event('Leave queue position ' + str(leaving))
        respond(a, pi[a_id], 'accept')
        for uid, client in users[1:4]: respond(client, pi[uid], 'reserve')
        timestamps = {r['id']: r['reserved_at'] for r in test_db("SELECT id,reserved_at FROM invitations WHERE request_id=? AND response='reserved'", [order['id']])}
        leaving_id, leaving_client = users[leaving]
        before_notices = full_notices(order['id'])
        result = respond(leaving_client, pi[leaving_id], 'withdraw')
        check(result['response'] == 'withdrawn' and result['reservationPosition'] is None and result['reservedAt'] is None and result['allowedActions'] == [], f'position {leaving} leaves reserve with a clean terminal DTO')
        expected_queue = [(uid, client) for uid, client in users[1:4] if uid != leaving_id]
        for position, (uid, client) in enumerate(expected_queue, 1):
            own = next(i for i in client.data('/workspace')['invitations'] if i['id'] == pi[uid])
            check(own['response'] == 'reserved' and own['reservationPosition'] == position, f'leaving position {leaving} shifts remaining FIFO positions without holes')
        survivors = test_db("SELECT id,reserved_at FROM invitations WHERE request_id=? AND response='reserved'", [order['id']])
        check(all(r['reserved_at'] == timestamps[r['id']] for r in survivors), 'queue withdrawal never resets the waiting time of survivors')
        denied(leaving_client, pi[leaving_id], 'accept'); denied(leaving_client, pi[leaving_id], 'reserve')
        report = teacher.data('/requests/' + order['id'])
        check(report['summary']['students'] == {'total': 5, 'pending': 1, 'accepted': 1, 'reserved': 2, 'declined': 1}, 'queue withdrawal moves exactly one reserve to ordinary creator refusal')
        check(report['request']['participantCount'] == 1 and report['request']['reservedCount'] == 2 and report['request']['status'] == 'full', 'leaving reserve cannot vacate a main-team seat or promote another reserve')
        check(full_notices(order['id']) == before_notices, 'leaving first or middle reserve creates no full broadcast')
        admin_detail = admin.data('/admin/analytics/requests/' + order['id'])
        check(admin_detail['summary'] == report['summary'] and admin_detail['responses'] == report['responses'], 'admin drilldown and author detail agree on nonzero reserve and FIFO positions')
        check(admin_detail['request']['allowedActions'] == [], 'admin reserve drilldown stays read-only')
        day = datetime.fromisoformat(order['startsAt'].replace('Z', '+00:00')).astimezone(timezone(timedelta(hours=11))).date().isoformat()
        analysis = admin.data('/admin/analytics?' + urlencode({'from': day, 'to': day}))
        check(analysis['summary']['students'] == report['summary']['students'], 'admin aggregate includes reserve as a separate nonzero category')
        listing = next(i for i in analysis['items'] if i['request']['id'] == order['id'])
        check(listing['summary'] == report['summary'] and listing['request']['reservedCount'] == 2, 'admin list card and detail count reserve consistently')
        signal = next(i for i in analysis['insights']['successful'] if i['request']['id'] == order['id'])
        check(signal['summary']['students']['reserved'] == 2 and signal['metrics']['responded'] == 2 and signal['metrics']['acceptanceRate'] == .5 and signal['metrics']['declineRate'] == .5, 'reserve never inflates accepted or the agreement/refusal denominator')
        check([r['code'] for r in signal['reasons']] == ['capacity_full'], 'reserve cannot fabricate high-acceptance success or bypass minimum response sample')
        if leaving == 1:
            respond(e, pi[e_id], 'decline')
            denied(e, pi[e_id], 'reserve'); denied(e, pi[e_id], 'accept')
            after_decline = next(i for i in e.data('/workspace')['invitations'] if i['id'] == pi[e_id])
            check(after_decline['response'] == 'declined' and after_decline['allowedActions'] == [], 'an initial refusal cannot later enter the reserve queue')
        next_id, next_client = expected_queue[0]
        respond(a, pi[a_id], 'withdraw')
        accepted = test_db("SELECT user_id FROM invitations WHERE request_id=? AND response='accepted'", [order['id']])
        check(accepted == [{'user_id': next_id}], 'first remaining reserve is promoted after first/middle withdrawal, preserving original FIFO')

    roomy, ri = event('Capacity increase drains queue')
    respond(a, ri[a_id], 'accept')
    for uid, client in users[1:4]: respond(client, ri[uid], 'reserve')
    increased = teacher.data('/requests/' + roomy['id'], 'PATCH', {'limit': 2})
    check(increased['participantCount'] == 2 and increased['reservedCount'] == 2, 'increasing limit atomically promotes the next FIFO person')
    unlimited = teacher.data('/requests/' + roomy['id'], 'PATCH', {'limit': None})
    check(unlimited['participantCount'] == 4 and unlimited['reservedCount'] == 0, 'removing limit promotes all valid reserve users')
    teacher.error('/requests/' + roomy['id'], 'PATCH', {'limit': 3}, 422, 'VALIDATION_ERROR')
    check(respond(e, ri[e_id], 'reserve')['response'] == 'accepted', 'explicit reserve may immediately accept when a slot opened before submission')
    teacher.data('/requests/' + roomy['id'], 'PATCH', {'limit': 5})
    notices = full_notices(roomy['id'])
    for _ in range(2):
        teacher.data('/requests/' + roomy['id'], 'PATCH', {'limit': 6})
        teacher.data('/requests/' + roomy['id'], 'PATCH', {'limit': 5})
    check(full_notices(roomy['id']) == notices, 'author limit oscillations cannot replay full broadcasts')

    tied, ti = event('FIFO deterministic timestamp tie')
    respond(a, ti[a_id], 'accept'); respond(b, ti[b_id], 'reserve'); respond(c, ti[c_id], 'reserve')
    test_db("UPDATE invitations SET reserved_at = '2030-01-01 00:00:00.000001' WHERE request_id = ? AND response = 'reserved'", [tied['id']])
    respond(a, ti[a_id], 'withdraw')
    actual = test_db("SELECT id FROM invitations WHERE request_id = ? AND response = 'accepted'", [tied['id']])[0]['id']
    check(actual == min(ti[b_id], ti[c_id]), 'same-time queue entries use invitation id as deterministic FIFO tie-break')

    race, qi = event('Concurrent vacancy and reserve')
    respond(a, qi[a_id], 'accept'); respond(b, qi[b_id], 'reserve')
    with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
        tasks = [pool.submit(a.call, '/invitations/' + qi[a_id] + '/response', 'POST', {'action': 'withdraw'}), pool.submit(c.call, '/invitations/' + qi[c_id] + '/response', 'POST', {'action': 'reserve'})]
        outcomes = [f.result()[0] for f in tasks]
    check(outcomes == [200, 200], 'concurrent withdrawal and reserve both complete under one command mutex')
    current = {r['user_id']: r['response'] for r in test_db('SELECT user_id, response FROM invitations WHERE request_id = ?', [race['id']])}
    check(current[b_id] == 'accepted' and current[c_id] == 'reserved', 'concurrent commands preserve FIFO and hard capacity')

    last, li = event('Concurrent last seat')
    with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
        tasks = [pool.submit(client.call, '/invitations/' + li[uid] + '/response', 'POST', {'action': 'accept'}) for uid, client in users[:2]]
        outcomes = [f.result()[0] for f in tasks]
    check(sorted(outcomes) == [200, 409], 'two concurrent accepts still cannot overbook')

    for close in ['cancel', 'complete']:
        closed, ci = event('Closed reserve ' + close)
        respond(a, ci[a_id], 'accept'); respond(b, ci[b_id], 'reserve')
        teacher.data('/requests/' + closed['id'] + '/' + close, 'POST', {})
        for action in ['reserve', 'accept', 'withdraw']: denied(b, ci[b_id], action)
        denied(a, ci[a_id], 'withdraw')
        check(test_db('SELECT response FROM invitations WHERE id = ?', [ci[b_id]])[0]['response'] == 'reserved', 'closed queue is preserved as history without promotion')

    expired, xi = event('Expired reserve')
    respond(a, xi[a_id], 'accept'); respond(b, xi[b_id], 'reserve')
    test_db("UPDATE requests SET starts_at='2020-01-01 10:00:00', ends_at='2020-01-01 12:00:00' WHERE id=?", [expired['id']])
    for uid, client, action in [(a_id, a, 'withdraw'), (b_id, b, 'withdraw'), (c_id, c, 'reserve')]: denied(client, xi[uid], action, 'EVENT_ENDED')

    invalid, ii = event('Skip ineligible queue front')
    respond(a, ii[a_id], 'accept'); respond(b, ii[b_id], 'reserve'); respond(c, ii[c_id], 'reserve')
    test_db('UPDATE users SET active=0 WHERE id=?', [b_id])
    respond(a, ii[a_id], 'withdraw')
    current = {r['user_id']: r['response'] for r in test_db('SELECT user_id,response FROM invitations WHERE request_id=?', [invalid['id']])}
    check(current[b_id] == 'declined' and current[c_id] == 'accepted', 'inactive queue front is skipped terminally without blocking the next valid candidate')
    test_db('UPDATE users SET active=1 WHERE id=?', [b_id])

    queue, vi = event('Reserve conflict')
    respond(a, vi[a_id], 'accept'); respond(c, vi[c_id], 'reserve')
    other, oi = event('Other accepted event', limit=2, same_time=queue['startsAt'].replace('Z', '+00:00'))
    respond(c, oi[c_id], 'accept')
    check(test_db('SELECT response FROM invitations WHERE id=?', [vi[c_id]])[0]['response'] == 'declined', 'accepting an overlapping event terminally removes the conflicting reserve')
    denied(c, vi[c_id], 'reserve'); denied(c, vi[c_id], 'accept')
    respond(a, vi[a_id], 'withdraw')
    check(teacher.data('/requests/' + queue['id'])['request']['participantCount'] == 0, 'conflicting reserve cannot be promoted into an overlap')

    guarded, gi = event('Promotion rechecks current conflict')
    respond(a, gi[a_id], 'accept'); respond(b, gi[b_id], 'reserve'); respond(c, gi[c_id], 'reserve')
    external, ei = event('Existing conflict fixture', limit=2, same_time=guarded['startsAt'])
    # Simulate a conflicting commitment restored/imported while the queue waited.
    # This intentionally bypasses the ordinary accept cleanup to exercise the
    # independent promotion guard, inside this isolated *_test database only.
    test_db("UPDATE invitations SET response='accepted' WHERE id=?", [ei[b_id]])
    respond(a, gi[a_id], 'withdraw')
    states = {r['user_id']: r['response'] for r in test_db('SELECT user_id,response FROM invitations WHERE request_id=?', [guarded['id']])}
    check(states[b_id] == 'declined' and states[c_id] == 'accepted', 'promotion rechecks conflicts at the head and advances to the next eligible reserve')

    before = test_db('SELECT id,response,reserved_at FROM invitations ORDER BY id')
    test_db("DELETE FROM schema_migrations WHERE version='010_reservation_queue.sql'")
    php('scripts/migrate.php')
    check(test_db('SELECT id,response,reserved_at FROM invitations ORDER BY id') == before, 'repeatable additive reserve migration preserves every existing invitation and queue timestamp')


def start_cutoff_tests():
    """At now>=starts_at no join, reserve, withdrawal or automatic promotion."""
    teacher, admin = Client('teacher'), Client('admin')
    newcomer = admin.data('/admin/users', 'POST', {'name': 'Start boundary', 'email': 'start-boundary@example.test', 'roles': ['student'], 'groupId': 'g1'}, expected=201)
    fixture('activate-user', newcomer['id'])
    people = [('student', Client('student')), ('student2', Client('student2')), (newcomer['id'], Client(email='start-boundary@example.test'))]
    (a_id, a), (b_id, b), (c_id, c) = people
    serial = 0

    def event(label, limit=1):
        nonlocal serial
        serial += 1
        body = {'title': label, 'description': 'Проверка момента начала мероприятия.', 'type': 'help', 'location': 'Тест', 'audience': 'selected', 'groupIds': ['g1'], 'limit': limit, 'startsAt': f'2036-08-{serial:02d}T10:00:00+11:00', 'endsAt': f'2036-08-{serial:02d}T12:00:00+11:00'}
        item = teacher.data('/requests', 'POST', body, expected=201)
        approval = teacher.data('/requests/' + item['id'])['approvals'][0]['id']
        teacher.data('/group-approvals/' + approval + '/decision', 'POST', {'decision': 'approved'})
        invitations = {uid: next(i['id'] for i in client.data('/workspace')['invitations'] if i['requestId'] == item['id']) for uid, client in people}
        return item, invitations

    def respond(client, invitation, action):
        return client.data('/invitations/' + invitation + '/response', 'POST', {'action': action})

    for offset in [0, -1]:
        item, inv = event('Freeze at start ' + str(offset))
        respond(a, inv[a_id], 'accept'); respond(b, inv[b_id], 'reserve')
        test_db('UPDATE requests SET starts_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL ? SECOND), ends_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 2 HOUR) WHERE id=?', [offset, item['id']])
        timing = test_db('SELECT starts_at<=UTC_TIMESTAMP() AS started, ends_at>UTC_TIMESTAMP() AS unfinished, lifecycle FROM requests WHERE id=?', [item['id']])[0]
        check(int(timing['started']) == 1 and int(timing['unfinished']) == 1 and timing['lifecycle'] == 'active', 'boundary fixture is started but active and unfinished')
        before = test_db('SELECT id,response,reserved_at FROM invitations WHERE request_id=? ORDER BY id', [item['id']])
        notices = test_db('SELECT id FROM notifications WHERE request_id=? ORDER BY id', [item['id']])
        for uid, client, action in [(a_id, a, 'withdraw'), (b_id, b, 'withdraw'), (c_id, c, 'accept'), (c_id, c, 'reserve')]:
            client.error('/invitations/' + inv[uid] + '/response', 'POST', {'action': action}, 409, 'EVENT_STARTED')
        for uid, client in people[:2]:
            current = next(i for i in client.data('/workspace')['invitations'] if i['id'] == inv[uid])
            check(current['allowedActions'] == [], 'accepted and reserved participants have no withdrawal action at or after start')
        current = next(i for i in c.data('/workspace')['invitations'] if i['id'] == inv[c_id])
        check(current['allowedActions'] == ['decline'], 'started pending invitation offers only a non-participation refusal')
        check(test_db('SELECT id,response,reserved_at FROM invitations WHERE request_id=? ORDER BY id', [item['id']]) == before, 'rejected started commands preserve every participation and queue timestamp')
        check(test_db('SELECT id FROM notifications WHERE request_id=? ORDER BY id', [item['id']]) == notices, 'rejected started commands do not emit domain notifications')
        for new_limit in [2, None]:
            updated = teacher.data('/requests/' + item['id'], 'PATCH', {'limit': new_limit})
            check(updated['participantCount'] == 1 and updated['reservedCount'] == 1, 'capacity changes cannot promote reserve after start')
        check(respond(c, inv[c_id], 'decline')['response'] == 'declined', 'pending decline remains possible during an unfinished event')

    future, fi = event('Before start participation stays available')
    respond(a, fi[a_id], 'accept'); respond(b, fi[b_id], 'reserve')
    test_db('UPDATE requests SET starts_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 60 SECOND), ends_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 2 HOUR) WHERE id=?', [future['id']])
    check(next(i for i in a.data('/workspace')['invitations'] if i['id'] == fi[a_id])['allowedActions'] == ['withdraw'], 'withdraw remains offered strictly before start')
    check(respond(a, fi[a_id], 'withdraw')['response'] == 'withdrawn', 'accepted withdrawal succeeds before start')
    promoted = next(i for i in b.data('/workspace')['invitations'] if i['id'] == fi[b_id])
    check(promoted['response'] == 'accepted', 'automatic FIFO promotion still works before start')
    respond(b, fi[b_id], 'withdraw')
    # Earlier fixtures still occupy another overlapping started event for a/b,
    # while this newcomer has only declined those invitations.
    check(respond(c, fi[c_id], 'accept')['response'] == 'accepted', 'new acceptance remains possible before start')
    check(respond(c, fi[c_id], 'withdraw')['response'] == 'withdrawn', 'new participant can still withdraw before start')

    expired, ei = event('End guard remains distinct')
    respond(a, ei[a_id], 'accept'); respond(b, ei[b_id], 'reserve')
    test_db('UPDATE requests SET starts_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 2 HOUR), ends_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE id=?', [expired['id']])
    for uid, client, action in [(a_id, a, 'withdraw'), (b_id, b, 'withdraw'), (c_id, c, 'reserve'), (c_id, c, 'decline')]:
        client.error('/invitations/' + ei[uid] + '/response', 'POST', {'action': action}, 409, 'EVENT_ENDED')


def schedule_http_tests():
    admin, teacher, student = [Client(u) for u in ['admin', 'teacher', 'student']]
    root = '/admin/schedules'
    student.error(root + '/settings', 'GET', None, 403, 'FORBIDDEN')
    teacher.error(root, 'GET', None, 403, 'FORBIDDEN')
    initial = admin.data(root)
    check(initial['counts']['missing'] == 1, 'schedule overview identifies missing groups')
    check(not admin.data(root + '/groups/g1')['exists'], 'missing calendar has explicit empty state')
    settings = {'revision': 0, 'timezone': 'Asia/Magadan', 'weekMode': 'alternating', 'anchorDate': '2026-08-31', 'anchorType': 'numerator', 'bells': [{'period': 1, 'start': '08:30', 'end': '10:00'}]}
    admin.error(root + '/settings', 'PATCH', settings, 403, 'CSRF_FAILED', csrf=False)
    settings = admin.data(root + '/settings', 'PATCH', settings)
    check(settings['revision'] == 1, 'settings writes use revisions')
    admin.error(root + '/settings', 'PATCH', dict(settings, revision=0), 409, 'SCHEDULE_CHANGED')
    days = [{'weekday': n, 'known': True, 'dayOff': {'numerator': False, 'denominator': False}, 'lessons': []} for n in range(1, 8)]
    days[0]['lessons'] = [{'period': 1, 'split': True, 'numerator': 'Числитель', 'denominator': None}]
    doc = {'revision': 0, 'status': 'published', 'validFrom': '2026-12-01', 'validTo': '2026-12-31', 'days': days, 'datedLessons': [], 'reviewNotes': [], 'reviewConfirmed': False}
    calendar = admin.data(root + '/groups/g1', 'PATCH', doc)
    check(calendar['revision'] == 1 and calendar['exists'], 'group schedule saved via HTTP')
    admin.error(root + '/groups/g1', 'PATCH', doc, 409, 'SCHEDULE_CHANGED')
    admin.error(root + '/settings', 'PATCH', dict(settings, weekMode='single', anchorDate=None, anchorType=None), 409, 'SCHEDULE_SETTINGS_CONFLICT')
    preview_input = {'document': {'schemaVersion': '1.0', 'groups': [dict(doc, groupName='Новая тестовая группа')]}, 'missingGroups': 'error'}
    preview = admin.data(root + '/import/preview', 'POST', preview_input)
    check(not preview['canApply'] and preview['summary']['errors'] > 0, 'missing groups are reported before writes')
    preview_input['missingGroups'] = 'createDrafts'
    before = test_db('SELECT COUNT(*) AS n FROM idempotency_results')[0]['n']
    preview = admin.data(root + '/import/preview', 'POST', preview_input)
    check(preview['canApply'] and preview['items'][0]['action'] == 'createDraft', 'explicit draft creation is previewed')
    check(test_db('SELECT COUNT(*) AS n FROM idempotency_results')[0]['n'] == before, 'read-only preview does not create command cache records')
    applied = admin.data(root + '/import/apply', 'POST', dict(preview_input, previewToken=preview['previewToken']))
    created_id = applied['items'][0]['groupId']
    check(next(g for g in admin.data('/workspace')['groups'] if g['id'] == created_id)['status'] == 'draft', 'import cannot fabricate leader or active group')
    export = admin.data(root + '/export')
    check(export['schemaVersion'] == '1.0' and len(export['groups']) == 2, 'canonical export includes both schedules')
    selection = teacher.data('/requests/availability', 'POST', {'startsAt': '2026-12-07T08:30:00+11:00', 'endsAt': '2026-12-07T09:00:00+11:00'})
    check(selection['groups'][0]['status'] == 'busy' and not selection['eligibleGroupIds'], 'HTTP free preview uses numerator calendar')
    student.error('/requests/availability', 'POST', {'startsAt': '2026-12-07T08:30:00+11:00', 'endsAt': '2026-12-07T09:00:00+11:00'}, 403, 'FORBIDDEN')
    quota = admin.data('/admin/notifications/quota')
    check(quota['limit'] == 300 and quota['windowHours'] == 24 and quota['used'] == 0, 'admin sees rolling mail quota without credentials')
    check(not any(k in quota for k in ['username', 'password', 'fromAddress']), 'quota response excludes credentials and recipient data')
    queue_path = '/admin/notifications/email-queue'
    student.error(queue_path, 'GET', None, 403, 'FORBIDDEN')
    empty = admin.data(queue_path)
    check(empty['pagination']['total'] == 0, 'queue empty state is explicit')
    nid, oid = uuid.uuid4().hex, uuid.uuid4().hex
    test_db('INSERT INTO notifications (id,user_id,title,text,event_key) VALUES (?,?,?,?,?)', [nid,'student','Queue test','Safe local test','queue-http-'+nid])
    test_db('INSERT INTO email_outbox (id,event_key,user_id,notification_id,recipient_email) VALUES (?,?,?,?,?)', [oid,'email-'+nid,'student',nid,'student@example.test'])
    item = admin.data(queue_path + '/' + oid)
    check(item['allowedActions'] == ['reschedule','cancel'], 'pending queue item has bounded editing actions')
    when = (datetime.now(timezone.utc) + timedelta(hours=2)).isoformat(timespec='milliseconds').replace('+00:00','Z')
    moved = admin.data(queue_path + '/' + oid, 'PATCH', {'action':'reschedule','deliverAfter':when,'expectedVersion':item['version']})['item']
    check(moved['version'] != item['version'], 'rescheduling changes version')
    admin.error(queue_path + '/' + oid, 'PATCH', {'action':'cancel','expectedVersion':item['version']}, 409, 'STATE_CHANGED')
    cancelled = admin.data(queue_path + '/' + oid, 'PATCH', {'action':'cancel','expectedVersion':moved['version']})['item']
    check(cancelled['state'] == 'cancelled' and cancelled['allowedActions'] == [], 'cancel is terminal and cannot replay old event')
    check(admin.data('/admin/notifications/quota')['used'] == 0, 'editing queue does not spend or clear SMTP quota')


def groups_visibility_tests():
    """Drafts are visible to authors as a catalog, never as request recipients."""
    admin, teacher, student, outsider = [Client(u) for u in ['admin', 'teacher', 'student', 'outsider']]
    draft = admin.data('/admin/groups', 'POST', {'name': 'Draft catalog group', 'faculty': 'Test faculty', 'curatorId': None, 'leaderId': None}, expected=201)
    for client in [admin, teacher]:
        catalog = client.data('/workspace')['groups']
        item = next(g for g in catalog if g['id'] == draft['id'])
        check(item['status'] == 'draft' and item['leaderId'] is None, 'admin and teacher see the actual draft state')
        check(set(item) == {'id', 'name', 'faculty', 'curatorId', 'leaderId', 'status'}, 'draft catalog exposes only existing safe group reference fields')
    check([g['id'] for g in student.data('/workspace')['groups']] == ['g1'], 'student sees own active group without unrelated drafts')
    check(outsider.data('/workspace')['groups'] == [], 'unrelated student sees neither the active group nor drafts')
    test_db("DELETE FROM user_roles WHERE user_id='teacher' AND role='teacher'")
    try:
        check([g['id'] for g in teacher.data('/workspace')['groups']] == ['g1'], 'curator without teacher role keeps the active related-group scope')
    finally:
        test_db("INSERT INTO user_roles(user_id,role) VALUES ('teacher','teacher')")

    source = {'title': 'Draft recipient guard', 'description': 'Isolated catalog visibility regression.', 'location': 'Test room', 'type': 'event', 'audience': 'selected', 'groupIds': [draft['id']], 'startsAt': future_time(0, '10'), 'endsAt': future_time(0, '12'), 'limit': 2}
    before = test_db('SELECT COUNT(*) AS n FROM requests')[0]['n']
    for client in [teacher, admin]:
        client.error('/requests', 'POST', source, 422, 'VALIDATION_ERROR')
    check(test_db('SELECT COUNT(*) AS n FROM requests')[0]['n'] == before, 'selected draft rejection does not create a request')
    for client in [teacher, admin]:
        item = client.data('/requests', 'POST', dict(source, audience='all'), expected=201)
        check(item['groupIds'] == ['g1'], 'all audience includes only the active group for both author roles')

    settings = {'revision': 0, 'timezone': 'Asia/Magadan', 'weekMode': 'single', 'anchorDate': None, 'anchorType': None, 'bells': [{'period': 1, 'start': '08:30', 'end': '10:00'}]}
    admin.data('/admin/schedules/settings', 'PATCH', settings)
    days = [{'weekday': n, 'known': True, 'dayOff': {'numerator': False, 'denominator': False}, 'lessons': []} for n in range(1, 8)]
    calendar = {'revision': 0, 'status': 'published', 'validFrom': (future_day - timedelta(days=1)).isoformat(), 'validTo': (future_day + timedelta(days=31)).isoformat(), 'days': days, 'datedLessons': [], 'reviewNotes': [], 'reviewConfirmed': False}
    admin.data('/admin/schedules/groups/' + draft['id'], 'PATCH', calendar)
    interval = {key: source[key] for key in ['startsAt', 'endsAt']}
    selection = teacher.data('/requests/availability', 'POST', interval)
    check([g['groupId'] for g in selection['groups']] == ['g1'] and not selection['hasKnownSchedule'], 'published draft calendar cannot make active-group availability known')
    teacher.error('/requests', 'POST', dict(source, audience='free'), 503, 'SCHEDULE_UNAVAILABLE')
    admin.data('/admin/schedules/groups/g1', 'PATCH', calendar)
    selection = teacher.data('/requests/availability', 'POST', interval)
    check(selection['eligibleGroupIds'] == ['g1'] and [g['groupId'] for g in selection['groups']] == ['g1'], 'free preview excludes drafts even with a published free calendar')
    for client in [teacher, admin]:
        item = client.data('/requests', 'POST', dict(source, audience='free'), expected=201)
        check(item['groupIds'] == ['g1'], 'free audience ignores caller-supplied draft group IDs')
    check(test_db('SELECT COUNT(*) AS n FROM group_approvals WHERE group_id=?', [draft['id']])[0]['n'] == 0, 'no selection mode creates a draft approval')


def profiles_http_tests():
    """Completed-only reporting through the real router, session and read-only APIs."""
    settings = json.loads(Path(config_path).read_text())
    check(not settings.get('mail', {}).get('enabled') and not settings.get('max', {}).get('enabled'), 'profile HTTP smoke requires disabled external transports')
    anonymous = Client()
    root = '/admin/analytics/profiles'
    anonymous.error(root, 'GET', None, 401, 'UNAUTHORIZED')
    admin, teacher, student, student2 = [Client(user) for user in ['admin', 'teacher', 'student', 'student2']]
    for reader in [teacher, student, student2]:
        reader.error(root, 'GET', None, 403, 'FORBIDDEN')
        reader.error(root + '/students/student', 'GET', None, 403, 'FORBIDDEN')
        reader.error(root + '/groups/g1', 'GET', None, 403, 'FORBIDDEN')
    empty = admin.data(root + '?kind=students')
    check(empty['pagination']['total'] == 3 and all(item['summary']['total'] == 0 for item in empty['items']), 'current student profiles exist with zero completed counters')
    check(empty['scope']['lifecycle'] == 'completed' and not empty['scope']['attendanceConfirmed'], 'HTTP scope distinguishes answers from attendance')
    initial = admin.data(root + '/students/student')
    check(initial['events'] == [] and initial['summary']['reserved'] == 0, 'empty profile has an empty history and explicit reserve counter')
    group = admin.data(root + '/groups/g1')
    check(group['summary']['decisions'] == {'total': 0, 'approved': 0, 'rejected': 0, 'pending': 0} and group['summary']['students']['total'] == 0, 'empty group separates decisions from student answers')
    admin.error(root + '?kind=unknown', 'GET', None, 422, 'VALIDATION_ERROR')
    admin.error(root + '?perPage=101', 'GET', None, 422, 'VALIDATION_ERROR')
    admin.error(root + '/students/student?kind=groups', 'GET', None, 422, 'VALIDATION_ERROR')
    admin.error(root + '/students/missing', 'GET', None, 404, 'NOT_FOUND')
    admin.error(root + '/groups/missing', 'GET', None, 404, 'NOT_FOUND')

    def create(label, day):
        request = teacher.data('/requests', 'POST', {'title': 'Profile HTTP ' + label, 'description': 'Изолированный сценарий профилей.', 'location': 'Тестовая аудитория', 'type': 'event', 'audience': 'selected', 'groupIds': ['g1'], 'startsAt': future_time(day, '10'), 'endsAt': future_time(day, '12'), 'limit': 2}, expected=201)
        approval = next(row['id'] for row in teacher.data('/workspace')['approvals'] if row['requestId'] == request['id'])
        return request, approval

    def approve(request, approval):
        teacher.data('/group-approvals/' + approval + '/decision', 'POST', {'decision': 'approved'})
        return {uid: next(row['id'] for row in client.data('/workspace')['invitations'] if row['requestId'] == request['id']) for uid, client in [('student', student), ('student2', student2)]}

    def reply(client, invitation, action):
        return client.data('/invitations/' + invitation + '/response', 'POST', {'action': action})

    accepted, approval = create('accepted and pending', 10)
    invites = approve(accepted, approval)
    reply(student, invites['student'], 'accept')
    check(admin.data(root + '/students/student')['summary']['total'] == 0, 'active accepted event is excluded before completion')
    teacher.data('/requests/' + accepted['id'] + '/complete', 'POST', {})
    profile = admin.data(root + '/students/student')
    check(profile['summary']['total'] == 1 and profile['summary']['accepted'] == 1, 'completed accepted answer appears in student profile')
    pending = admin.data(root + '/students/student2')
    check(pending['summary']['pending'] == 1 and pending['summary']['accepted'] == 0, 'no answer remains pending in a completed event')
    report = admin.data('/admin/analytics/requests/' + profile['events'][0]['requestId'])
    check(report['request']['id'] == accepted['id'] and report['request']['lifecycle'] == 'completed', 'profile history request link resolves to the admin report')

    declined, approval = create('declined and pending', 11)
    invites = approve(declined, approval)
    reply(student, invites['student'], 'decline')
    teacher.data('/requests/' + declined['id'] + '/complete', 'POST', {})
    profile = admin.data(root + '/students/student')
    check(profile['summary'] == {'total': 2, 'accepted': 1, 'declined': 1, 'declinedOnly': 1, 'withdrawn': 0, 'pending': 0, 'reserved': 0}, 'completed explicit refusal and accepted response stay distinct')

    cancelled, approval = create('cancelled after answers', 12)
    invites = approve(cancelled, approval)
    reply(student, invites['student'], 'decline')
    reply(student2, invites['student2'], 'accept')
    teacher.data('/requests/' + cancelled['id'] + '/cancel', 'POST', {})
    profile = admin.data(root + '/students/student')
    check(profile['summary']['total'] == 2 and profile['summary']['declined'] == 1 and cancelled['id'] not in [event['requestId'] for event in profile['events']], 'cancelled event is excluded even after a saved refusal')
    check(admin.data(root + '/students/student2')['summary']['accepted'] == 0, 'cancelled acceptance does not increase accepted count')

    active, approval = create('still active', 13)
    invites = approve(active, approval)
    reply(student, invites['student'], 'decline')
    check(admin.data(root + '/students/student')['summary']['declined'] == 1, 'active refusal is excluded until event completion')

    unanswered, approval = create('unanswered representative', 14)
    teacher.data('/requests/' + unanswered['id'] + '/complete', 'POST', {})
    rejected, approval = create('rejected representative', 15)
    teacher.data('/group-approvals/' + approval + '/decision', 'POST', {'decision': 'rejected'})
    teacher.data('/requests/' + rejected['id'] + '/complete', 'POST', {})
    group = admin.data(root + '/groups/g1')
    check(group['summary']['decisions'] == {'total': 4, 'approved': 2, 'rejected': 1, 'pending': 1}, 'group decisions include rejected and unanswered completed approvals exactly once')
    check(group['summary']['students'] == {'total': 4, 'accepted': 1, 'declined': 1, 'declinedOnly': 1, 'withdrawn': 0, 'pending': 2, 'reserved': 0}, 'group student counts are not multiplied by decisions and exclude active/cancelled')
    check({event['requestId'] for event in group['events']} == {accepted['id'], declined['id'], unanswered['id'], rejected['id']}, 'group history contains only the completed request set')
    pages = admin.data(root + '/groups/g1?perPage=2&page=2')
    check(len(pages['events']) == 2 and pages['pagination'] == {'page': 2, 'perPage': 2, 'total': 4, 'pages': 2}, 'group detail HTTP pagination works')
    directory = admin.data(root + '?kind=students&perPage=1&page=2')
    check(len(directory['items']) == 1 and directory['pagination']['total'] == 3, 'student directory HTTP pagination works')
    check(all(not any(key in item for key in ['email', 'password', 'password_hash', 'csrfToken']) for item in directory['items']), 'profile directory does not disclose credentials or unnecessary contact data')
    test_db("INSERT INTO study_groups(id,name,status) VALUES ('profile-http-moved','Moved profile group','draft')")
    test_db("UPDATE group_memberships SET group_id='profile-http-moved' WHERE user_id='student'")
    profile = admin.data(root + '/students/student')
    check(profile['student']['currentGroup']['id'] == 'profile-http-moved' and all(event['group']['id'] == 'g1' for event in profile['events']), 'HTTP profile preserves historical group after membership change')
    before = test_db('SELECT COUNT(*) AS n FROM notifications')[0]['n']
    admin.data(root + '/students/student'); admin.data(root + '/groups/g1'); admin.data(root + '?kind=groups&search=Moved')
    check(test_db('SELECT COUNT(*) AS n FROM notifications')[0]['n'] == before, 'profile browsing creates no notification events')


with tempfile.TemporaryDirectory(prefix='pokemon-http-') as sessions, tempfile.TemporaryFile() as log:
    env = dict(os.environ, PHP_CLI_SERVER_WORKERS='4')
    process = subprocess.Popen(PHP + ['-d', f'session.save_path={sessions}', '-S', f'127.0.0.1:{port}', '-t', 'public', 'scripts/serve.php'], env=env, stdout=log, stderr=log, start_new_session=True)
    try:
        for _ in range(100):
            try:
                urllib.request.urlopen(BASE, timeout=.2).close()
                break
            except (OSError, urllib.error.URLError):
                time.sleep(.05)
        else:
            raise RuntimeError('PHP server did not start')

        if '--access-only' in sys.argv:
            account_access_tests(Client('admin'), Client('teacher'), Client('student'))
            print(f'PASS: {checks} account access HTTP/database checks')
            raise SystemExit(0)
        if '--groups-visibility-only' in sys.argv:
            groups_visibility_tests()
            print(f'PASS: {checks} group catalog visibility HTTP/database checks')
            raise SystemExit(0)
        if '--profiles-only' in sys.argv:
            profiles_http_tests()
            print(f'PASS: {checks} participation profile HTTP/database checks')
            raise SystemExit(0)
        if '--schedule-only' in sys.argv:
            schedule_http_tests()
            print(f'PASS: {checks} schedule HTTP/database checks')
            raise SystemExit(0)
        if '--start-only' in sys.argv:
            start_cutoff_tests()
            print(f'PASS: {checks} start-cutoff HTTP/database checks')
            raise SystemExit(0)
        if '--reserve-only' in sys.argv:
            reservation_tests()
            print(f'PASS: {checks} reservation HTTP/database checks')
            raise SystemExit(0)
        terminal_response_tests()
        if '--terminal-only' in sys.argv:
            print(f'PASS: {checks} terminal invitation HTTP/database checks')
            raise SystemExit(0)
        fixture('prepare')
        reservation_tests()
        fixture('prepare')
        start_cutoff_tests()
        fixture('prepare')

        # Успех не расходует общий лимит NAT, неудачи продолжают учитываться.
        for _ in range(25):
            Client('teacher')
        limits = login_limits()
        check(limits[login_bucket('ip', '127.0.0.1')] == 0 and limits[login_bucket('email', 'teacher@example.test')] == 0, 'more than twenty successful logins do not consume failure limits')
        concurrent_clients = [Client() for _ in range(16)]
        def mixed_login(item):
            index, client = item
            return client.call('/auth/login', 'POST', {'email': 'teacher@example.test', 'password': 'test-only-password' if index % 2 == 0 else 'bad'})
        with concurrent.futures.ThreadPoolExecutor(max_workers=8) as pool:
            outcomes = list(pool.map(mixed_login, enumerate(concurrent_clients)))
        check(sorted(status for status, _ in outcomes) == [200] * 8 + [401] * 8, f'parallel successful and failed logins reserve attempts safely: {[(status, payload.get("error", {}).get("code")) for status, payload in outcomes]}')
        limits = login_limits()
        check(limits[login_bucket('ip', '127.0.0.1')] == 8 and limits[login_bucket('email', 'teacher@example.test')] == 8, 'successful concurrent logins release only their own reservations')

        login_limits(reset=True)
        for index in range(19):
            Client().error('/auth/login', 'POST', {'email': f'unknown{index}@example.test', 'password': 'bad'}, 401, 'INVALID_CREDENTIALS')
        Client('teacher')
        check(login_limits()[login_bucket('ip', '127.0.0.1')] == 19, 'one known account cannot reset failures accumulated under other emails')
        Client().error('/auth/login', 'POST', {'email': 'last-unknown@example.test', 'password': 'bad'}, 401, 'INVALID_CREDENTIALS')
        Client().error('/auth/login', 'POST', {'email': 'another-email@example.test', 'password': 'bad'}, 429, 'TOO_MANY_ATTEMPTS')
        Client().error('/auth/login', 'POST', {'email': 'teacher@example.test', 'password': 'test-only-password'}, 429, 'TOO_MANY_ATTEMPTS')
        check(login_limits()[login_bucket('ip', '127.0.0.1')] == 20, 'twenty failures block further verification even with another email or a valid account')

        login_limits(reset=True)
        for index in range(1, 21):
            Client(source_ip=f'127.10.0.{index}').error('/auth/login', 'POST', {'email': 'teacher@example.test', 'password': 'bad'}, 401, 'INVALID_CREDENTIALS')
        Client(source_ip='127.10.0.21').error('/auth/login', 'POST', {'email': 'teacher@example.test', 'password': 'test-only-password'}, 429, 'TOO_MANY_ATTEMPTS')
        Client('admin', source_ip='127.10.0.21')
        limits = login_limits()
        check(limits[login_bucket('email', 'teacher@example.test')] == 20 and limits[login_bucket('ip', '127.10.0.21')] == 0, 'changing IP cannot bypass the email limit or leave a reservation after rejection')

        login_limits(reset=True)
        concurrent_clients = [Client() for _ in range(24)]
        with concurrent.futures.ThreadPoolExecutor(max_workers=8) as pool:
            outcomes = list(pool.map(lambda client: client.call('/auth/login', 'POST', {'email': 'teacher@example.test', 'password': 'bad'}), concurrent_clients))
        check(sorted(status for status, _ in outcomes) == [401] * 20 + [429] * 4, 'concurrent failed logins cannot overshoot the twenty-attempt limit')
        limits = login_limits()
        check(limits[login_bucket('ip', '127.0.0.1')] == 20 and limits[login_bucket('email', 'teacher@example.test')] == 20, 'parallel failure counters retain exactly twenty failures')
        login_limits(reset=True)

        anonymous = Client()
        anonymous.error('/workspace', 'GET', None, 401, 'UNAUTHORIZED')
        anonymous.error('/auth/login', 'POST', {'email': 'teacher@example.test', 'password': 'bad'}, 401, 'INVALID_CREDENTIALS')
        anonymous.error('/auth/login', 'POST', {}, 403, 'CSRF_FAILED', csrf=False)
        pre_login_cookie=next(cookie.value for cookie in anonymous.jar if cookie.name=='pokemon_session')
        login_data=anonymous.data('/auth/login','POST',{'email':'teacher@example.test','password':'test-only-password'})
        check(next(cookie.value for cookie in anonymous.jar if cookie.name=='pokemon_session')!=pre_login_cookie, 'session id rotates on login')
        check(login_data['csrfToken']!=anonymous.csrf, 'csrf rotates on login')
        teacher, a, b, stranger, admin = [Client(u) for u in ['teacher', 'student', 'student2', 'outsider', 'admin']]
        notification_preference_tests(admin, a)
        ended_event_tests(teacher, a, b)
        check(teacher.data('/workspace')['viewer']['roles'] == ['curator', 'teacher'], 'roles')
        check(a.data('/workspace')['users'] == [], 'students do not receive user directory')
        check(len(admin.data('/workspace')['users']) == 5, 'admin directory')
        check(stranger.data('/workspace')['groups'] == [], 'group visibility')
        source = {'title': "Проверка ' сервера; SQL", 'description': 'Настоящая MariaDB', 'type': 'help', 'location': 'Библиотека', 'startsAt': future_time(0, '10'), 'endsAt': future_time(0, '12'), 'audience': 'selected', 'groupIds': ['g1'], 'limit': 1}
        a.error('/requests', 'POST', source, 403, 'FORBIDDEN')
        for limit in [0, -1, 1.5, '1', True]:
            teacher.error('/requests', 'POST', dict(source, limit=limit), 422, 'VALIDATION_ERROR')
        teacher.error('/requests', 'POST', dict(source, startsAt='2026-02-30T10:00:00+11:00'), 422, 'VALIDATION_ERROR')
        teacher.error('/requests', 'POST', dict(source, audience='free', demoSchedule=True), 503, 'SCHEDULE_UNAVAILABLE')
        teacher.error('/requests', 'POST', dict(source, groupIds=['missing']), 422, 'VALIDATION_ERROR')
        key = str(uuid.uuid4())
        event = teacher.data('/requests', 'POST', source, key, expected=201)
        repeat = teacher.data('/requests', 'POST', source, key, expected=201)
        check(event['id'] == repeat['id'], 'idempotent creation')
        check(len(teacher.data('/workspace')['requests'])==1, 'failed creates and retries leave no duplicate rows')
        teacher.error('/requests', 'POST', dict(source, title='Другой запрос'), 409, 'IDEMPOTENCY_CONFLICT', key=key)
        detail = teacher.data('/requests/' + event['id'])
        approval = detail['approvals'][0]['id']
        check(a.data('/workspace')['invitations'] == [], 'no invitation before approval')
        b.error('/group-approvals/' + approval + '/decision', 'POST', {'decision': 'approved'}, 404, 'NOT_FOUND')
        teacher.data('/group-approvals/' + approval + '/decision', 'POST', {'decision': 'approved'})
        ia = a.data('/workspace')['invitations'][0]['id']
        ib = b.data('/workspace')['invitations'][0]['id']
        stranger.error('/invitations/' + ia + '/response', 'POST', {'action': 'accept'}, 404, 'NOT_FOUND')
        stranger.error('/requests/' + event['id'], 'GET', None, 404, 'NOT_FOUND')
        with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
            pending = [pool.submit(client.call, '/invitations/' + invite + '/response', 'POST', {'action': 'accept'}) for client, invite in [(a, ia), (b, ib)]]
            results = [future.result() for future in pending]
        check(sorted(status for status, _ in results) == [200, 409], 'only one concurrent last-seat acceptance')
        check(next(payload for status, payload in results if status == 409)['error']['code'] == 'CAPACITY_FULL', 'capacity conflict')
        winner, loser = (a, b) if results[0][0] == 200 else (b, a)
        winner_id, loser_id = (ia, ib) if winner is a else (ib, ia)
        check(teacher.data('/requests/' + event['id'])['request']['participantCount'] == 1, 'capacity invariant')
        check(winner.data('/requests/' + event['id'])['responses'] == [], 'student cannot read other responses')
        winner.data('/invitations/' + winner_id + '/response', 'POST', {'action': 'accept'})
        winner.data('/invitations/' + winner_id + '/response', 'POST', {'action': 'withdraw'})
        check(teacher.data('/requests/' + event['id'])['request']['needsRefill'], 'withdrawal marks refill')
        loser.data('/invitations/' + loser_id + '/response', 'POST', {'action': 'accept'})
        # Два одновременных принятия одним студентом из независимых сессий.
        pair=[]
        for label in ['Параллельное A', 'Параллельное B']:
            parallel=teacher.data('/requests','POST',dict(source,title=label,startsAt=future_time(1, '10'),endsAt=future_time(1, '12'),limit=None),expected=201)
            approval_id=teacher.data('/requests/'+parallel['id'])['approvals'][0]['id']
            teacher.data('/group-approvals/'+approval_id+'/decision','POST',{'decision':'approved'})
            pair.append(next(i['id'] for i in a.data('/workspace')['invitations'] if i['requestId']==parallel['id']))
        second_session=Client('student')
        with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
            results2=list(pool.map(lambda args:args[0].call('/invitations/'+args[1]+'/response','POST',{'action':'accept'}),[(a,pair[0]),(second_session,pair[1])]))
        check(sorted(code for code,_ in results2)==[200,409], 'same student cannot accept overlapping events concurrently')
        current_invites=a.data('/workspace')['invitations']
        check(sorted(i['response'] for i in current_invites if i['id'] in pair)==['accepted','declined'], 'automatic refusal is plain declined')
        # Новый конфликт после уже принятого участия.
        event2 = teacher.data('/requests', 'POST', dict(source, title='Пересечение', limit=None), expected=201)
        approval2 = teacher.data('/requests/' + event2['id'])['approvals'][0]['id']
        teacher.data('/group-approvals/' + approval2 + '/decision', 'POST', {'decision': 'approved'})
        invitation2 = next(i for i in loser.data('/workspace')['invitations'] if i['requestId'] == event2['id'])
        loser.error('/invitations/' + invitation2['id'] + '/response', 'POST', {'action': 'accept'}, 409, 'TIME_CONFLICT')
        # Отказ куратора не выдаёт приглашения и не переходит старосте.
        event3 = teacher.data('/requests', 'POST', dict(source, title='Отказ группы'), expected=201)
        approval3 = teacher.data('/requests/' + event3['id'])['approvals'][0]['id']
        teacher.data('/group-approvals/' + approval3 + '/decision', 'POST', {'decision': 'rejected'})
        check(not any(i['requestId'] == event3['id'] for i in a.data('/workspace')['invitations']), 'rejected group has no invitations')
        # Принятие автоматически отклоняет другие ожидающие пересекающиеся приглашения.
        other_invite = next(i for i in winner.data('/workspace')['invitations'] if i['requestId'] == event2['id'])
        winner.data('/invitations/' + other_invite['id'] + '/response', 'POST', {'action': 'accept'})
        report = teacher.data('/requests/' + event['id'])
        for response in report['responses']:
            check(set(response) == {'id', 'userId', 'name', 'groupId', 'response', 'reservationPosition'}, 'private reasons excluded')
            check(response['response'] in ['pending', 'accepted', 'declined'], 'public response codes')
        # Редактирование использует разрешённые поля и возвращает свежий DTO.
        check(set(teacher.data('/requests/'+event['id'])['request']['allowedActions'])=={'edit','cancel','complete'}, 'author active actions')
        edited=teacher.data('/requests/'+event['id'],'PATCH',{'title':'  Изменено  ','description':'  Новое описание  ','location':'  Аудитория  ','limit':None})
        check((edited['title'],edited['description'],edited['location'],edited['limit'])==('Изменено','Новое описание','Аудитория',None), 'validated normalized values saved')
        partial=teacher.data('/requests/'+event['id'],'PATCH',{'title':source['title']})
        check(partial['description']=='Новое описание' and partial['limit'] is None, 'partial update preserves missing fields')
        for patch in [{'title':''},{'limit':0},{'lifecycle':'completed'},{'authorId':'admin'},{'surprise':1}]:
            teacher.error('/requests/'+event['id'],'PATCH',patch,422,'VALIDATION_ERROR')
        multi_status,multi_payload=teacher.call('/requests/'+event['id'],'PATCH',{'title':'','description':'','limit':0,'location':[]})
        check(multi_status==422 and set(multi_payload['error']['fields'])=={'title','description','limit','location'},'request form returns every invalid field together')
        admin.error('/requests/'+event['id'],'PATCH',{'title':'Чужая'},403,'FORBIDDEN')
        admin.error('/requests/'+event['id']+'/cancel','POST',{},403,'FORBIDDEN')
        teacher.error('/requests/missing','PATCH',{'title':'x'},404,'NOT_FOUND')
        roomy=teacher.data('/requests','POST',dict(source,title='Два участника',limit=2,startsAt=future_time(2, '10'),endsAt=future_time(2, '12')),expected=201)
        roomy_approval=teacher.data('/requests/'+roomy['id'])['approvals'][0]['id']
        teacher.data('/group-approvals/'+roomy_approval+'/decision','POST',{'decision':'approved'})
        roomy_invites=[]
        for client in [a,b]:
            invite=next(i for i in client.data('/workspace')['invitations'] if i['requestId']==roomy['id'])
            roomy_invites.append(invite['id'])
            client.data('/invitations/'+invite['id']+'/response','POST',{'action':'accept'})
        teacher.error('/requests/'+roomy['id'],'PATCH',{'title':'Не сохранять','limit':1},422,'VALIDATION_ERROR')
        unchanged=teacher.data('/requests/'+roomy['id'])['request']
        check(unchanged['title']=='Два участника' and unchanged['limit']==2 and unchanged['participantCount']==2,'invalid limit update rolls back every field')
        completed=teacher.data('/requests/'+roomy['id']+'/complete','POST',{})
        check(completed['lifecycle']=='completed' and completed['allowedActions']==[], 'explicit completion closes actions')
        check(len(teacher.data('/requests/'+roomy['id'])['responses'])==2,'completion preserves participant history')
        a.error('/invitations/'+roomy_invites[0]+'/response','POST',{'action':'withdraw'},409,'STATE_CHANGED')
        teacher.error('/requests/'+roomy['id'],'PATCH',{'title':'Закрытая'},409,'STATE_CHANGED')
        teacher.error('/requests/'+roomy['id']+'/cancel','POST',{},409,'STATE_CHANGED')
        cancel_event=teacher.data('/requests','POST',dict(source,title='Отмена',startsAt=future_time(3, '10'),endsAt=future_time(3, '12')),expected=201)
        cancel_approval=teacher.data('/requests/'+cancel_event['id'])['approvals'][0]['id']
        teacher.data('/group-approvals/'+cancel_approval+'/decision','POST',{'decision':'approved'})
        cancel_invite=next(i for i in a.data('/workspace')['invitations'] if i['requestId']==cancel_event['id'])['id']
        cancel_key=str(uuid.uuid4())
        cancelled=teacher.data('/requests/'+cancel_event['id']+'/cancel','POST',{},cancel_key)
        repeated_cancel=teacher.data('/requests/'+cancel_event['id']+'/cancel','POST',{},cancel_key)
        check(cancelled==repeated_cancel and cancelled['lifecycle']=='cancelled','lifecycle idempotency')
        a.error('/invitations/'+cancel_invite+'/response','POST',{'action':'accept'},409,'STATE_CHANGED')
        teacher.error('/requests/'+cancel_event['id']+'/cancel','POST',{},409,'STATE_CHANGED')
        admin_event=admin.data('/requests','POST',dict(source,title='Заявка администратора'),expected=201)
        check(admin_event['authorId']=='admin','administrator creates own requests')

        # Администрирование: проверки общих значений и итоговых ролей/назначений.
        user_source={'name':'Новый пользователь','email':'new@example.test','roles':['teacher'],'groupId':None}
        a.error('/admin/users','POST',user_source,403,'FORBIDDEN')
        for bad in [dict(user_source,email='not-email'),dict(user_source,roles=[]),dict(user_source,roles=['student','student']),dict(user_source,roles=['leader']),dict(user_source,roles=['student','teacher'],groupId='g1'),dict(user_source,roles=['student','curator'],groupId='g1'),dict(user_source,roles={'first':'teacher'}),dict(user_source,roles=[['teacher']]),dict(user_source,groupId='missing'),dict(user_source,roles=['student']),dict(user_source,id='injected')]:
            admin.error('/admin/users','POST',bad,422,'VALIDATION_ERROR')
        multi_status,multi_payload=admin.call('/admin/users','POST',{'name':'','email':'bad','roles':[],'groupId':123})
        check(multi_status==422 and set(multi_payload['error']['fields'])=={'name','email','roles','groupId'},'user form returns every invalid field together')
        created=admin.data('/admin/users','POST',user_source,expected=201)
        check(created['active'] is False and created['groupId'] is None and 'password_hash' not in created,'new account is inactive and response safe')
        check(any(u['id']==created['id'] and u['active'] is False for u in admin.data('/workspace')['users']),'admin sees inactive accounts')
        admin.error('/admin/users','POST',dict(user_source,email=' NEW@EXAMPLE.TEST '),422,'VALIDATION_ERROR')
        renamed=admin.data('/admin/users/'+created['id'],'PATCH',{'name':'  Новое имя  '})
        check(renamed['name']=='Новое имя' and renamed['email']=='new@example.test' and renamed['roles']==['teacher'],'partial user edit preserves missing values')
        admin.data('/admin/users/'+created['id'],'PATCH',{'email':'new@example.test'})
        admin.error('/admin/users/'+created['id'],'PATCH',{'name':'Не сохранять','email':'teacher@example.test'},422,'VALIDATION_ERROR')
        check(next(u for u in admin.data('/workspace')['users'] if u['id']==created['id'])['name']=='Новое имя','duplicate email rolls back whole user edit')
        admin.error('/admin/users/missing','PATCH',{'name':'x'},404,'NOT_FOUND')
        teacher.error('/admin/users/'+created['id'],'PATCH',{'name':'x'},403,'FORBIDDEN')
        member=admin.data('/admin/users','POST',dict(user_source,email='member@example.test',groupId='g1'),expected=201)
        member=admin.data('/admin/users/'+member['id'],'PATCH',{'groupId':None})
        check(member['groupId'] is None,'null removes membership row for nonstudent')
        admin.error('/admin/users/student','PATCH',{'groupId':None},422,'VALIDATION_ERROR')
        admin.error('/admin/users/student','PATCH',{'roles':['leader'],'name':'Не сохранять'},422,'VALIDATION_ERROR')
        check(next(u for u in admin.data('/workspace')['users'] if u['id']=='student')['name']=='student','invalid role combination changes nothing')
        admin.error('/admin/users/student2','PATCH',{'roles':['student']},422,'VALIDATION_ERROR')
        admin.error('/admin/users/student2','PATCH',{'roles':['teacher'],'groupId':None},422,'VALIDATION_ERROR')
        admin.error('/admin/users/teacher','PATCH',{'roles':['teacher']},422,'VALIDATION_ERROR')

        # Черновик решает цикл: группа -> студенты -> назначенный староста -> active.
        draft=admin.data('/admin/groups','POST',{'name':'Новая группа','faculty':'Факультет','curatorId':None,'leaderId':None},expected=201)
        check(draft['status']=='draft' and draft['leaderId'] is None,'new group starts as draft')
        check(any(g['id']==draft['id'] and g['status']=='draft' for g in teacher.data('/workspace')['groups']),'teacher sees draft catalog state without permission to select it')
        teacher.error('/requests','POST',dict(source,groupIds=[draft['id']]),422,'VALIDATION_ERROR')
        all_groups=admin.data('/requests','POST',dict(source,audience='all',groupIds=[]),expected=201)
        check(draft['id'] not in all_groups['groupIds'],'all audience excludes draft groups even for admin')
        admin.error('/admin/groups/'+draft['id'],'PATCH',{'leaderId':'student2'},422,'VALIDATION_ERROR')
        draft_student=admin.data('/admin/users','POST',{'name':'Будущий староста','email':'newleader@example.test','roles':['student','leader'],'groupId':draft['id']},expected=201)
        admin.error('/admin/groups/'+draft['id'],'PATCH',{'leaderId':draft_student['id']},422,'VALIDATION_ERROR')
        fixture('activate-user',draft_student['id'])
        activated_group=admin.data('/admin/groups/'+draft['id'],'PATCH',{'leaderId':draft_student['id']})
        check(activated_group['status']=='active','assigning valid active leader activates draft')
        check(any(g['id']==draft['id'] for g in teacher.data('/workspace')['groups']),'active group available for requests')
        admin.error('/admin/groups/'+draft['id'],'PATCH',{'leaderId':None},422,'VALIDATION_ERROR')
        admin.error('/admin/groups/'+draft['id'],'PATCH',{'curatorId':'student'},422,'VALIDATION_ERROR')
        admin.error('/admin/groups','POST',{'name':'Новая группа'},422,'VALIDATION_ERROR')
        admin.error('/admin/groups/missing','PATCH',{'name':'x'},404,'NOT_FOUND')
        a.error('/admin/groups','POST',{'name':'Нельзя'},403,'FORBIDDEN')
        admin.error('/admin/users/student2','PATCH',{'groupId':draft['id']},422,'VALIDATION_ERROR')
        next_leader=admin.data('/admin/users','POST',{'name':'Замена','email':'replacement@example.test','roles':['student','leader'],'groupId':draft['id']},expected=201)
        fixture('activate-user',next_leader['id'])
        replaced=admin.data('/admin/groups/'+draft['id'],'PATCH',{'leaderId':next_leader['id']})
        check(replaced['leaderId']==next_leader['id'],'leader replaced atomically')
        former=admin.data('/admin/users/'+draft_student['id'],'PATCH',{'roles':['student'],'groupId':'g1'})
        check(former['roles']==['student'] and former['groupId']=='g1','former leader can lose role and move after replacement')
        # Нельзя сменить роль куратора, пока назначение есть. Сначала меняем группу.
        reassigned=admin.data('/admin/groups/g1','PATCH',{'curatorId':None})
        check(reassigned['curatorId'] is None and reassigned['leaderId']=='student2' and reassigned['status']=='active','curator optional while leader retained')
        without_curator=admin.data('/admin/users/teacher','PATCH',{'roles':['teacher']})
        check(without_curator['roles']==['teacher'],'curator role removed only after all assignments removed')
        historical=teacher.data('/requests/'+event['id'])
        check(historical['approvals'][0]['decision']=='approved' and historical['approvals'][0]['decidedBy']=='teacher','changing curator preserves past decision')
        admin.data('/admin/users/teacher','PATCH',{'roles':['teacher','curator']})
        admin.data('/admin/groups/g1','PATCH',{'curatorId':'teacher'})

        # Отзывы пилота: пользователь отправляет свой, полный список доступен админу.
        visitor=Client()
        feedback_source={'kind':'issue','rating':4,'message':'  Не сразу нашёл кнопку приглашений.  ','context':'  invitations  '}
        visitor.error('/feedback','GET',None,401,'UNAUTHORIZED')
        visitor.error('/feedback','POST',feedback_source,401,'UNAUTHORIZED')
        a.error('/feedback','GET',None,403,'FORBIDDEN')
        teacher.error('/feedback','GET',None,403,'FORBIDDEN')
        check(admin.data('/feedback')==[],'feedback list initially empty')
        for value in [0,6,True,1.5,'5']:
            a.error('/feedback','POST',dict(feedback_source,rating=value),422,'VALIDATION_ERROR')
        for patch in [{'kind':'unknown'},{'message':'short'},{'message':'x'*2001},{'context':'x'*41},{'userId':'admin'}]:
            a.error('/feedback','POST',dict(feedback_source,**patch),422,'VALIDATION_ERROR')
        feedback_status,feedback_errors=a.call('/feedback','POST',{'kind':'invalid','rating':0,'message':'bad','context':123})
        check(feedback_status==422 and set(feedback_errors['error']['fields'])=={'kind','rating','message','context'},'feedback errors aggregated')
        feedback_key=str(uuid.uuid4())
        submitted=a.data('/feedback','POST',feedback_source,feedback_key,expected=201)
        repeated_feedback=a.data('/feedback','POST',feedback_source,feedback_key,expected=201)
        check(submitted==repeated_feedback,'feedback command retry is idempotent')
        check(submitted['message']=='Не сразу нашёл кнопку приглашений.' and submitted['context']=='invitations' and submitted['rating']==4,'feedback normalization and rating type')
        check(set(submitted)=={'id','kind','rating','message','context','createdAt'},'feedback submit response excludes account internals')
        a.error('/feedback','POST',dict(feedback_source,message='Другое содержание отзыва'),409,'IDEMPOTENCY_CONFLICT',key=feedback_key)
        second_feedback=b.data('/feedback','POST',{'kind':'suggestion','rating':None,'message':'Хотелось бы видеть дату рядом с кнопкой.'},expected=201)
        check(second_feedback['rating'] is None and second_feedback['context']=='','feedback optional rating and context')
        collected=admin.data('/feedback')
        check(len(collected)==2,'validation failures and retries do not add reviews')
        own_feedback=next(item for item in collected if item['id']==submitted['id'])
        check(own_feedback['userId']=='student' and own_feedback['name']=='student' and own_feedback['message']==submitted['message'],'feedback bound to authenticated author')
        check(set(own_feedback)=={'id','kind','rating','message','context','createdAt','userId','name'},'admin feedback contains only review and display author')
        a.error('/feedback','GET',None,403,'FORBIDDEN')

        # Снять student нельзя только при accepted в ещё действующей заявке.
        # Роли и история участия не меняются неявно при редактировании учётки.
        role_cases = {}
        for label in ['accepted', 'pending', 'declined', 'withdrawn', 'completed', 'cancelled']:
            email = f'role-{label}@example.test'
            account = admin.data('/admin/users', 'POST', {'name': label, 'email': email, 'roles': ['student'], 'groupId': 'g1'}, expected=201)
            fixture('activate-user', account['id'])
            role_cases[label] = (account['id'], Client(email=email))
        role_event = teacher.data('/requests', 'POST', dict(source, title='Проверка снятия роли', startsAt=future_time(90, '10'), endsAt=future_time(90, '12'), limit=None), expected=201)
        role_approval = teacher.data('/requests/' + role_event['id'])['approvals'][0]['id']
        teacher.data('/group-approvals/' + role_approval + '/decision', 'POST', {'decision': 'approved'})
        role_invites = {}
        for label, (user_id, client) in role_cases.items():
            role_invites[label] = next(item['id'] for item in client.data('/workspace')['invitations'] if item['requestId'] == role_event['id'])
        role_cases['accepted'][1].data('/invitations/' + role_invites['accepted'] + '/response', 'POST', {'action': 'accept'})
        accepted_id = role_cases['accepted'][0]
        role_status, role_error = admin.call('/admin/users/' + accepted_id, 'PATCH', {'roles': ['teacher'], 'groupId': None, 'name': 'Не сохранять'})
        check(role_status == 422 and role_error['error']['code'] == 'VALIDATION_ERROR' and 'roles' in role_error['error']['fields'], 'active accepted participation blocks removing student with field error')
        account = next(item for item in admin.data('/workspace')['users'] if item['id'] == accepted_id)
        check(account['roles'] == ['student'] and account['groupId'] == 'g1' and account['name'] == 'accepted', 'blocked role change preserves every account field')
        report = teacher.data('/requests/' + role_event['id'])
        check(next(item for item in report['responses'] if item['userId'] == accepted_id)['response'] == 'accepted', 'blocked role edit does not silently cancel accepted participation')

        role_cases['declined'][1].data('/invitations/' + role_invites['declined'] + '/response', 'POST', {'action': 'decline'})
        role_cases['withdrawn'][1].data('/invitations/' + role_invites['withdrawn'] + '/response', 'POST', {'action': 'accept'})
        role_cases['withdrawn'][1].data('/invitations/' + role_invites['withdrawn'] + '/response', 'POST', {'action': 'withdraw'})
        for label in ['pending', 'declined', 'withdrawn']:
            edited_role = admin.data('/admin/users/' + role_cases[label][0], 'PATCH', {'roles': ['teacher'], 'groupId': None})
            check(edited_role['roles'] == ['teacher'] and edited_role['groupId'] is None, f'{label} participation permits removing student')

        for day, label, action in [(2, 'completed', 'complete'), (3, 'cancelled', 'cancel')]:
            user_id, client = role_cases[label]
            closed_role_event = teacher.data('/requests', 'POST', dict(source, title='История ' + label, startsAt=future_time(90 + day, '10'), endsAt=future_time(90 + day, '12'), limit=None), expected=201)
            approval_id = teacher.data('/requests/' + closed_role_event['id'])['approvals'][0]['id']
            teacher.data('/group-approvals/' + approval_id + '/decision', 'POST', {'decision': 'approved'})
            invitation = next(item['id'] for item in client.data('/workspace')['invitations'] if item['requestId'] == closed_role_event['id'])
            client.data('/invitations/' + invitation + '/response', 'POST', {'action': 'accept'})
            teacher.data('/requests/' + closed_role_event['id'] + '/' + action, 'POST', {})
            edited_role = admin.data('/admin/users/' + user_id, 'PATCH', {'roles': ['teacher'], 'groupId': None})
            check(edited_role['roles'] == ['teacher'], f'accepted participation in {label} request permits removing student')
            historical_responses = teacher.data('/requests/' + closed_role_event['id'])['responses']
            check(next(item for item in historical_responses if item['userId'] == user_id)['response'] == 'accepted', f'{label} participation history remains accepted after role edit')

        account_access_tests(admin, teacher, a)
        analytics_tests(admin, teacher, a)

        fixture('before-migration')
        php('scripts/migrate.php')
        fixture('after-migration')
        check(teacher.data('/requests/' + event['id'])['request']['title'] == source['title'], 'migration preserves actual request')
        backup_output=php('scripts/backup.php')
        backup_path=backup_output.strip().split(': ',1)[1]
        fixture('restore-backup',backup_path)
        check(teacher.data('/requests/'+event['id'])['request']['title']==source['title'], 'backup restores text, relationships, and logins')
        check(teacher.data('/requests/'+event['id'])['request']['participantCount']==1, 'backup restores participation')
        php('scripts/migrate.php')
        restored_feedback=admin.data('/feedback')
        check(len(restored_feedback)==2 and any(item['id']==submitted['id'] and item['rating']==4 and item['userId']=='student' for item in restored_feedback),'backup and migrations preserve feedback and author')
        check(fixture('stale-role-snapshot').strip()=='stale-role-snapshot: OK','command rechecks role snapshot after acquiring mutex')
        fixture('revoke-sessions','admin')
        admin.error('/workspace','GET',None,401,'UNAUTHORIZED')
        # Протухшая серверная сессия не становится бессрочной из-за cookie.
        cookie = next(cookie.value for cookie in stranger.jar if cookie.name == 'pokemon_session')
        subprocess.run(PHP + ['-d', f'session.save_path={sessions}', 'tests/backend-fixture.php', 'expire-session', cookie], check=True, capture_output=True)
        stranger.error('/workspace', 'GET', None, 401, 'UNAUTHORIZED')
        a.data('/auth/logout', 'POST', {})
        a.error('/workspace', 'GET', None, 401, 'UNAUTHORIZED')
        for path in ['/config/local.json', '/.local/pilot-accounts.txt', '/API/engine.php', '/scripts/seed.php']:
            try:
                urllib.request.urlopen(BASE + path)
                raise AssertionError('private file exposed: ' + path)
            except urllib.error.HTTPError as error:
                check(error.code == 404, 'private path blocked')
        print(f'PASS: {checks} HTTP/database checks, including concurrency and additive migration')
    finally:
        import signal
        os.killpg(process.pid, signal.SIGTERM)
        process.wait(timeout=5)
