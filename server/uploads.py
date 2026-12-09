"""Файлы передаются только владельцу и выбранному хосту; исходные имена не используются как пути."""
from errors import ClientError
import hashlib
import os
from pathlib import Path
import re
import secrets
import time
from broker import identifier


class Uploads:
    def __init__(self, store, config):
        self.store, self.config = store, config

    def save(self, filename, mime, data):
        if not isinstance(filename,str) or not filename or len(filename)>200:
            raise ClientError('Некорректное имя файла.')
        name = filename.replace('\\','/').split('/')[-1]
        if not name or any(ord(c)<32 for c in name) or name in {'.','..'}:
            raise ClientError('Некорректное имя файла.')
        if not data or len(data)>self.config.max_upload:
            raise ClientError('Файл пустой или больше 20 МБ.')
        file_id = secrets.token_hex(16)
        path = self.store.directory/'uploads'/file_id
        with self.store.transaction() as db:
            size = db.execute('SELECT COALESCE(SUM(bytes),0) FROM uploads').fetchone()[0]
            if size+len(data)>self.config.storage_limit:
                raise ClientError('Хранилище заполнено.')
            descriptor = os.open(path,os.O_WRONLY|os.O_CREAT|os.O_EXCL,0o600)
            try:
                with os.fdopen(descriptor,'wb') as output:
                    output.write(data)
                digest = hashlib.sha256(data).hexdigest()
                db.execute('INSERT INTO uploads VALUES(?,?,?,?,?,?)',(file_id,name,'application/octet-stream',len(data),digest,time.time()))
            except BaseException:
                path.unlink(missing_ok=True)
                raise
        return {'id':file_id,'name':name,'bytes':len(data),'sha256':digest}

    def read(self, file_id, host_id=None):
        file_id = identifier(file_id)
        with self.store.connect() as db:
            row = db.execute('SELECT * FROM uploads WHERE id=?',(file_id,)).fetchone()
            if host_id is not None:
                permitted = db.execute('SELECT 1 FROM request_uploads u JOIN requests r ON r.id=u.request_id '
                                       'WHERE u.upload_id=? AND r.host_id=? AND r.state="running"',(file_id,host_id)).fetchone()
                if not permitted:
                    raise ClientError('Файл недоступен этому компьютеру.')
        if not row:
            raise ClientError('Файл не найден.')
        path = self.store.directory/'uploads'/file_id
        if path.is_symlink() or not path.is_file():
            raise ClientError('Файл не найден.')
        return dict(row), path.read_bytes()

    def list(self):
        with self.store.connect() as db:
            rows = db.execute('SELECT id,name,bytes,sha256,created FROM uploads ORDER BY created DESC LIMIT 100').fetchall()
            size = db.execute('SELECT COALESCE(SUM(bytes),0) FROM uploads').fetchone()[0]
        return {'uploads':[dict(row) for row in rows],'usedBytes':size,'limitBytes':self.config.storage_limit}

    def delete(self, file_id):
        file_id = identifier(file_id)
        with self.store.transaction() as db:
            if db.execute('SELECT 1 FROM request_uploads u JOIN requests r ON r.id=u.request_id '
                          'WHERE u.upload_id=? AND r.state IN ("queued","running")',(file_id,)).fetchone():
                raise ClientError('Файл ещё нужен ожидающему запросу.')
            row = db.execute('SELECT id FROM uploads WHERE id=?',(file_id,)).fetchone()
            if not row:
                raise ClientError('Файл не найден.')
            path = self.store.directory/'uploads'/file_id
            if path.is_symlink():
                raise ClientError('Небезопасный путь файла.')
            path.unlink(missing_ok=True)
            db.execute('DELETE FROM request_uploads WHERE upload_id=?',(file_id,))
            db.execute('DELETE FROM uploads WHERE id=?',(file_id,))
        return {'ok':True}

