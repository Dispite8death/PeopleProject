"""Журнал receipts: claim до команды, terminal до ACK, никакого replay неизвестной записи."""

import hashlib
import json
import os
import sqlite3
import time
from pathlib import Path

from relay_client import RelayError, identifier
from private_files import assert_private, ensure_private_directory, open_private_new

READ_KINDS = ("projects", "threads", "thread", "project_dirs")


class Ledger:
    """БД принадлежит только личному агенту, не является историей/БД приложения Codex."""

    def __init__(self, directory, host_id):
        self.directory = Path(directory)
        try:
            ensure_private_directory(self.directory)
        except OSError:
            raise RelayError("unsafe_state_directory")
        path = self.directory / "receipts.sqlite3"
        try:
            descriptor = open_private_new(path)
            os.close(descriptor)
        except FileExistsError:
            assert_private(path)
        except OSError:
            raise RelayError('unsafe_ledger_file') from None
        self.host_id = host_id
        self.db = sqlite3.connect(path)
        assert_private(path)
        self.db.row_factory = sqlite3.Row
        self.db.execute("PRAGMA synchronous=FULL")
        self.db.execute("CREATE TABLE IF NOT EXISTS receipts (id TEXT PRIMARY KEY, kind TEXT NOT NULL, "
                        "fingerprint TEXT NOT NULL, state TEXT NOT NULL, envelope TEXT, updated REAL NOT NULL)")
        self.db.execute("CREATE TABLE IF NOT EXISTS provenance (request_id TEXT PRIMARY KEY, "
                        "channel TEXT NOT NULL, host_id TEXT NOT NULL, queued_at REAL)")
        self._prune_read_bodies()
        self.db.commit()
        self._recover()

    def _recover(self):
        """Crash после claimed никогда не приводит к автоматическому повтору команды."""
        rows = self.db.execute("SELECT id,kind FROM receipts WHERE state='claimed'").fetchall()
        for row in rows:
            write = row["kind"] in ("message", "new_thread", "register_project")
            code = "delivery_uncertain" if write else "read_interrupted"
            self.finish(row["id"], "uncertain" if write else "failed", {}, code)

    def claim(self, job):
        """Возвращает True только после durable INSERT нового уникального содержимого."""
        identity = identifier(job.get("id"))
        serialized = json.dumps({"kind": job.get("kind"), "payload": job.get("payload")},
                                sort_keys=True, ensure_ascii=False, separators=(",", ":"))
        digest = hashlib.sha256(serialized.encode()).hexdigest()
        existing = self.db.execute("SELECT * FROM receipts WHERE id=?", (identity,)).fetchone()
        if existing:
            if existing["fingerprint"] != digest:
                raise RelayError("request_id_content_changed")
            return False
        self.db.execute("INSERT INTO receipts VALUES(?,?,?,'claimed',NULL,?)",
                        (identity, job["kind"], digest, time.time()))
        queued = job.get("createdAt")
        queued = queued if isinstance(queued, (int, float)) else None
        self.db.execute("INSERT INTO provenance VALUES(?,?,?,?)",
                        (identity, "authenticated-owner-relay", self.host_id, queued))
        self.db.commit()
        return True

    def finish(self, request_id, state, result, error_code=None):
        """Сохраняет только очищенный DTO. В случае ошибки не пишет exception/message из API."""
        envelope = {"hostId": self.host_id, "requestId": request_id, "state": state, "result": result}
        if error_code:
            envelope["error"] = {"code": error_code, "message": error_code}
        serialized = json.dumps(envelope, ensure_ascii=False, separators=(",", ":"))
        self.db.execute("UPDATE receipts SET state='terminal',envelope=?,updated=? WHERE id=?",
                        (serialized, time.time(), request_id))
        self.db.commit()

    def pending(self):
        """ACK-retry относится только к terminal envelope; не вызывает desktop-команд."""
        rows = self.db.execute("SELECT id,envelope FROM receipts WHERE state='terminal' ORDER BY updated").fetchall()
        return [(row["id"], json.loads(row["envelope"])) for row in rows]

    def acknowledged(self, request_id):
        """После успешного HTTPACK сразу очищает read body; ID/fingerprint не удаляются."""
        self.db.execute("UPDATE receipts SET state='acked',updated=? WHERE id=?", (time.time(), request_id))
        self._prune_read_bodies(request_id)
        self.db.execute("UPDATE receipts SET envelope=NULL WHERE state='acked' AND updated<?", (time.time() - 7 * 86400,))
        self.db.commit()

    def _prune_read_bodies(self, request_id=None):
        """Убирает только ACKed дубли чтения, включая старые; pending terminal остаётся durable."""
        query = "UPDATE receipts SET envelope=NULL WHERE state='acked' AND envelope IS NOT NULL AND kind IN (?,?,?,?)"
        parameters = READ_KINDS
        if request_id is not None:
            query += " AND id=?"
            parameters += (request_id,)
        self.db.execute(query, parameters)

    def close(self):
        """Закрывает только собственную SQLite receipts, не трогая Codex history."""
        self.db.close()
