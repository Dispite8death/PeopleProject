"""Принимает ввод с телефона, пока отдельное соединение передаёт страницы истории."""

from concurrent.futures import ThreadPoolExecutor
import time

from agent import Agent
from relay_client import RelayError
from windows_relay import WindowsRelay


class WindowsAgent(Agent):
    """Журналом владеет главный поток. Фоновый поток отправляет только уже готовые ответы чтения."""

    def __init__(self, config, adapter):
        super().__init__(config, adapter, WindowsRelay(config))
        self.reader = WindowsRelay(config)
        self.worker = ThreadPoolExecutor(max_workers=1, thread_name_prefix="panel-read")
        self.sending = {}
        self.retry_reads = 0

    def acknowledge_pending(self):
        """Подтверждает доставленные записи, не повторяя действия Desktop при сбое сети."""
        for identity, future in list(self.sending.items()):
            if future.done():
                del self.sending[identity]
                try:
                    future.result()
                except RelayError:
                    self.retry_reads = time.monotonic() + 2
                else:
                    self.ledger.acknowledged(identity)
        for identity, envelope in self.ledger.pending():
            result = envelope["result"]
            reading = any(k in result for k in ("projects", "threads", "messages", "unchanged", "directories"))
            if reading:
                if identity not in self.sending and len(self.sending) < 2 and time.monotonic() >= self.retry_reads:
                    self.sending[identity] = self.worker.submit(self.reader.acknowledge, envelope)
            else:
                self.relay.acknowledge(envelope)
                self.ledger.acknowledged(identity)

    def cycle(self):
        """Приоритет ввода в полученной пачке. Успешный poll сам обновляет присутствие хоста."""
        self.acknowledge_pending()
        jobs = self.relay.poll().get("jobs")
        if not isinstance(jobs, list) or len(jobs) > 5 or not all(isinstance(j, dict) for j in jobs):
            raise RelayError("invalid_job_list")
        for job in sorted(jobs, key=lambda j: j.get("kind") not in ("message", "register_project", "new_thread")):
            self.process(job)
            self.acknowledge_pending()
        if not self.last_heartbeat or time.monotonic() - self.last_heartbeat >= 60:
            self.relay.heartbeat(self.name, self.capabilities)
            self.last_heartbeat = time.monotonic()
        return len(jobs)

    def close(self):
        """Дожидается активного подтверждения. Незавершённые квитанции сохраняются при остановке."""
        try:
            self.worker.shutdown(wait=True)
            for identity, future in self.sending.items():
                if future.exception() is None:
                    self.ledger.acknowledged(identity)
        finally:
            self.reader.connection.close()
            self.relay.connection.close()
            super().close()
