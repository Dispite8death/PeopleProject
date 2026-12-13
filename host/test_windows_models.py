"""Синтетическая проверка отправки с выбором модели без доступа к живому Desktop."""

import json
import time
import unittest
from unittest.mock import Mock, patch
from uuid import uuid4

from desktop_transport import DesktopError
import test_windows_events as fixtures
from windows_models import ModelDesktop, ModelSender, filter_models, TOOL
from windows_panel import WindowsPanel


def schema():
    """Возвращает искусственную схему метода отправки и публичные ограничения."""
    fields = {k: {"type": "string"} for k in ("model", "threadId", "prompt", "thinking")}
    fields["thinking"]["enum"] = ["low", "max", "ultra"]
    return {"tools": [{"name": TOOL, "namespace": "codex_app",
                       "inputSchema": {"properties": fields, "required": ["prompt", "threadId"]}}]}


class ModelTests(unittest.TestCase):
    def setUp(self):
        """Временный каталог содержит один локальный проект и разрешённый чат."""
        fixtures.EventTests.setUp(self)
        self.events.receive(self.event)
        self.panel = WindowsPanel.__new__(WindowsPanel)
        self.panel.catalog, self.panel.events = self.catalog, self.events
        self.panel.use_queue, self.panel.send_enabled, self.panel.proxy = True, True, None
        self.client = ModelDesktop({"callerThreadId": str(uuid4())}, True)
        self.sender = ModelSender(self.client)
        self.sender.models = [{"model": "beta", "levels": ["low", "max"], "default": "low"}]
        self.sender.expires = time.monotonic() + 5
        self.panel.model_sender = self.sender
        self.payload = {"threadId": self.chat, "source": "codex", "text": "пример",
                        "reasoning": {"model": "beta", "effort": "max"}}
        self.verify = self.enterContext(patch.object(self.client, "verify"))
        self.rpc = self.enterContext(patch.object(self.client, "_rpc"))
        self.queue = self.enterContext(patch("windows_pending.send"))
        self.addCleanup(self.queue.assert_not_called)

    def test_only_listed_compatible_pairs(self):
        """Скрытые, неподдерживаемые и произвольные записи отбрасываются."""
        row = {"slug": "beta", "visibility": "list", "default_reasoning_level": "low",
               "supported_reasoning_levels": [{"effort": s} for s in ("low", "hidden", "max", "ultra")]}
        rows = [row, {**row, "slug": "other", "visibility": "hide"}, {**row, "slug": "../bad"}]
        self.assertEqual(filter_models(rows, ["low", "max", "hidden"]), self.sender.models)

    def test_one_explicit_choice(self):
        """Проверяет точную передачу и отсутствие автоматического подтверждения или повтора."""
        self.rpc.side_effect = [schema(), {"success": True, "contentItems": [
            {"type": "inputText", "text": json.dumps({"threadId": self.chat, "accepted": True})}]}]
        result = self.panel.dispatch("message", self.payload, "request")
        self.assertEqual(result, {"accepted": True, "threadId": self.chat, "modelRequested": True})
        self.assertEqual(self.rpc.call_count, 2)
        method, args, writing = self.rpc.call_args.args
        self.assertTrue(writing)
        self.assertEqual((method, args["tool"]), ("tools/call", TOOL))
        self.assertEqual(args["arguments"], {"threadId": self.chat, "prompt": "пример",
                                             "model": "beta", "thinking": "max"})

    def test_no_fallback_on_lost_receipt_or_approval(self):
        """Неизвестный результат никогда не разрешает второй способ отправки."""
        self.rpc.side_effect = [schema(), {"success": False, "contentItems": []}]
        with self.assertRaisesRegex(DesktopError, "delivery_uncertain"):
            self.panel.dispatch("message", self.payload, "request")
        self.assertEqual(self.rpc.call_count, 2)

    def test_rejected_settings_never_reach_desktop(self):
        """Блокирует лишние поля, неправильные сочетания и неизвестные идентификаторы."""
        for change in ({"threadId": str(uuid4())}, {"reasoning": None}, {"reasoning": {"model": "beta"}},
                       {"reasoning": {"model": "beta", "effort": "ultra"}},
                       {"reasoning": {"model": "beta", "effort": "low", "sandbox": "ignored"}},
                       {"reasoning": {"model": "gamma", "effort": "low"}}):
            with self.subTest(change=change), self.assertRaises(DesktopError):
                self.panel.dispatch("message", {**self.payload, **change}, "req")
        with patch.object(self.events, "in_scope", return_value=False), self.assertRaises(DesktopError):
            self.panel.dispatch("message", self.payload, "req")
        self.rpc.assert_not_called()

    def test_connection_or_schema_change(self):
        """Перед отправкой повторно проверяет владельца и доступные поля."""
        self.rpc.return_value = {"tools": []}
        with self.assertRaisesRegex(DesktopError, "model_connection_unavailable"):
            self.panel.dispatch("message", self.payload, "req")
        self.rpc.assert_called_once_with("tools/list", {"threadStartKind": "all"}, writing=False)
        self.verify.side_effect = DesktopError("desktop_changed")
        self.assertEqual(self.sender.choices(), [])
        self.assertEqual(self.rpc.call_count, 1)

    def test_catalog_is_part_of_revision(self):
        """Обновление каталога тоже обновляет интерфейс при прежней истории."""
        payload = {"threadId": self.chat, "source": "codex", "cursor": "w-text"}
        first = self.panel.dispatch("thread", payload, "read")
        self.assertEqual(first["modelChoices"], self.sender.models)
        self.sender.models = []
        second = self.panel.dispatch("thread", {**payload, "cursor": first["revision"]}, "read")
        self.assertEqual(second["modelChoices"], [])
        self.assertNotEqual(first["revision"], second["revision"])
