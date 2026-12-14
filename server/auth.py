"""Пароль + TOTP + WebAuthn, ограничение попыток и непрозрачные HttpOnly-сеансы одного владельца."""
import hashlib
import hmac
import json
import re
import time
from urllib.parse import quote
from security import hash_password, verify_password, new_totp_secret, totp_counter, new_token, hash_token
from setup_qr import render_qr


class AuthError(Exception):
    def __init__(self, message='Не удалось войти. Проверьте пароль и одноразовый код.', status=401):
        super().__init__(message)
        self.status = status


class Auth:
    def __init__(self, store, config):
        self.store, self.config = store, config

    def limited(self, action, ip):
        now = time.time()
        keys = [(action+':global',60), (action+':'+hashlib.sha256(ip.encode()).hexdigest(),8)]
        with self.store.transaction() as db:
            for key, maximum in keys:
                row = db.execute('SELECT * FROM attempts WHERE key=?', (key,)).fetchone()
                if row and now-row['since'] < 600 and row['failures'] >= maximum:
                    raise AuthError('Слишком много попыток. Повторите через 10 минут.',429)
            for key, maximum in keys:
                db.execute('INSERT INTO attempts VALUES(?,1,?) ON CONFLICT(key) DO UPDATE SET '
                           'failures=CASE WHEN since<=? THEN 1 ELSE failures+1 END,'
                           'since=CASE WHEN since<=? THEN excluded.since ELSE since END',
                           (key,now,now-600,now-600))

    def setup_begin(self, body, ip):
        self.limited('setup',ip)
        username = body.get('username')
        if not isinstance(username,str) or not re.fullmatch(r'[A-Za-z0-9_.-]{3,40}',username):
            raise ValueError('Логин: 3–40 латинских букв, цифр или знаков _ . -')
        token = body.get('token','')
        try:
            token_hash = hash_token(token)
        except ValueError:
            raise AuthError('Ссылка первоначальной настройки недействительна.')
        with self.store.connect() as db:
            self.setup_record(db,token_hash)
        password_hash = hash_password(body.get('password'))
        secret, stage = new_totp_secret(), new_token()
        with self.store.transaction() as db:
            self.setup_record(db,token_hash)
            db.execute('UPDATE setup SET stage_hash=?,username=?,password_hash=?,totp_secret=? WHERE id=1',
                       (hash_token(stage),username,password_hash,secret))
        uri = 'otpauth://totp/'+quote('Codex Remote:'+username,safe='')+'?secret='+secret+'&issuer=Codex%20Remote&algorithm=SHA1&digits=6&period=30'
        return {'setupId':stage,'secret':secret,'otpauthUri':uri,'qrSvg':render_qr(uri)}

    def setup_record(self,db,token_hash):
        """Проверяет срок/владельца/bootstrap до KDF и повторно под SQL-блокировкой; значение токена не раскрывает."""
        row = db.execute('SELECT * FROM setup WHERE id=1').fetchone()
        exists = db.execute('SELECT 1 FROM owner WHERE id=1').fetchone()
        if exists or not row or row['expires'] <= time.time() or not hmac.compare_digest(row['token_hash'],token_hash):
            raise AuthError('Ссылка первоначальной настройки недействительна.')
        return row

    def setup_finish(self, body, ip):
        self.limited('setup-finish',ip)
        try:
            stage = hash_token(body.get('setupId',''))
        except ValueError:
            raise AuthError('Настройка не найдена.')
        with self.store.transaction() as db:
            row = db.execute('SELECT * FROM setup WHERE id=1').fetchone()
            exists = db.execute('SELECT 1 FROM owner WHERE id=1').fetchone()
            if exists or not row or not row['stage_hash'] or row['expires'] < time.time() or not hmac.compare_digest(stage,row['stage_hash']):
                raise AuthError('Настройка не найдена.')
            counter = totp_counter(row['totp_secret'],body.get('totp',''))
            if counter is None:
                raise AuthError('Неверный одноразовый код.')
            db.execute('INSERT INTO owner VALUES(1,?,?,?,?)', (row['username'],row['password_hash'],row['totp_secret'],counter))
            db.execute('DELETE FROM setup')
        from passkeys import begin
        return begin(self)

    def login(self, body, ip):
        if 'step' in body:
            self.limited('passkey', ip)
            from passkeys import finish
            return finish(self, body)
        self.limited('login',ip)
        with self.store.connect() as db:
            row = db.execute('SELECT * FROM owner WHERE id=1').fetchone()
        username = body.get('username')
        valid_name = isinstance(username,str) and len(username)<100 and row and hmac.compare_digest(username.encode(),row['username'].encode())
        valid_password = row and verify_password(body.get('password'),row['password_hash'])
        if not valid_name or not valid_password:
            raise AuthError()
        with self.store.transaction() as db:
            current = db.execute('SELECT * FROM owner WHERE id=1').fetchone()
            counter = totp_counter(current['totp_secret'],body.get('totp',''),last_counter=current['last_counter'])
            if counter is None:
                raise AuthError()
            db.execute('UPDATE owner SET last_counter=? WHERE id=1', (counter,))
        from passkeys import begin
        return begin(self)

    def new_session(self, username):
        token, csrf = new_token(), new_token()
        expires = time.time()+self.config.session_seconds
        with self.store.transaction() as db:
            db.execute('INSERT INTO sessions VALUES(?,?,?)',(hash_token(token),csrf,expires))
            db.execute('DELETE FROM sessions WHERE expires<?',(time.time(),))
        return {'authenticated':True,'username':username,'csrfToken':csrf}, token

    def session(self, token):
        try:
            digest = hash_token(token)
        except ValueError:
            return None
        with self.store.connect() as db:
            row = db.execute('SELECT s.csrf,s.expires,o.username FROM sessions s CROSS JOIN owner o '
                             'WHERE s.token_hash=? AND o.id=1',(digest,)).fetchone()
        if not row or row['expires'] < time.time():
            return None
        return {'authenticated':True,'username':row['username'],'csrfToken':row['csrf']}

    def logout(self, token):
        with self.store.transaction() as db:
            db.execute('DELETE FROM sessions WHERE token_hash=?',(hash_token(token),))

