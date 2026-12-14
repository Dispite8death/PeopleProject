"""Обязательный WebAuthn для единственного владельца. Сервер хранит только открытый ключ."""
import hashlib
import hmac
import json
import time
from urllib.parse import urlsplit

from fido2.server import Fido2Server
from fido2.utils import websafe_decode
from fido2.webauthn import (AttestedCredentialData, PublicKeyCredentialRpEntity,
                            PublicKeyCredentialUserEntity, ResidentKeyRequirement,
                            UserVerificationRequirement)
from auth import AuthError
from security import new_token, hash_token

UV = UserVerificationRequirement.REQUIRED
ERROR = 'Проверка ключа не пройдена. Войдите заново с новым кодом аутентификатора.'


def verifier(auth):
    """Фиксирует домен и точный HTTPS origin из настроек службы."""
    origin = auth.config.origin
    rp = PublicKeyCredentialRpEntity(id=urlsplit(origin).hostname, name='Codex Remote')
    return Fido2Server(rp, verify_origin=lambda value: value == origin,
                       verify_top_origin=lambda *args: False, timeout=120000,
                       allowed_algorithms=[-7])


def issue(auth, step, options=None, state=None, pending=None, binding=None):
    """Возвращает одноразовый билет без cookie. Сохраняет его хеш на три минуты."""
    ticket = new_token()
    with auth.store.transaction() as db:
        db.execute('DELETE FROM key_steps WHERE expires<=?', (time.time(),))
        db.execute('INSERT INTO key_steps VALUES(?,?,?,?,?,?)',
                   (hash_token(ticket), step, json.dumps(state), pending, binding, time.time()+180))
    return {'authenticated': False, 'step': step, 'ticket': ticket,
            'options': dict(options)['publicKey'] if options else None}, None


def challenge(auth, credential, binding=None):
    """Запрашивает подпись для действующего или ещё не подтверждённого ключа."""
    options, state = verifier(auth).authenticate_begin(
        [AttestedCredentialData(credential)], user_verification=UV)
    return issue(auth, 'get', options, state, credential, binding)


def begin(auth):
    """После пароля и TOTP выбирает вход или первую привязку на основании БД."""
    with auth.store.connect() as db:
        key = db.execute('SELECT credential FROM passkeys').fetchone()
    return challenge(auth, key[0]) if key else issue(auth, 'pair')


def check_binding(db, digest):
    """Отклоняет просроченный, заменённый или уже использованный код с ПК."""
    row = db.execute('SELECT digest FROM pairing WHERE expires>?', (time.time(),)).fetchone()
    if not row or not hmac.compare_digest(row[0], digest) or db.execute('SELECT 1 FROM passkeys').fetchone():
        raise AuthError('Код привязки недействителен. Получите новый на ПК и войдите заново.')


def register(auth, code):
    """Проверяет отдельное разрешение владельца на добавление первого ключа."""
    digest = hashlib.sha256(code.strip().upper().encode('ascii')).hexdigest()
    with auth.store.connect() as db:
        check_binding(db, digest)
        name = db.execute('SELECT username FROM owner').fetchone()[0]
    user = PublicKeyCredentialUserEntity(id=hashlib.sha256(new_token().encode()).digest(), name=name, display_name=name)
    options, state = verifier(auth).register_begin(user, user_verification=UV,
                                                  resident_key_requirement=ResidentKeyRequirement.REQUIRED)
    return issue(auth, 'create', options, state, binding=digest)


def confirm(auth, row, response):
    """Проверяет подпись. Первую привязку завершает атомарно с отзывом старых сеансов."""
    key = AttestedCredentialData(row['pending'])
    verifier(auth).authenticate_complete(json.loads(row['state']), [key], response)
    with auth.store.transaction() as db:
        if row['binding']:
            check_binding(db, row['binding'])
            db.execute('INSERT INTO passkeys VALUES(1,?)', (bytes(key),))
            db.execute('DELETE FROM pairing')
            db.execute('DELETE FROM key_steps')
            db.execute('DELETE FROM sessions')
        elif not db.execute('SELECT 1 FROM passkeys WHERE credential=?', (bytes(key),)).fetchone():
            raise AuthError(ERROR)
        name = db.execute('SELECT username FROM owner').fetchone()[0]
    return auth.new_session(name)


def finish(auth, body):
    """Однократно расходует билет до проверки ответа, даже при ошибке подписи."""
    try:
        digest = hash_token(body['ticket'])
        with auth.store.transaction() as db:
            row = db.execute('DELETE FROM key_steps WHERE ticket=? RETURNING *', (digest,)).fetchone()
        if not row or row['expires'] <= time.time() or row['step'] != body['step']:
            raise AuthError(ERROR)
        if row['step'] == 'pair':
            return register(auth, body['code'])
        response = body['credential']
        client = json.loads(websafe_decode(response['response']['clientDataJSON']))
        if client.get('crossOrigin', False) is not False or 'topOrigin' in client or response['type'] != 'public-key':
            raise AuthError(ERROR)
        if row['step'] == 'create':
            data = verifier(auth).register_complete(json.loads(row['state']), response)
            key = data.credential_data
            if not key or key.public_key[3] != -7 or key.credential_id != websafe_decode(response['rawId']):
                raise AuthError(ERROR)
            return challenge(auth, bytes(key), row['binding'])
        return confirm(auth, row, response)
    except (ValueError, TypeError, AttributeError, KeyError, IndexError, OverflowError):
        raise AuthError(ERROR) from None
