"""Ограниченная очередь: исходящее подключение хоста; повтор неизвестной записи автоматически запрещён."""
from errors import ClientError
import hashlib
import json
import re
import threading
import time
from security import hash_token


def identifier(value):
    if not isinstance(value, str) or not re.fullmatch(r'[A-Za-z0-9_-]{1,128}', value):
        raise ClientError('Некорректный идентификатор.')
    return value


class Broker:
    def __init__(self, store):
        self.store = store
        self.results = {}
        self.lock = threading.Condition()

    def host_auth(self, host_id, token):
        host_id = identifier(host_id)
        try:
            digest = hash_token(token)
        except ValueError:
            return False
        with self.store.connect() as db:
            row = db.execute('SELECT token_hash FROM hosts WHERE id=?', (host_id,)).fetchone()
        import hmac
        return bool(row and hmac.compare_digest(row['token_hash'], digest))

    def host_from_token(self,token):
        """Проверяет ограниченный Bearer до чтения HTTP body; возвращает его host_id или None без токена в ошибке."""
        try:
            digest = hash_token(token)
        except ValueError:
            return None
        with self.store.connect() as db:
            row = db.execute('SELECT id,token_hash FROM hosts WHERE token_hash=?',(digest,)).fetchone()
        import hmac
        return row['id'] if row and hmac.compare_digest(row['token_hash'],digest) else None

    def enqueue(self, request_id, host_id, kind, payload):
        request_id, host_id = identifier(request_id), identifier(host_id)
        if kind not in {'projects','threads','thread','message','new_thread','project_dirs','register_project'}:
            raise ClientError('Неизвестное действие.')
        serialized = json.dumps(payload, ensure_ascii=False, sort_keys=True, separators=(',',':'))
        fingerprint = hashlib.sha256((host_id+'\n'+kind+'\n'+serialized).encode()).hexdigest()
        now = time.time()
        with self.store.transaction() as db:
            previous = db.execute('SELECT * FROM requests WHERE id=?', (request_id,)).fetchone()
            if previous:
                if previous['fingerprint'] != fingerprint:
                    raise ClientError('Этот номер запроса уже использован для другого содержимого.')
                return self.public(previous)
            if kind in {'projects','threads','thread','project_dirs'}:
                active = db.execute('SELECT * FROM requests WHERE host_id=? AND kind=? AND fingerprint=? '
                    'AND state IN ("queued","running") AND created>? ORDER BY created DESC LIMIT 1',
                    (host_id,kind,fingerprint,now-30)).fetchone()
                if active:
                    return self.public(active)
            if not db.execute('SELECT 1 FROM hosts WHERE id=?', (host_id,)).fetchone():
                raise ClientError('Компьютер не зарегистрирован.')
            count = db.execute('SELECT COUNT(*) FROM requests WHERE host_id=? AND state IN ("queued","running")', (host_id,)).fetchone()[0]
            if count >= 100:
                raise ClientError('Очередь заполнена; дождитесь подключения компьютера.')
            db.execute('INSERT INTO requests(id,host_id,kind,fingerprint,payload,state,created,updated) VALUES(?,?,?,?,?,"queued",?,?)',
                       (request_id,host_id,kind,fingerprint,serialized,now,now))
            for upload in payload.get('attachmentIds', []):
                upload = identifier(upload)
                if not db.execute('SELECT 1 FROM uploads WHERE id=?', (upload,)).fetchone():
                    raise ClientError('Вложение не найдено.')
                db.execute('INSERT INTO request_uploads VALUES(?,?)', (request_id,upload))
            row = db.execute('SELECT * FROM requests WHERE id=?', (request_id,)).fetchone()
        with self.lock:
            self.lock.notify_all()
        return self.public(row)

    def poll(self, host_id):
        now = time.time()
        with self.store.transaction() as db:
            db.execute('UPDATE hosts SET last_seen=? WHERE id=?', (now,host_id))
            rows = db.execute('SELECT * FROM requests WHERE host_id=? AND state="queued" ORDER BY created LIMIT 5', (host_id,)).fetchall()
            for row in rows:
                db.execute('UPDATE requests SET state="running",updated=? WHERE id=?', (now,row['id']))
        return {'jobs':[{'id':r['id'],'kind':r['kind'],'payload':json.loads(r['payload']),
                         'createdAt':r['created']} for r in rows], 'serverTime':now}

    def finish(self, host_id, request_id, state, result, error=None):
        if state not in {'delivered','failed','uncertain'}:
            raise ClientError('Некорректное состояние.')
        data = json.dumps(result, ensure_ascii=False,sort_keys=True,separators=(',',':'))
        encoded = data.encode('utf-8')
        if len(encoded) > 4*1024*1024:
            raise ClientError('Ответ слишком велик.')
        if error is not None:
            error = {'code':str(error.get('code','failed'))[:80], 'message':str(error.get('message','Ошибка на компьютере.'))[:1000]}
        fingerprint = hashlib.sha256(json.dumps({'state':state,'result':result,'error':error},
            ensure_ascii=False,sort_keys=True,separators=(',',':')).encode()).hexdigest()
        with self.store.transaction() as db:
            row = db.execute('SELECT * FROM requests WHERE id=? AND host_id=?', (request_id,host_id)).fetchone()
            if row and row['state'] in {'delivered','failed','uncertain'} and row['result_hash']:
                if row['result_hash'] == fingerprint:
                    return
                raise ClientError('Закрытый результат не может быть заменён.')
            if not row or row['state'] not in {'running','uncertain'}:
                raise ClientError('Запрос уже закрыт или не принадлежит компьютеру.')
            summary = self.result_summary(result)
            db.execute('UPDATE requests SET state=?,payload=NULL,updated=?,error=?,result_summary=?,result_hash=? WHERE id=?',
                       (state,time.time(),json.dumps(error,ensure_ascii=False) if error else None,json.dumps(summary),fingerprint,request_id))
        with self.lock:
            self.results[request_id] = (time.time(),encoded)
            recent = [(k,v) for k,v in self.results.items() if time.time()-v[0] < 600]
            self.results = dict(sorted(recent,key=lambda item:item[1][0])[-32:])
            self.lock.notify_all()

    def public(self, row):
        result = {'id':row['id'], 'hostId':row['host_id'], 'kind':row['kind'], 'state':row['state'],
                  'createdAt':row['created'], 'updatedAt':row['updated']}
        if row['error']:
            result['error'] = json.loads(row['error'])
        with self.lock:
            cached = self.results.get(row['id'])
        if cached and time.time()-cached[0] < 600:
            result['result'] = json.loads(cached[1])
        elif row['result_summary']:
            result['result'] = json.loads(row['result_summary'])
        return result

    def result_summary(self,result):
        """В SQLite сохраняет только короткий ID/логический accepted; произвольное дерево результата остаётся временным."""
        if not isinstance(result,dict):
            return {}
        thread = result.get('threadId')
        accepted = result.get('accepted')
        if thread is not None:
            thread = identifier(thread)
        if accepted is not None and type(accepted) is not bool:
            raise ClientError('Некорректное подтверждение компьютера.')
        summary = {'threadId':thread,'accepted':accepted}
        if thread and accepted is True:
            for field in ('queued','wakeRequested','steered','modelRequested'):
                if type(result.get(field)) is bool:
                    summary[field] = result[field]
        return summary

    def status(self, request_id):
        with self.store.connect() as db:
            row = db.execute('SELECT * FROM requests WHERE id=?', (identifier(request_id),)).fetchone()
        if not row:
            raise ClientError('Запрос не найден.')
        return self.public(row)
