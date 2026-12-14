"""Страницы Desktop Linux с отдельными курсорами ходов и фрагментов одного длинного ответа."""

import hashlib
import json
import re
import time
from threading import Lock
from collections import OrderedDict

from desktop_adapter import DesktopAdapter, status_value
from desktop_transport import DesktopError
from linux_signals import directory, watch
from windows_mode import public_mode


def latest(cursor):
    """Отличает команды кеша панели от непрозрачных курсоров более старых ходов."""
    return cursor in (None, "w-text") or bool(re.fullmatch(r"w-rev-[0-9a-f]{32}", cursor))


def compact(page, cursor):
    """Сравнивает только публичный JSON. Равная версия не требует второй передачи текста на VPS."""
    encoded = json.dumps(page, sort_keys=True, ensure_ascii=False, separators=(",", ":")).encode()
    revision = "w-rev-" + hashlib.sha256(encoded).hexdigest()[:32]
    if revision == cursor:
        return {"unchanged": True, "revision": revision}
    return {**page, "revision": revision}


class RecentInput:
    """Короткое окно свежести на чат. Потоки ввода и чтения разделяют только ID и время."""

    def __init__(self):
        self.until = OrderedDict()
        self.lock = Lock()

    def mark(self, thread_id):
        """Сразу после записи запрещает использовать старую версию, пока Desktop будит чат."""
        with self.lock:
            self.until[thread_id] = time.monotonic() + 30
            self.until.move_to_end(thread_id)
            if len(self.until) > 64:
                self.until.popitem(last=False)

    def active(self, thread_id):
        """Снимает ограничение по времени, даже если событие от Desktop пропущено."""
        with self.lock:
            if self.until.get(thread_id, 0) > time.monotonic():
                return True
            self.until.pop(thread_id, None)
            return False


class LinuxHistory(DesktopAdapter):
    """Хранит краткосрочно только отпечатки страниц. Чтение списка проверяет доступ при каждом запросе."""

    def __init__(self, desktop):
        super().__init__(desktop)
        self.signals = directory()
        self.revisions = OrderedDict()
        self.recent_input = RecentInput()

    def _fragments(self, params, turn):
        """Добавляет ранние элементы одного хода. Другой чат, цикл курсоров или чужой ход отклоняются."""
        cursor = turn.get("nextItemCursor")
        seen = set()
        while cursor:
            if not isinstance(cursor, str) or cursor in seen:
                raise DesktopError("invalid_item_cursor")
            if len(seen) >= 12:
                return True
            seen.add(cursor)
            args = {k: v for k, v in params.items() if k not in ("cursor", "turnLimit")}
            args["itemCursor"] = cursor
            chunk = self.desktop.call("read_thread", args)
            if (chunk.get("threadId") != params["threadId"] or not turn.get("id")
                    or chunk.get("turnId") != turn["id"] or not isinstance(chunk.get("items"), list)):
                raise DesktopError("thread_scope_mismatch")
            turn["items"] = chunk["items"] + turn["items"]
            cursor = chunk.get("nextItemCursor")
        return False

    def _read_thread(self, params, source):
        """Для крупного ответа уменьшает порцию без повторения записи. Пропуск отражает в DTO."""
        if source != "codex":
            return super()._read_thread(params, source)
        for turns, items, outputs in ((3, 100, True), (1, 32, True), (1, 100, False), (1, 16, False)):
            args = {**params, "turnLimit": turns, "itemLimit": items, "includeOutputs": outputs}
            try:
                raw = self.desktop.call("read_thread", args)
                if raw["thread"].get("kind") != "codex" or raw["thread"].get("id") != args["threadId"]:
                    raise DesktopError("thread_scope_mismatch")
                partial = False
                for turn in raw["turns"]:
                    partial |= self._fragments(args, turn)
                raw["_partial"] = partial
                return raw, not outputs
            except DesktopError as error:
                if error.code != "native_history_too_large" or items == 16:
                    raise

    def _history_fields(self, raw, source):
        """Режим берётся из этой же страницы, без общего изменяемого состояния между чатами."""
        if source != "codex":
            return {}
        item = raw["thread"]
        return {"savedMode": public_mode(item.get("model"), item.get("reasoningEffort")),
                "historyPartial": raw.get("_partial") is True}

    def thread(self, thread_id, cursor=None, source="codex"):
        """Возвращает историю выбранного чата. У активного чата всегда запрашивает свежий текст."""
        known = self._known_thread(thread_id, source)
        first = latest(cursor)
        args = {"threadId": thread_id, "turnLimit": 10, "includeOutputs": False, "maxOutputCharsPerItem": 20000}
        if source == "codex" and known.get("hostId"):
            args["hostId"] = known["hostId"]
        if not first:
            return self._page(known, {**args, "cursor": cursor}, source)
        if source != "codex":
            return compact(self._page(known, args, source), cursor)
        marker = watch(self.signals, thread_id)
        choices = self.choices()
        key = (marker, known.get("updatedAt"), known.get("model"), known.get("reasoningEffort"), choices)
        cached = self.revisions.pop(thread_id, None)
        idle = status_value(known.get("status")) == "idle" and not self.recent_input.active(thread_id)
        if (idle and marker and cached and cached[0] == key and cached[1] == cursor
                and time.monotonic() < cached[2]):
            self.revisions[thread_id] = cached
            return {"unchanged": True, "revision": cursor}
        page = self._page(known, args, source)
        mode = page["savedMode"] or public_mode(known.get("model"), known.get("reasoningEffort"))
        result = compact({**page, "savedMode": mode, "modelChoices": choices}, cursor)
        if (idle and marker and page["thread"]["status"] == "idle" and not page.get("historyPartial")
                and not self.recent_input.active(thread_id)):
            self.revisions[thread_id] = (key, result["revision"], time.monotonic() + 20)
            if len(self.revisions) > 32:
                self.revisions.popitem(last=False)
        return result
