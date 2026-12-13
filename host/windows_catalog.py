"""Каталог из авторизованного приложения Windows. Хранит только карточки и видимые реплики."""

import hashlib
import math
import ntpath
import time
from pathlib import Path

from desktop_transport import DesktopError
from private_files import atomic_private_json, ensure_private_directory, read_private_json
from relay_client import identifier


def safe_text(value, limit):
    """Пропускает только строку; никогда не сериализует объекты приложения."""
    return value[:limit] if isinstance(value, str) else ""


def stamp(value):
    """Принимает число секунд Unix, отбрасывает служебные объекты."""
    return value if type(value) in (float, int) and math.isfinite(value) else None


def source_name(source):
    """Проверяет границу двух режимов до чтения карточек."""
    if source not in ("codex", "chatgpt"):
        raise DesktopError("unsupported_chat_source")
    return source


class Catalog:
    """Принимает явный локальный экспорт Desktop; удалённые задания не меняют каталог."""

    def __init__(self, state):
        self.root = Path(state) / "panel-catalog"
        self.index = self.root / "index.private.json"

    def import_index(self, raw):
        """Атомарно заменяет обе выборки, включая опустевшие; Work требует isWork=true."""
        projects, threads = [], []
        for p in raw["projects"]:
            kind = p.get("projectKind")
            if kind not in ("local", "chatgpt"):
                continue
            projects.append({"id": identifier(p["projectId"]), "name": safe_text(p.get("label"), 500),
                             "cwd": safe_text(p.get("path"), 2048),
                             "source": "codex" if kind == "local" else "chatgpt"})
        for t in raw["threads"]:
            kind = t.get("kind")
            if kind != "codex" and not (kind == "chatgpt" and t.get("isWork") is True):
                continue
            threads.append({"id": identifier(t["id"]), "source": kind, "title": safe_text(t.get("title"), 500),
                            "projectId": identifier(t["projectId"]) if t.get("projectId") else "",
                            "cwd": safe_text(t.get("cwd"), 2048), "updatedAt": stamp(t.get("updatedAt"))})
        used = {t["projectId"] for t in threads if t["source"] == "chatgpt"}
        projects = [p for p in projects if p["source"] == "codex" or p["id"] in used]
        ensure_private_directory(self.root)
        atomic_private_json(self.index, {"asOf": time.time(), "projects": projects, "threads": threads})
        return {"projects": len(projects), "threads": len(threads)}

    def cards(self, key, source):
        """Каждый запрос перечитывает текущий разрешённый каталог."""
        source_name(source)
        index = read_private_json(self.index)
        rows = [p for p in index[key] if p["source"] == source]
        if key == "projects" and source == "codex":
            known = {p["id"] for p in rows}
            labels_file = self.root / "project-labels.private.json"
            labels = read_private_json(labels_file) if labels_file.exists() else {}
            for card in index["threads"]:
                pid, cwd = card["projectId"], card["cwd"]
                if card["source"] == source and pid and pid not in known and ntpath.isabs(cwd):
                    known.add(pid)
                    rows.append({"id": pid, "source": source, "cwd": cwd,
                                 "name": labels.get(pid) or ntpath.basename(ntpath.normpath(cwd)) or cwd})
        return rows, index["asOf"]

    def known(self, thread_id, source):
        """Принимает ID только из разрешённого источника текущего каталога."""
        identifier(thread_id)
        rows, _ = self.cards("threads", source)
        for row in rows:
            if row["id"] == thread_id:
                return row
        raise DesktopError("thread_not_in_desktop_list")

    def import_page(self, data):
        """Импортирует одну выдачу публичного read_thread, отбрасывая инструменты и контекст."""
        source, thread = source_name(data["source"]), identifier(data["threadId"])
        self.known(thread, source)
        messages = []
        for row in data["messages"]:
            if row.get("role") not in ("user", "assistant") or not isinstance(row.get("text"), str):
                continue
            message_id = hashlib.sha256(row["id"].encode("utf-8")).hexdigest()
            messages.append({"id": message_id, "role": row["role"],
                             "text": safe_text(row["text"], 24000), "createdAt": stamp(row.get("createdAt"))})
        atomic_private_json(self.root / f"{source}-{thread}.private.json",
                            {"messages": messages, "asOf": time.time(), "limited": data.get("limited") is True})
        return {"messages": len(messages)}

    def page(self, thread, source):
        """Возвращает только проверенный снимок выбранного чата; отсутствие выдачи — явная ошибка."""
        card = self.known(thread, source)
        path = self.root / f"{source}-{thread}.private.json"
        if not path.exists():
            raise DesktopError("windows_history_not_synchronized")
        page = read_private_json(path)
        return {"thread": card, "messages": page["messages"], "asOf": page["asOf"], "snapshot": True,
                "limited": page["limited"], "hasMore": False, "nextCursor": None, "pendingInputs": [],
                "approvalsSupported": False}
