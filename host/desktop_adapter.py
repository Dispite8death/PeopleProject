"""Безопасный DTO-адаптер живых Codex-чатов для личного relay-интерфейса."""

from __future__ import annotations

import math
import re
import sys
from desktop_transport import DesktopError, NativeDesktop
from linked_messages import linked_input, linked_input_missing


def configured_adapter(config):
    """Выбирает backend локального конфига при обоих способах запуска агента."""
    if sys.platform == "win32" and config.get("windowsBackend") == "web-panel":
        from windows_panel import WindowsPanel
        return WindowsPanel(config)
    from relay_client import private_json
    native = NativeDesktop(private_json(config["contextFile"]), config.get("allowWrites") is True)
    if sys.platform == "linux":
        native.verify()
        if native.version == NativeDesktop.LINUX_VERSION:
            from linux_panel import LinuxPanel
            return LinuxPanel(native, config)
    return DesktopAdapter(native)


def text_value(value, limit: int = 200000) -> str:
    """Возвращает только строку с ограничением длины, не сериализуя чужие объекты."""
    return value[:limit] if isinstance(value, str) else ""


def status_value(value) -> str:
    """Нормализует статус без выдачи внутренних activeFlags и служебных полей."""
    if isinstance(value, dict):
        value = value.get("type")
    return text_value(value, 100) or "unknown"


def timestamp(value):
    """UNIX seconds: Codex int, ChatGPT float; bool/NaN/объекты не выпускаются."""
    return value if type(value) in (int, float) and math.isfinite(value) else None


def source_value(value):
    """Один из двух явно поддержанных источников; отсутствие означает Codex."""
    if value not in ("codex", "chatgpt"):
        raise DesktopError("unsupported_chat_source")
    return value


