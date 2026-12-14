#!/usr/bin/env python3
"""Личный исходящий агент relay: работает только с уже открытым Codex desktop."""

import argparse
import json
import os
import random
import signal
import time
from pathlib import Path

from desktop_adapter import configured_adapter
from desktop_transport import DesktopError
from inbox import Inbox
from ledger import Ledger
from project_registry import ProjectRegistry
from relay_client import RelayClient, RelayError, identifier, private_json
from instance_lock import InstanceLock


FIELDS = {
    "projects": {"source"}, "threads": {"projectId", "source", "cursor"},
    "thread": {"threadId", "cursor", "source"},
    "message": {"threadId", "text", "attachmentIds", "requestId", "source", "reasoning"},
    "new_thread": {"projectId", "text", "attachmentIds", "requestId", "source"},
    "project_dirs": {"source"},
    "register_project": {"source", "directoryName", "mode", "requestId"},
}


class Agent:
    """Последовательный single-instance обработчик; никакого shell или произвольного RPC."""

    def __init__(self, config, adapter, relay=None):
        """Принимает настройки администратора; секретный token не попадает в журнал/ошибки."""
        self.config, self.adapter = config, adapter
        self.relay = relay or RelayClient(config)
        self.host_id = identifier(config.get("hostId"))
        self.name = config.get("hostName", "Личный компьютер")
        if not isinstance(self.name, str) or not 0 < len(self.name) <= 100:
            raise RelayError("invalid_host_name")
        if not isinstance(config.get("allowWrites", False), bool):
            raise RelayError("invalid_write_setting")
        if not isinstance(config.get("allowProjectRegistration", False), bool):
            raise RelayError("invalid_project_registration_setting")
        self.allow_writes = config.get("allowWrites", False)
        self.directory = Path(config["stateDirectory"])
        if not self.directory.is_absolute():
            raise RelayError("absolute_state_directory_required")
        self._lock()
        try:
            self.ledger = Ledger(self.directory, self.host_id)
            self.inbox = Inbox(self.directory)
        except BaseException:
            self.lock_file.close()
            raise
        self.last_heartbeat = 0
        self.stopping = False

    def _lock(self):
        """OS-lock берётся ДО recovery receipts; Windows не импортирует fcntl."""
        try:
            self.lock_file = InstanceLock(self.directory)
        except OSError as error:
            code = 'agent_already_running' if str(error) == 'agent_already_running' else 'unsafe_state_directory'
            raise RelayError(code) from None

    @property
    def capabilities(self):
        """Панель получает write-capabilities только при локальном allowWrites=true."""
        if hasattr(self.adapter, "panel_capabilities"):
            return self.adapter.panel_capabilities()
        values = ["projects", "threads", "thread", "chatgpt_threads", "chatgpt_thread"]
        if os.name != 'nt':
            values.append('project_dirs')
        if self.allow_writes:
            values += ["message", "new_thread", "uploads", "chatgpt_message"]
            if hasattr(self.adapter, "extra_capabilities"):
                values.extend(self.adapter.extra_capabilities())
            if os.name != 'nt' and self.config.get("allowProjectRegistration") is True:
                values.append("register_project")
        return values

    def cycle(self):
        """ACK retry → heartbeat → poll → durable claim → desktop → durable result → ACK."""
        self.acknowledge_pending()
        if not self.last_heartbeat or time.monotonic() - self.last_heartbeat >= 20:
            self.relay.heartbeat(self.name, self.capabilities)
            self.last_heartbeat = time.monotonic()
        jobs = self.relay.poll().get("jobs")
        if not isinstance(jobs, list) or len(jobs) > 5:
            raise RelayError("invalid_job_list")
        for job in jobs:
            self.process(job)
        self.acknowledge_pending()
        return len(jobs)

    def process(self, job):
        """После claim даже при crash запись не повторится; файлы не запускаются."""
        if not isinstance(job, dict):
            raise RelayError("invalid_job")
        identity = identifier(job.get("id"))
        kind, payload = job.get("kind"), job.get("payload")
        if not isinstance(kind, str) or not isinstance(payload, dict):
            raise RelayError("invalid_job")
        if not self.ledger.claim(job):
            return
        self.ledger.finish(identity, *self.execute(kind, payload, identity))

    def execute(self, kind, payload, identity, reader=None):
        """Выполняет проверенное задание без доступа к журналу. Отдельный клиент разрешён только для чтения."""
        writing = kind in ("message", "new_thread", "register_project")
        try:
            self.validate(kind, payload, identity)
            if "reasoning" in payload and (payload.get("source") != "codex" or kind != "message"
                    or not {"direct_turns", "model_choice"}.intersection(self.capabilities)):
                raise DesktopError("thread_effort_unavailable")
            panel_project = kind == "register_project" and hasattr(self.adapter, "panel_capabilities")
            if writing and not self.allow_writes and not panel_project:
                raise DesktopError("mutation_disabled")
            if kind == "register_project" and self.config.get("allowProjectRegistration") is not True:
                raise DesktopError("project_registration_disabled")
            if hasattr(self.adapter, "panel_capabilities") and kind in ("message", "new_thread"):
                capability = "chatgpt_message" if payload.get("source") == "chatgpt" else kind
                if capability not in self.capabilities or (payload.get("attachmentIds") and "uploads" not in self.capabilities):
                    raise DesktopError("windows_live_operation_unavailable")
            if kind in ("message", "new_thread"):
                payload = self.inbox.prompt(self.relay, payload)
            if reader is not None:
                if kind not in ("projects", "threads", "thread"):
                    raise DesktopError("mutation_disabled")
                result = reader.dispatch(kind, payload, identity)
            else:
                result = self.dispatch(kind, payload, identity)
            if len(json.dumps(result, ensure_ascii=False).encode()) > 3 * 1024 * 1024:
                raise DesktopError("delivery_uncertain" if writing else "result_too_large")
            return "delivered", result
        except (DesktopError, RelayError) as error:
            uncertain = error.code == "delivery_uncertain"
            return "uncertain" if uncertain else "failed", {}, error.code
        except Exception:
            return ("uncertain" if writing else "failed", {},
                    "delivery_uncertain" if writing else "local_processing_failed")

    @staticmethod
    def validate(kind, payload, request_id):
        """Никакой remote-config, пути назначения или неизвестные поля не принимаются."""
        if kind not in FIELDS or set(payload) - FIELDS[kind]:
            raise RelayError("unsupported_job_fields")
        if payload.get("source", "codex") not in ("codex", "chatgpt"):
            raise RelayError("unsupported_chat_source")
        if kind in ("project_dirs", "register_project") and payload.get("source", "codex") != "codex":
            raise RelayError("project_source_must_be_codex")
        if payload.get("source") == "chatgpt":
            if kind == "new_thread":
                raise RelayError("ordinary_chatgpt_create_unavailable")
            if payload.get("attachmentIds"):
                raise RelayError("chatgpt_uploads_not_supported")
        if "cursor" in payload and (not isinstance(payload["cursor"], str) or not 0 < len(payload["cursor"]) <= 4096):
            raise RelayError("invalid_cursor")
        for field in ("threadId", "projectId"):
            if field in payload:
                identifier(payload[field])
        if "requestId" in payload and payload["requestId"] != request_id:
            raise RelayError("request_id_mismatch")
        if "text" in payload and (not isinstance(payload["text"], str) or len(payload["text"]) > 32000):
            raise RelayError("invalid_prompt")

    def dispatch(self, kind, payload, request_id):
        """Только два проектных действия используют локальный конфиг baseDirectory, а не путь из UI."""
        if hasattr(self.adapter, "panel_capabilities"):
            return self.adapter.dispatch(kind, payload, request_id)
        if kind in ("project_dirs", "register_project"):
            if os.name == 'nt':
                raise DesktopError('project_registration_disabled')
            registry = ProjectRegistry(self.config, self.adapter)
            if kind == "project_dirs":
                return registry.directories()
            return registry.register(payload.get("directoryName"), payload.get("mode"))
        return self.adapter.dispatch(kind, payload, request_id)

    def acknowledge_pending(self):
        """Повторяет только сообщение о результате, никогда команду в Codex."""
        for identity, envelope in self.ledger.pending():
            self.relay.acknowledge(envelope)
            self.ledger.acknowledged(identity)

    def run(self):
        """1–3 секунды между poll; при недоступности исходящей сети backoff не больше 30s."""
        failures = 0
        while not self.stopping:
            try:
                count = self.cycle()
                failures = 0
            except (DesktopError, RelayError, OSError):
                failures += 1
            delay = min(30, 2 ** min(failures, 5)) if failures else random.uniform(1, 3)
            if not failures and getattr(self, "fast_poll", False):
                delay = self.poll_delay(count)
            deadline = time.monotonic() + delay
            while not self.stopping and time.monotonic() < deadline:
                time.sleep(min(0.5, max(0, deadline - time.monotonic())))

    def close(self):
        """Закрывает собственные journal/lock; desktop, сеть и пользовательские чаты не останавливает."""
        try:
            self.ledger.close()
        finally:
            self.lock_file.close()


