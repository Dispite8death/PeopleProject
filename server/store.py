"""SQLite для одного владельца: аутентификация и очередь, без импорта базы Codex."""
from contextlib import closing, contextmanager
from pathlib import Path
import json
import os
import sqlite3
import time

SCHEMA = '''
CREATE TABLE IF NOT EXISTS owner(id INTEGER PRIMARY KEY CHECK(id=1), username TEXT NOT NULL,
 password_hash TEXT NOT NULL, totp_secret TEXT NOT NULL, last_counter INTEGER NOT NULL DEFAULT -1);
CREATE TABLE IF NOT EXISTS setup(id INTEGER PRIMARY KEY CHECK(id=1), token_hash TEXT NOT NULL,
 expires REAL NOT NULL, stage_hash TEXT, username TEXT, password_hash TEXT, totp_secret TEXT);
CREATE TABLE IF NOT EXISTS passkeys(id INTEGER PRIMARY KEY CHECK(id=1), credential BLOB NOT NULL);
CREATE TABLE IF NOT EXISTS pairing(id INTEGER PRIMARY KEY CHECK(id=1), digest TEXT NOT NULL, expires REAL NOT NULL);
CREATE TABLE IF NOT EXISTS key_steps(ticket TEXT PRIMARY KEY, step TEXT NOT NULL, state TEXT NOT NULL,
 pending BLOB, binding TEXT, expires REAL NOT NULL);
CREATE TABLE IF NOT EXISTS sessions(token_hash TEXT PRIMARY KEY, csrf TEXT NOT NULL, expires REAL NOT NULL);
CREATE TABLE IF NOT EXISTS attempts(key TEXT PRIMARY KEY, failures INTEGER NOT NULL, since REAL NOT NULL);
CREATE TABLE IF NOT EXISTS hosts(id TEXT PRIMARY KEY, name TEXT NOT NULL, token_hash TEXT NOT NULL UNIQUE,
 last_seen REAL NOT NULL DEFAULT 0, capabilities TEXT NOT NULL DEFAULT '[]');
CREATE TABLE IF NOT EXISTS requests(id TEXT PRIMARY KEY, host_id TEXT NOT NULL REFERENCES hosts(id),
 kind TEXT NOT NULL, fingerprint TEXT NOT NULL, payload TEXT, state TEXT NOT NULL,
 created REAL NOT NULL, updated REAL NOT NULL, error TEXT, result_summary TEXT, result_hash TEXT);
CREATE TABLE IF NOT EXISTS uploads(id TEXT PRIMARY KEY, name TEXT NOT NULL, mime TEXT NOT NULL,
 bytes INTEGER NOT NULL, sha256 TEXT NOT NULL, created REAL NOT NULL);
CREATE TABLE IF NOT EXISTS request_uploads(request_id TEXT NOT NULL REFERENCES requests(id),
 upload_id TEXT NOT NULL REFERENCES uploads(id), PRIMARY KEY(request_id,upload_id));
CREATE INDEX IF NOT EXISTS request_queue ON requests(host_id,state,created);
'''


class Store:
    def __init__(self, directory):
        self.directory = Path(directory)
        self.directory.mkdir(parents=True, exist_ok=True, mode=0o700)
        self.directory.chmod(0o700)
        (self.directory / 'uploads').mkdir(exist_ok=True, mode=0o700)
        self.path = self.directory / 'service.sqlite3'
        with self.connect() as db:
            db.executescript(SCHEMA)
        self.path.chmod(0o600)

    @contextmanager
    def connect(self):
        """Завершает транзакцию и закрывает соединение после каждого обращения к хранилищу."""
        with closing(sqlite3.connect(self.path, timeout=10)) as db, db:
            db.row_factory = sqlite3.Row
            db.execute('PRAGMA foreign_keys=ON')
            db.execute('PRAGMA journal_mode=WAL')
            yield db

    @contextmanager
    def transaction(self):
        with self.connect() as db:
            db.execute('BEGIN IMMEDIATE')
            yield db

    def owner_exists(self):
        with self.connect() as db:
            return db.execute('SELECT 1 FROM owner WHERE id=1').fetchone() is not None

    def hosts(self):
        with self.connect() as db:
            rows = db.execute('SELECT id,name,last_seen,capabilities FROM hosts ORDER BY name').fetchall()
        return [dict(id=r['id'], name=r['name'], lastSeen=r['last_seen'],
                     online=time.time()-r['last_seen'] < 45, capabilities=json.loads(r['capabilities'])) for r in rows]

    def tidy(self):
        now = time.time()
        with self.transaction() as db:
            db.execute('DELETE FROM sessions WHERE expires<?', (now,))
            db.execute('DELETE FROM attempts WHERE since<?', (now-3600,))
            db.execute('UPDATE requests SET state="failed",payload=NULL,error=?,updated=? '
                       'WHERE state="queued" AND kind IN ("projects","threads","thread","project_dirs") AND created<?',
                       (json.dumps({'code':'read_expired','message':'Компьютер не ответил. Обновите данные после подключения.'}),now,now-90))
            db.execute('UPDATE requests SET state="failed",payload=NULL,error=?,updated=? '
                       'WHERE state="queued" AND created<?',
                       (json.dumps({'code':'expired','message':'Истёк срок ожидания компьютера.'}),now,now-86400))
            db.execute('UPDATE requests SET state="uncertain",payload=NULL,error=?,updated=? '
                       'WHERE state="running" AND updated<?',
                       (json.dumps({'code':'connection_lost','message':'Результат доставки неизвестен. Проверьте чат перед повтором.'}),now,now-300))