class DesktopAdapter:
    """Личный desktop Codex/ChatGPT; только текст чата и проверенный linked-chat ввод."""

    def __init__(self, desktop: NativeDesktop):
        self.desktop = desktop
        self.project_cache = {}
        self.thread_cache = {}

    def projects(self, source="codex") -> dict:
        """Читает проекты нужного источника. Обычный ChatGPT отсюда не создаётся."""
        source_value(source)
        raw = self.desktop.call("list_projects", {})
        projects = []
        for key in list(self.project_cache):
            if key[0] == source:
                del self.project_cache[key]
        for p in raw.get("projects", []):
            if p.get("projectKind") != ("local" if source == "codex" else "chatgpt"):
                continue
            identity = text_value(p.get("projectId"), 512)
            if not identity:
                continue
            self.project_cache[(source, identity)] = p
            projects.append({"id": identity, "name": text_value(p.get("label"), 1000),
                             "cwd": text_value(p.get("path"), 4096)})
        return {"projects": projects, "newThreadSupported": source == "codex"}

    def threads(self, project_id=None, source="codex", cursor=None) -> dict:
        """Оба источника: history с cursor; на первой Codex-странице также все pinned."""
        source_value(source)
        if cursor is not None and (not isinstance(cursor, str) or not 0 < len(cursor) <= 4096):
            raise DesktopError("invalid_cursor")
        params = {"mode": "history", "source": source, "limit": 50}
        if cursor:
            params["cursor"] = cursor
        pinned = []
        if source == "codex" and cursor is None:
            recent = self.desktop.call("list_threads", {"mode": "recent", "limit": 1})
            pinned = recent.get("pinnedThreads", [])
        raw = self.desktop.call("list_threads", params)
        for key in list(self.thread_cache):
            if key[0] == source and self.thread_cache[key].get("_listingCursor") == cursor:
                del self.thread_cache[key]
        found = {}
        for item in pinned + raw.get("threads", []):
            if item.get("kind") != source:
                continue
            identity = text_value(item.get("id"), 512)
            if not identity:
                continue
            self.thread_cache[(source, identity)] = {**item, "_listingCursor": cursor}
            if project_id is None or item.get("projectId") == project_id:
                found[identity] = self._thread(item)
        return {"threads": list(found.values()), "limit": 50,
                "listingScope": "history-and-pinned" if source == "codex" else "history",
                "nextCursor": text_value(raw.get("nextCursor"), 4096) or None,
                "source": source, "newThreadSupported": source == "codex"}

    @staticmethod
    def _thread(item: dict) -> dict:
        """Публичная карточка без summary, preview и внутренних параметров модели."""
        return {"id": text_value(item.get("id"), 512),
                "source": item.get("kind") if item.get("kind") in ("codex", "chatgpt") else "codex",
                "title": text_value(item.get("title"), 2000),
                "projectId": text_value(item.get("projectId"), 512),
                "cwd": text_value(item.get("cwd"), 4096),
                "status": status_value(item.get("status")),
                "updatedAt": timestamp(item.get("updatedAt"))}

    def thread(self, thread_id: str, cursor: str | None = None, source="codex") -> dict:
        """Codex: 3 хода с linked-chat вводом; ChatGPT: 10 ходов без tool outputs."""
        known = self._known_thread(thread_id, source)
        params = {"threadId": thread_id, "turnLimit": 10, "includeOutputs": False,
                  "maxOutputCharsPerItem": 20000}
        if source == "codex" and known.get("hostId"):
            params["hostId"] = known["hostId"]
        if cursor is not None:
            params["cursor"] = cursor
        return self._page(known, params, source)

    def _page(self, known, params, source):
        """Проверяет принадлежность ответа выбранному чату и возвращает публичные реплики страницы."""
        thread_id = params["threadId"]
        raw, missing_linked = self._read_thread(params, source)
        item = raw.get("thread", {})
        if params.get("hostId") and item.get("hostId", params["hostId"]) != params["hostId"]:
            raise DesktopError("thread_scope_mismatch")
        if item.get("kind") != source or item.get("id") != thread_id:
            raise DesktopError("thread_scope_mismatch")
        page = raw.get("page", {})
        turns = list(raw.get("turns", []))
        if page.get("order") == "newest_first":
            turns.reverse()
        turns.sort(key=lambda turn: timestamp(turn.get("startedAt")) or 0)
        messages = []
        caller = (getattr(self.desktop, "context", {}).get("callerThreadId")
                  if source == "codex" and not missing_linked else None)
        for turn in turns:
            messages.extend(self._messages(turn, caller))
            missing_linked |= any(linked_input_missing(row, caller) for row in turn.get("items", []))
        return {"thread": self._thread({**known, **item}), "messages": messages,
                **self._history_fields(raw, source),
                "pendingInputs": [], "nextCursor": text_value(page.get("nextCursor"), 4096) or None,
                "hasMore": page.get("hasMore") is True,
                "approvalsSupported": False, "messageOrder": "oldest_first",
                "timestampUnit": "seconds", "missingLinkedMessages": missing_linked}

    def _history_fields(self, raw, source):
        """Дополнительные поля адаптера. Базовый контракт не раскрывает настройки Desktop."""
        return {}

    def _read_thread(self, params: dict, source: str) -> tuple[dict, bool]:
        """Повторяет только чтение при доказанном native-size лимите; cursor не меняет.

        Последний false/1 сохраняет обычную историю и помечает пропуск linked-ввода.
        Любая другая ошибка возвращается вызывающему коду без скрытого fallback.
        """
        if source != "codex":
            return self.desktop.call("read_thread", params), False
        for limit, include in ((3, True), (1, True), (1, False)):
            current = {**params, "turnLimit": limit, "includeOutputs": include}
            try:
                return self.desktop.call("read_thread", current), not include
            except DesktopError as error:
                if error.code != "native_history_too_large" or not include:
                    raise

    @staticmethod
    def _messages(turn: dict, linked_caller: str | None = None) -> list:
        """Возвращает user/assistant и только проверенный linked-ввод; прочие tools скрыты."""
        messages = []
        for item in turn.get("items", []):
            kind = item.get("type")
            origin = None
            if kind == "agentMessage":
                if (item.get("phase") not in (None, "commentary", "final_answer")
                        or item.get("channel") not in (None, "commentary", "final")
                        or item.get("recipient") not in (None, "all")):
                    continue
                role, text = "assistant", text_value(item.get("text"))
            elif kind == "userMessage":
                parts = item.get("content", [])
                text = "\n".join(text_value(p.get("text")) for p in parts
                                 if isinstance(p, dict) and p.get("type") in ("text", "inputText"))
                role = "user"
            elif kind == "functionCallOutput":
                text = linked_input(item, linked_caller)
                role, origin = "user", "linked_chat"
            else:
                continue
            if text:
                phase = item.get("phase") if kind == "agentMessage" else None
                messages.append({"id": text_value(item.get("id"), 512), "role": role,
                                 "text": text[:200000], "createdAt": timestamp(turn.get("startedAt")),
                                 **({"phase": phase} if phase else {}),
                                 **({"origin": origin} if origin else {})})
        return messages

    def _known_thread(self, thread_id: str, source="codex") -> dict:
        """Разрешает только ID из собственного свежего desktop-списка, без угадывания."""
        if not isinstance(thread_id, str) or not thread_id:
            raise DesktopError("invalid_thread_id")
        source_value(source)
        known = self.thread_cache.get((source, thread_id), {})
        listing_cursor = known.get("_listingCursor")
        self.threads(source=source, cursor=listing_cursor)
        known = self.thread_cache.get((source, thread_id))
        if known is None and listing_cursor is not None:
            self.threads(source=source)
            known = self.thread_cache.get((source, thread_id))
        if known is None:
            raise DesktopError("thread_not_in_desktop_list")
        return known

    def message(self, thread_id: str, text: str, request_id: str, source="codex") -> dict:
        """Передаёт явный human input только при внешнем opt-in NativeDesktop; не retry."""
        known = self._known_thread(thread_id, source)
        self._validate_prompt(text, request_id)
        params = {"threadId": thread_id, "prompt": text}
        if source == "codex" and known.get("hostId"):
            params["hostId"] = known["hostId"]
        self.desktop.call("send_message_to_thread", params, request_id)
        return {"threadId": thread_id, "accepted": True}

    def new_thread(self, project_id: str, text: str, request_id: str, source="codex") -> dict:
        """Создание разрешено только явной командой человека; только выбранный local-проект."""
        if source_value(source) != "codex":
            raise DesktopError("ordinary_chatgpt_create_unavailable")
        self.projects()
        if (source, project_id) not in self.project_cache:
            raise DesktopError("project_not_in_desktop_list")
        self._validate_prompt(text, request_id)
        target = {"type": "project", "projectId": project_id, "environment": {"type": "local"}}
        result = self.desktop.call("create_thread", {"prompt": text, "target": target}, request_id)
        identity = result.get("threadId")
        if not isinstance(identity, str) or not re.fullmatch(r"[A-Za-z0-9_-]{1,128}", identity):
            raise DesktopError("delivery_uncertain")
        return {"threadId": identity,
                "clientThreadId": text_value(result.get("clientThreadId"), 512) or None,
                "accepted": True}

    @staticmethod
    def _validate_prompt(text: str, request_id: str) -> None:
        """Ограничивает ввод человека; стабильный request_id сам по себе не даёт dedup API."""
        if not isinstance(text, str) or not text.strip() or len(text) > 100000:
            raise DesktopError("invalid_prompt")
        if not isinstance(request_id, str) or not request_id or len(request_id) > 200:
            raise DesktopError("invalid_request_id")

    def dispatch(self, kind: str, payload: dict, request_id: str | None = None) -> dict:
        """Контракт relay. Файлы должны быть отдельно безопасно скачаны агентом на ПК."""
        if payload.get("attachmentIds"):
            raise DesktopError("attachments_require_local_materialization")
        source = source_value(payload.get("source", "codex"))
        if kind == "projects":
            return self.projects(source)
        if kind == "threads":
            return self.threads(payload.get("projectId"), source, payload.get("cursor"))
        if kind == "thread":
            return self.thread(payload.get("threadId"), payload.get("cursor"), source)
        if kind == "message":
            return self.message(payload.get("threadId"), payload.get("text"), request_id, source)
        if kind == "new_thread":
            return self.new_thread(payload.get("projectId"), payload.get("text"), request_id, source)
        raise DesktopError("unsupported_job_kind")
