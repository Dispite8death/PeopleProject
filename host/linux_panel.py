"""Адаптер Linux Desktop с адресной отправкой, выбором модели и быстрым чтением для общей панели."""

from copy import copy
import subprocess
import time

from desktop_adapter import source_value, status_value
from desktop_transport import DesktopError
from linux_history import LinuxHistory
from linux_proxy import LinuxProxy
from windows_models import catalog, supported_levels


class Choices:
    """Кеширует только открытые модели и пересечение уровней CLI со схемой текущего Desktop."""

    def __init__(self, native):
        self.native = native
        self.rows = []
        self.expires = 0

    def read(self):
        """Ошибка каталога скрывает выбор модели. Базовая отправка остаётся независимой."""
        if time.monotonic() >= self.expires:
            try:
                self.rows = catalog(self.native, supported_levels(self.native))
            except (DesktopError, OSError, ValueError, AttributeError, TypeError, KeyError, subprocess.TimeoutExpired):
                self.rows = []
            self.expires = time.monotonic() + (300 if self.rows else 45)
        return self.rows

    def validate(self, value):
        """Проверяет одну пару перед записью и переводит effort в поле thinking Desktop."""
        if not isinstance(value, dict) or set(value) != {"model", "effort"}:
            raise DesktopError("thread_effort_unavailable")
        model, effort = value["model"], value["effort"]
        if not any(row["model"] == model and effort in row["levels"] for row in self.read()):
            raise DesktopError("thread_effort_unavailable")
        if effort not in supported_levels(self.native):
            raise DesktopError("thread_effort_unavailable")
        return {"model": model, "thinking": effort}


def receipt(result, thread, requested):
    """Не выводит текст ответа инструмента. Подтверждение приёма само по себе не доказывает запуск."""
    if (not isinstance(result, dict) or result.get("threadId", thread) != thread or result.get("error")
            or any(result.get(k) is False for k in ("success", "accepted", "sent"))
            or result.get("status") in ("error", "failed", "rejected", "uncertain")):
        raise DesktopError("delivery_uncertain")
    if (result.get("threadId") != thread and not any(result.get(k) is True for k in
            ("accepted", "success", "sent", "queued", "steered"))):
        raise DesktopError("delivery_uncertain")
    flags = {k: True for k in ("queued", "steered") if result.get(k) is True}
    if len(flags) > 1:
        raise DesktopError("delivery_uncertain")
    if requested:
        flags["modelRequested"] = True
    return {"threadId": thread, "accepted": True, **flags}


class LinuxPanel(LinuxHistory):
    """Базовый путь для Codex и ChatGPT ведёт в уже работающий Desktop без команды queue."""

    def __init__(self, native, config):
        super().__init__(native)
        self.models = Choices(native)
        self.proxy = LinuxProxy(native)
        if native.allow_mutations and config.get("sharedDesktopProxy", True) is True:
            self.proxy.check()

    def reading_copy(self):
        """Разделяет кеши страниц и списков. Справочник моделей общий, у чтения отдельный клиент."""
        other = copy(self)
        other.desktop = copy(self.desktop)
        other.desktop.allow_mutations = False
        other.thread_cache = {}
        other.project_cache = {}
        return other

    def choices(self):
        """Модели доступны только для разрешённого оператором ввода, включая чтение в отдельном потоке."""
        return self.models.read() if self.models.native.allow_mutations else []

    def extra_capabilities(self):
        """Включает расширения по результату локальной проверки до объявления на сервере."""
        result = ["model_choice"] if self.choices() else []
        if self.desktop.allow_mutations and self.proxy.available():
            result.append("direct_turns")
        return result

    def projects(self, source="codex"):
        """Прикладывает индекс только целиком. windowsPanel означает совместимость с развёрнутым UI."""
        page = super().projects(source)
        index = self.threads(source=source)
        if not index["nextCursor"]:
            page["threadIndex"] = index
        return {**page, "windowsPanel": True, "linuxPanel": True, "fastHistory": True,
                "newThreadSupported": source == "codex" and self.models.native.allow_mutations}

    def _known_thread(self, thread_id, source="codex"):
        """Ищет ID в свежей странице. Медленный список закреплённых нужен только при промахе."""
        source_value(source)
        if not isinstance(thread_id, str) or not thread_id:
            raise DesktopError("invalid_thread_id")
        cached = self.thread_cache.get((source, thread_id), {})
        cursor = cached.get("_listingCursor")
        params = {"mode": "history", "source": source, "limit": 50}
        for position in ([cursor, None] if cursor else [None]):
            args = {**params, **({"cursor": position} if position else {})}
            found = self.desktop.call("list_threads", args)
            for row in found.get("threads", []):
                if row.get("kind") == source and row.get("id") == thread_id:
                    return row
        if source == "codex":
            recent = self.desktop.call("list_threads", {"mode": "recent", "limit": 1})
            for row in recent.get("pinnedThreads", []):
                if row.get("kind") == source and row.get("id") == thread_id:
                    return row
        raise DesktopError("thread_not_in_desktop_list")

    def message(self, thread_id, text, request_id, source="codex", preference=None):
        """Одна запись в выбранный чат. Уточнение активного хода не меняет его модель."""
        if not self.desktop.allow_mutations:
            raise DesktopError("mutation_disabled")
        self._validate_prompt(text, request_id)
        if "\x00" in text:
            raise DesktopError("invalid_prompt")
        known = self._known_thread(thread_id, source)
        params = {"threadId": thread_id, "prompt": text}
        if source == "codex" and known.get("hostId"):
            params["hostId"] = known["hostId"]
        if preference is not None:
            if source != "codex":
                raise DesktopError("thread_effort_unavailable")
            if status_value(known.get("status")) in ("active", "running", "inProgress"):
                raise DesktopError("effort_requires_new_turn")
            params.update(self.models.validate(preference))
        try:
            if (source == "codex" and known.get("hostId") == "local" and preference is None
                    and self.proxy.available()):
                direct = self.proxy.message(thread_id, text)
                if direct is not None:
                    return direct
            result = self.desktop.call("send_message_to_thread", params, request_id)
            return receipt(result, thread_id, preference is not None)
        finally:
            if source == "codex":
                self.recent_input.mark(thread_id)

    def dispatch(self, kind, payload, request_id=None):
        """Передаёт настройку только с этим сообщением. Файлы к этому моменту уже обработаны Inbox."""
        if kind == "message" and not payload.get("attachmentIds"):
            source = source_value(payload.get("source", "codex"))
            if "reasoning" in payload and payload["reasoning"] is None:
                raise DesktopError("thread_effort_unavailable")
            return self.message(payload.get("threadId"), payload.get("text"), request_id,
                                source, payload.get("reasoning"))
        return super().dispatch(kind, payload, request_id)
