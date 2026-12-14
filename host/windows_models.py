"""Выбор модели для одного явного сообщения владельца через уже работающий Desktop."""

import json
import os
from pathlib import Path
import re
import subprocess
import time
from uuid import UUID

from desktop_paths import resolve_layout
from desktop_transport import DesktopError, NativeDesktop
from private_files import read_private_json
from windows_package import require_cli_version

LEVELS = ("none", "minimal", "low", "medium", "high", "xhigh", "max", "ultra")
TOOL = "send_message_to_thread"
UNAVAILABLE = "model_connection_unavailable"


class ModelDesktop(NativeDesktop):
    """Отдельная версия и минимальный набор команд. Остальные адаптеры сохраняют свои проверки."""
    VERSION = "codex-cli 0.177.4"
    READ_TOOLS = frozenset(("list_projects",))
    WRITE_TOOLS = frozenset((TOOL,))

    def supported(self):
        """Возвращает проверенные уровни текущего Desktop."""
        return supported_levels(self)


def supported_levels(client):
    """Сверяет версию, процесс и схему единственного разрешённого метода записи."""
    client.verify()
    listing = client._rpc("tools/list", {"threadStartKind": "all"}, writing=False)
    matches = [item for item in listing["tools"] if item.get("name") == TOOL]
    if len(matches) != 1 or matches[0].get("namespace") != "codex_app":
        raise DesktopError(UNAVAILABLE)
    schema = matches[0]["inputSchema"]
    fields = schema["properties"]
    if (set(schema["required"]) != {"threadId", "prompt"} or
            any(fields[k]["type"] != "string" for k in ("threadId", "prompt", "model", "thinking"))):
        raise DesktopError(UNAVAILABLE)
    levels = fields["thinking"]["enum"]
    if not isinstance(levels, list) or not any(v in levels for v in LEVELS):
        raise DesktopError(UNAVAILABLE)
    return [v for v in LEVELS if v in levels]


def descriptor(config):
    """Путь указывает только на приватный каталог агента. Ввод веб-клиента не используется."""
    return Path(config["stateDirectory"]) / "model-desktop.private.json"


def checked_layout(config):
    """Ограничивает подключение проверенной установкой Windows с включённой отправкой."""
    if (os.name != "nt" or config.get("windowsBackend") != "web-panel" or config.get("allowWrites") is not True
            or config.get("nativeCodexQueue") is not True or config.get("sharedDesktopProxy")):
        raise DesktopError(UNAVAILABLE)
    files = resolve_layout({"appRoot": config["windowsAppRoot"]}, platform="win32", environ={})
    require_cli_version(files["cliPath"], ModelDesktop.VERSION)
    return files


def filter_models(rows, supported):
    """Из каталога оставляет только открытые модели и поддерживаемые плагином уровни."""
    result = {}
    for row in rows:
        name = row.get("slug")
        if (row.get("visibility") != "list" or not isinstance(name, str)
                or not re.fullmatch(r"[a-z0-9][a-z0-9._-]{0,95}", name)):
            continue
        levels = [item.get("effort") for item in row.get("supported_reasoning_levels", [])]
        valid = [level for level in LEVELS if level in supported and level in levels]
        if valid:
            default = row.get("default_reasoning_level")
            result[name] = {"model": name, "levels": valid, "default": default if default in valid else ""}
    return list(result.values())[:64]


def catalog(client, levels=None):
    """Получает список из CLI без вызова модели. Сырые инструкции каталога никуда не передаёт."""
    supported = client.supported() if levels is None else levels
    process = subprocess.run([client.context["cliPath"], "debug", "models"], stdin=subprocess.DEVNULL,
                             capture_output=True, timeout=12, creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0))
    if process.returncode:
        raise DesktopError(UNAVAILABLE)
    raw = json.loads(process.stdout)
    return filter_models(raw["models"] if isinstance(raw, dict) else raw, supported)


class ModelSender:
    """Проверенное подключение действует только до смены процесса Desktop или его файлов."""

    def __init__(self, client):
        self.client = client
        self.expires = 0
        self.models = []

    @classmethod
    def load(cls, config):
        """Устаревшее подключение не должно останавливать обычную очередь и чтение истории."""
        try:
            if not descriptor(config).is_file():
                return None
            files = checked_layout(config)
            context = read_private_json(descriptor(config))
            caller = context["callerThreadId"]
            if (context["platform"] != "win32" or str(UUID(caller)) != caller
                    or any(context.get(k) != v for k, v in files.items())):
                return None
            return cls(ModelDesktop(context, allow_mutations=True))
        except (OSError, KeyError, TypeError, ValueError, AttributeError, DesktopError, subprocess.TimeoutExpired):
            return None

    def choices(self):
        """Кеширует каталог в памяти. Сбой убирает варианты, но оставляет обычный режим."""
        if time.monotonic() >= self.expires:
            try:
                self.models = catalog(self.client)
            except (OSError, KeyError, TypeError, ValueError, AttributeError, DesktopError, subprocess.TimeoutExpired):
                self.models = []
            self.expires = time.monotonic() + (300 if self.models else 45)
        return self.models

    def send(self, thread, prompt, preference, request_id):
        """При явном выборе вызывает Desktop один раз. Никогда не переотправляет через очередь."""
        try:
            if str(UUID(thread)) != thread:
                raise ValueError()
        except (TypeError, AttributeError, ValueError):
            raise DesktopError("invalid_thread_id") from None
        if not request_id or not isinstance(prompt, str) or not prompt.strip() or len(prompt) > 32000 or "\x00" in prompt:
            raise DesktopError("invalid_prompt")
        if not isinstance(preference, dict) or set(preference) != {"model", "effort"}:
            raise DesktopError("thread_effort_unavailable")
        model, effort = preference["model"], preference["effort"]
        if not any(row["model"] == model and effort in row["levels"] for row in self.choices()):
            raise DesktopError("thread_effort_unavailable")
        try:
            if effort not in self.client.supported():
                raise DesktopError(UNAVAILABLE)
        except (OSError, KeyError, TypeError, ValueError, AttributeError, DesktopError, subprocess.TimeoutExpired):
            self.models, self.expires = [], 0
            raise DesktopError(UNAVAILABLE) from None
        args = {"threadId": thread, "prompt": prompt, "model": model, "thinking": effort}
        result = self.client.call(TOOL, args, request_id)
        if (not isinstance(result, dict) or not result or result.get("threadId", thread) != thread
                or result.get("accepted") is False or result.get("success") is False or result.get("error")):
            raise DesktopError("delivery_uncertain")
        return {"threadId": thread, "accepted": True, "modelRequested": True}
