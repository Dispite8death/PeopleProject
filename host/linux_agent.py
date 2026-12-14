"""Linux-агент с раздельными каналами чтения Desktop, передачи истории и ввода пользователя."""

from concurrent.futures import ThreadPoolExecutor

from relay_client import RelayError, identifier
from windows_agent import WindowsAgent


class LinuxAgent(WindowsAgent):
    """Общая с Windows доставка HTTPS. Только основной поток меняет журнал и отправляет команды."""

    fast_poll = True

    def __init__(self, config, adapter):
        super().__init__(config, adapter)
        self.view = adapter.reading_copy()
        self.reads = {}
        self.pool = ThreadPoolExecutor(max_workers=1, thread_name_prefix="linux-history")

    def poll_delay(self, count):
        """Быстро передаёт готовые страницы. Когда запросов нет, снижает частоту обращений."""
        return 0.15 if count or self.reads or self.sending else 0.7

    def process(self, job):
        """Берёт долговечную квитанцию до постановки чтения. Запись не ждёт загрузки истории."""
        if not isinstance(job, dict) or job.get("kind") not in ("thread", "threads", "projects"):
            return super().process(job)
        identity = identifier(job.get("id"))
        payload = job.get("payload")
        if not isinstance(payload, dict):
            raise RelayError("invalid_job")
        if not self.ledger.claim(job):
            return
        if len(self.reads) >= 10:
            self.ledger.finish(identity, "failed", {}, "too_many_reads")
            return
        self.reads[identity] = self.pool.submit(self.read, job["kind"], payload, identity)

    def read(self, kind, payload, identity):
        """Возвращает результат и подсказки пагинации. Для записи принадлежность проверяется заново."""
        outcome = self.execute(kind, payload, identity, self.view)
        hints = {}
        if outcome[0] == "delivered" and kind in ("projects", "threads"):
            hints = {key: {"_listingCursor": row.get("_listingCursor")}
                     for key, row in self.view.thread_cache.items()}
        return outcome, hints

    def collect(self):
        """Завершает чтение в основном потоке. В кеш отправки не копирует текст и статус чата."""
        for identity, future in list(self.reads.items()):
            if not future.done():
                continue
            del self.reads[identity]
            try:
                outcome, hints = future.result()
                self.adapter.thread_cache.update(hints)
            except Exception:
                outcome = ("failed", {}, "local_processing_failed")
            self.ledger.finish(identity, *outcome)

    def acknowledge_pending(self):
        """Повтору подлежит только ACK. Зависшее чтение не блокирует квитанцию об отправке."""
        self.collect()
        super().acknowledge_pending()

    def close(self):
        """Сохраняет уже начатые чтения до закрытия журнала. Не запускает новых записей в Desktop."""
        try:
            self.pool.shutdown(wait=True)
            self.collect()
            if not self.stopping:
                super().acknowledge_pending()
        finally:
            super().close()
