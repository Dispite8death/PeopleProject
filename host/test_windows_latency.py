"""Проверяет независимую доставку ввода и загрузку первой страницы без изображений."""

import threading
import unittest
from unittest.mock import patch

import test_windows_events as fixtures
from windows_history_delivery import history
from windows_agent import WindowsAgent
from test_agent import configuration
from tempfile import TemporaryDirectory


class TimingTests(unittest.TestCase):
    def test_page_revision_includes_new_events(self):
        fixtures.EventTests.setUp(self)
        self.events.receive(self.event)
        card = self.catalog.known(self.chat, "codex")
        first = history(self.events, card, "w-text")
        self.assertEqual(history(self.events, card, first["revision"]), {"revision":first["revision"], "unchanged":True})
        self.events.receive({**self.event, "prompt":"следующий запрос"})
        current = history(self.events, card, first["revision"])
        self.assertNotEqual(current["revision"], first["revision"])
        self.assertEqual(current["messages"][-1]["text"], "следующий запрос")

    def test_slow_history_ack_does_not_hold_message_receipt(self):
        queued, started, release = [], threading.Event(), threading.Event()
        class Control:
            def poll(self):
                return {"jobs": queued.pop(0)}
            def heartbeat(self, *_): pass
            def acknowledge(self, receipt): delivered.append(receipt["requestId"])
            @property
            def connection(self): return self
            def close(self): pass
        class Reader(Control):
            def acknowledge(self, _):
                started.set()
                if not release.wait(5):
                    raise AssertionError("read blocked control")
        delivered = []
        with TemporaryDirectory() as d, patch("windows_agent.WindowsRelay", side_effect=[Control(),Reader()]):
            agent = WindowsAgent(configuration(d, True), object())
            try:
                def finish(job):
                    if agent.ledger.claim(job):
                        result = {"messages":[]} if job["kind"] == "thread" else {"accepted":True}
                        agent.ledger.finish(job["id"], "delivered", result)
                queued.append([{"id":"history","kind":"thread","payload":{}}])
                with patch.object(agent, "process", side_effect=finish):
                    agent.cycle()
                    self.assertTrue(started.wait(1))
                    queued.append([{"id":"input","kind":"message","payload":{}}])
                    agent.cycle()
                    self.assertEqual(delivered, ["input"])
            finally:
                release.set()
                agent.close()