def configured_agent(config):
    """Подключает постоянный HTTPS для новых панелей Windows и Linux."""
    adapter = configured_adapter(config)
    if os.name == "nt" and config.get("windowsBackend") == "web-panel":
        from windows_agent import WindowsAgent
        return WindowsAgent(config, adapter)
    if hasattr(adapter, "reading_copy"):
        from linux_agent import LinuxAgent
        return LinuxAgent(config, adapter)
    return Agent(config, adapter)


def main():
    """Запуск из приватного JSON. --once полезен только для явно контролируемой проверки."""
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--config", required=True)
    parser.add_argument("--once", action="store_true")
    arguments = parser.parse_args()
    if os.name != 'nt':
        os.umask(0o077)
    config = private_json(arguments.config)
    agent = configured_agent(config)
    def stop(_signum, _frame):
        agent.stopping = True
    signal.signal(signal.SIGTERM, stop)
    signal.signal(signal.SIGINT, stop)
    try:
        agent.cycle() if arguments.once else agent.run()
    finally:
        agent.close()


if __name__ == "__main__":
    try:
        main()
    except (DesktopError, RelayError) as error:
        print(json.dumps({"error": error.code}))
        raise SystemExit(1)
    except Exception:
        print('{"error":"local_startup_failed"}')
        raise SystemExit(1)
