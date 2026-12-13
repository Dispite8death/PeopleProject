"""Импортирует публичные промежуточные реплики при чтении выбранного чата Windows."""

from datetime import datetime, timedelta, timezone
import json
import os
from pathlib import Path
import re
import stat
from uuid import UUID

from private_files import read_private_json

TAIL = 16 * 1024 * 1024
LINE = 512 * 1024
PUBLIC = re.compile(rb'^\s*\{\s*"timestamp"\s*:\s*"[^"]+"\s*,\s*(?:"ordinal"\s*:\s*\d+\s*,\s*)?'
                    rb'"type"\s*:\s*"response_item"\s*,\s*"payload"\s*:\s*\{\s*"type"\s*:\s*"message"\s*,'
                    rb'\s*(?:(?:"id"|"status")\s*:\s*(?:null|"[^"]*")\s*,\s*){0,2}"role"\s*:\s*"assistant"')


def selected_file(root, thread):
    """UUIDv7 задаёт день создания. Проверка компонентов исключает ссылки и точки повторной обработки."""
    uid = UUID(thread)
    if uid.version != 7 or str(uid) != thread or not root.is_absolute():
        return None
    day = datetime.fromtimestamp((uid.int >> 80) / 1000, timezone.utc)
    for offset in (0, -1, 1):
        folder = root / (day + timedelta(days=offset)).strftime("%Y/%m/%d")
        if not folder.is_dir() or any(is_link(p) for p in (folder, *folder.parents)):
            continue
        for path in folder.glob("rollout-*-" + thread + ".jsonl"):
            if not is_link(path) and stat.S_ISREG(path.lstat().st_mode):
                return path
    return None


def is_link(path):
    """Проверяет тип объекта до открытия, в том числе Windows junction."""
    info = path.lstat()
    return stat.S_ISLNK(info.st_mode) or bool(getattr(info, "st_file_attributes", 0) & 0x400)


def public_line(raw):
    """Декодирует только публичное текстовое сообщение ассистента с явной фазой commentary."""
    if not PUBLIC.match(raw[:1024]):
        return None
    try:
        record = json.loads(raw)
        p = record["payload"]
        if record.get("type") != "response_item" or p.get("type") != "message" or p.get("role") != "assistant":
            return None
        if p.get("phase") != "commentary" or p.get("channel") not in (None, "commentary"):
            return None
        if p.get("recipient") not in (None, "all") or p.get("name"):
            return None
        parts = p["content"]
        if not isinstance(parts, list) or not parts or not all(isinstance(part, dict) and
                part.get("type") == "output_text" and isinstance(part.get("text"), str) for part in parts):
            return None
        text = "\n".join(part["text"] for part in parts)
        created = datetime.fromisoformat(record["timestamp"]).timestamp()
        return (text[:64000], created) if text.strip() else None
    except (KeyError, ValueError, TypeError, OverflowError):
        return None


def records(stream, offset, end):
    """Идёт до последней полной строки; большие записи пропускает ограниченными блоками."""
    stream.seek(offset)
    while stream.tell() < end:
        start = stream.tell()
        raw = stream.readline(min(LINE, end - start))
        if not raw.endswith(b"\n"):
            while not raw.endswith(b"\n") and stream.tell() < end:
                raw = stream.readline(min(LINE, end - stream.tell()))
            if not raw.endswith(b"\n"):
                stream.seek(start)
                break
            continue
        found = public_line(raw)
        if found:
            yield start, *found


def sync(history, card):
    """Разрешение проверяется на каждом запросе. Курсор и публичный текст записываются одной транзакцией."""
    if not history.in_scope(card):
        return
    policy = read_private_json(history.policy)
    individually_selected = card["id"] in policy.get("assistantThreadIds", [])
    if not individually_selected and policy.get("assistantOnSelectedRead") is not True:
        return
    if not policy.get("sessionDirectory"):
        return
    thread = card["id"]
    try:
        path = selected_file(Path(policy["sessionDirectory"]), thread)
        if path is None:
            return
        info = path.lstat()
        with path.open("rb") as stream, history.database() as db:
            live = os.fstat(stream.fileno())
            if not os.path.samestat(info, live) or not stat.S_ISREG(live.st_mode):
                return
            db.execute("CREATE TABLE IF NOT EXISTS timeline_cursor(thread TEXT PRIMARY KEY, identity TEXT, pos INTEGER)")
            old = db.execute("SELECT identity,pos FROM timeline_cursor WHERE thread=?", (thread,)).fetchone()
            identity, end = "v2-" + str(live.st_ino), live.st_size
            pos = old["pos"] if old and old["identity"] == identity and old["pos"] <= end else 0
            initial = max(0, end - TAIL)
            if pos < initial:
                stream.seek(initial)
                while stream.tell() < end and not stream.readline(min(LINE, end-stream.tell())).endswith(b"\n"):
                    pass
                pos = stream.tell()
            for offset, text, created in records(stream, pos, end):
                db.execute("INSERT OR IGNORE INTO events(source,thread,turn,role,text,created) VALUES(?,?,?,?,?,?)",
                           ("codex", thread, "commentary/" + identity + "/" + str(offset), "assistant", text, created))
            db.execute("INSERT OR REPLACE INTO timeline_cursor VALUES(?,?,?)", (thread, identity, stream.tell()))
            history.trim(db, "codex", thread)
    except (OSError, ValueError, OverflowError):
        return
