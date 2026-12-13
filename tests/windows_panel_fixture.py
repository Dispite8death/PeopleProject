"""Тестовый HTTP-владелец, агент и штатная очередь. Сервис и профиль изолированы от рабочего ПК."""

from pathlib import Path
from unittest.mock import patch
import os
import gc
import time

from windows_agent import WindowsAgent
from private_files import atomic_private_json, ensure_private_directory
from test_service import ServiceTest
from windows_catalog import Catalog
from windows_panel import WindowsPanel


def through_panel(cli, thread, env, root):
    """Выбирает чат через HTTP и отправляет ровно один тестовый запрос; повтор POST сохраняет ID."""
    service = ServiceTest()
    service.setUp()
    try:
        service.enroll()
        state = root / "bridge"
        base = root / "ReposAI"
        for path in (state, base):
            ensure_private_directory(path)
        catalog = Catalog(state)
        catalog.import_index({"projects": [{"projectKind": "local", "projectId": "proj", "label": "Example",
                                            "path": str(root)}],
                              "threads": [{"kind": "codex", "id": thread, "projectId": "proj", "title": "Same chat"}]})
        atomic_private_json(catalog.root / "event-scope.private.json", {"threadIds": [thread], "projectIds": ["proj"]})
        config = {"stateDirectory": str(state), "baseDirectory": str(base), "windowsAppRoot": str(Path(cli).parents[1]),
                  "hostId": "test-host", "token": service.host_token, "testMode": True, "allowWrites": True,
                  "nativeCodexQueue": True, "relayOrigin": "http://127.0.0.1:" + str(service.http.server_port)}
        with patch.dict(os.environ, env, clear=True), patch("windows_pending.wake_thread",
                return_value={"wakeRequested": True}):
            agent = WindowsAgent(config, WindowsPanel(config))
            try:
                return select_and_send(service, agent, thread)
            finally:
                agent.close()
    finally:
        service.http.shutdown()
        service.http.server_close()
        service.thread.join(2)
        gc.collect()
        service.temp.cleanup()


def select_and_send(service, agent, thread):
    """Использует те же маршруты и защиту CSRF, что веб-интерфейс телефона."""
    def request(path, body=None):
        status, job = service.call(path, body)
        if status not in (200, 202):
            raise OSError("fixture_http_failed")
        agent.cycle()
        status, result = service.call("/api/requests/" + job["id"])
        deadline = time.monotonic() + 3
        while status == 200 and result["state"] == "running" and time.monotonic() < deadline:
            time.sleep(.02)
            status, result = service.call("/api/requests/" + job["id"])
        if status != 200 or result["state"] != "delivered":
            raise OSError("fixture_job_failed")
        return result["result"]
    projects = request("/api/projects?hostId=test-host&source=codex")["projects"]
    if not any(p["id"] == "proj" for p in projects):
        raise OSError("fixture_project_missing")
    cards = request("/api/threads?hostId=test-host&source=codex&projectId=proj")["threads"]
    if len(cards) != 1 or cards[0]["id"] != thread:
        raise OSError("fixture_thread_mismatch")
    body = {"hostId": "test-host", "source": "codex", "threadId": thread, "requestId": "fixture-request",
            "text": "fixture two", "attachmentIds": []}
    first = request("/api/messages", body)
    repeat = request("/api/messages", body)
    if first != repeat or not first.get("queued"):
        raise OSError("fixture_receipt_mismatch")
    return first
