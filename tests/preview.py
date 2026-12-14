#!/usr/bin/env python3
"""ТОЛЬКО loopback UI QA: настоящий relay backend, полностью синтетический desktop/владелец."""

import argparse
import base64
import json
import os
import sys
import tempfile
import threading
import time
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path[:0] = [str(ROOT / "server"), str(ROOT / "host")]
from agent import Agent
from api import Api
from auth import Auth
from broker import Broker
from config import Config
from http_server import server
from security import _hotp, hash_password, hash_token, new_token
from store import Store
from uploads import Uploads

USERNAME = "qa_owner"
PASSWORD = "temporary-qa-password-only"
PUBLIC_RFC_SECRET = base64.b32encode(b"12345678901234567890").decode("ascii")
MARKDOWN_EXAMPLE = """## Форматированный ответ

**Готово:** выделение, *курсив* и `inline_code`.

- Первый пункт
  - Вложенный пункт
- Второй пункт

> Это пример цитаты.

| Возможность | Проверка |
| --- | --- |
| Таблицы | **Работают** |
| Ссылки | [Документация](https://example.invalid/docs) |

```python
def greet(name):
    return f"Привет, {name}!"
```

Проверка безопасности: <img src=x onerror=alert(1)> остаётся текстом.
"""


class FixtureDesktop:
    """Никаких файлов/процессов/NativeIPC. Все проекты/чаты/ответы живут только в этой памяти."""

    def __init__(self):
        self.projects = [{"id": "demo-web", "name": "Учебный сайт", "cwd": "/qa/projects/demo-web"},
                         {"id": "demo-tools", "name": "Личные инструменты", "cwd": "/qa/projects/demo-tools"}]
        self.threads = [self.card("codex-design", "Доработка формы заявки", "demo-web"),
                        self.card("codex-bug", "Проверка импорта расписания", "demo-web"),
                        self.card("codex-tools", "Небольшой скрипт для файлов", "demo-tools"),
                        self.card("chatgpt-reading", "План чтения на неделю", None, "chatgpt"),
                        self.card("chatgpt-notes", "Разбор учебных заметок", None, "chatgpt")]
        self.extra = {}
        self.history_start = int(time.time()) - 24 * 45 - 60

    @staticmethod
    def card(identity, title, project, source="codex"):
        return {"id": identity, "title": title, "projectId": project, "source": source,
                "cwd": "/qa/projects/" + (project or ""), "status": "idle", "updatedAt": int(time.time())}

    def messages(self, identity, older=False):
        """Двенадцать человеческих сообщений на странице, без reasoning/system/tool."""
        offset = 0 if older else 12
        texts = ["Посмотри, пожалуйста, как удобнее расположить поля формы.",
                 "Предлагаю сначала название, затем время и место. Проверки покажем рядом с полями.",
                 "А что будет, если отправить пустое название?",
                 "Покажем понятную подсказку и сохраним остальные введённые данные.",
                 "Добавь пример для узкого экрана.",
                 "Для телефона расположим элементы в один столбец, основные действия оставим видимыми."]
        return [{"id": f"{identity}-message-{index+offset}", "role": "user" if index % 2 == 0 else "assistant",
                 "text": MARKDOWN_EXAMPLE if index == 11 else texts[index % len(texts)],
                 "createdAt": self.history_start + (index + offset) * 45}
                for index in range(12)]

    def dispatch(self, kind, payload, request_id):
        source = payload.get("source", "codex")
        if kind == "projects":
            return {"projects": self.projects if source == "codex" else [], "newThreadSupported": source == "codex"}
        if kind == "threads":
            rows = [r for r in self.threads if r["source"] == source]
            if payload.get("projectId"):
                rows = [r for r in rows if r["projectId"] == payload["projectId"]]
            return {"threads": rows, "source": source, "nextCursor": None, "newThreadSupported": source == "codex"}
        if kind == "thread":
            row = next(r for r in self.threads if r["id"] == payload["threadId"] and r["source"] == source)
            older = bool(payload.get("cursor"))
            messages = self.messages(row["id"], older)
            if not older: messages += self.extra.get(row["id"], [])
            return {"thread": row, "messages": messages, "pendingInputs": [], "approvalsSupported": False,
                    "nextCursor": None if older else "older-page", "hasMore": not older,
                    "messageOrder": "oldest_first", "timestampUnit": "seconds"}
        if kind in ("message", "new_thread"):
            return self.write(kind, payload)
        if kind in ("project_dirs", "register_project"):
            return self.project_action(kind, payload)
        raise ValueError("Unknown synthetic job")

    def write(self, kind, payload):
        """Синтетическая отправка: меняет только эту fixture, не настоящий Codex/ChatGPT."""
        identity = payload.get("threadId")
        if kind == "new_thread":
            identity = "qa-new-" + str(len(self.threads))
            self.threads.insert(0, self.card(identity, "Новый тестовый чат", payload["projectId"]))
        now = int(time.time())
        self.extra.setdefault(identity, []).extend([
            {"id": f"{identity}-sent-{now}", "role": "user", "text": payload["text"], "createdAt": now},
            {"id": f"{identity}-answer-{now}", "role": "assistant", "text": "Это синтетический ответ локальной проверки интерфейса. Реальная модель не вызывалась.", "createdAt": now}])
        return {"threadId": identity, "accepted": True}

    def project_action(self, kind, payload):
        """Показывает fake каталоги; даже mkdir/--open-project здесь не вызываются."""
        if kind == "project_dirs":
            directories = [{"name": p["id"], "cwd": p["cwd"], "registered": True, "projectId": p["id"]}
                           for p in self.projects]
            directories += [{"name": "Новая папка", "cwd": "/qa/projects/Новая папка", "registered": False, "projectId": None}]
            return {"baseDirectory": "/qa/projects", "directories": directories, "canCreate": True,
                    "openingProjectChangesDesktopView": True}
        identity = "qa-project-" + str(len(self.projects))
        path = "/qa/projects/" + payload["directoryName"]
        self.projects.append({"id": identity, "name": payload["directoryName"], "cwd": path})
        return {"projectId": identity, "cwd": path, "accepted": True}


class PreviewAgent(Agent):
    """Визуальная проверка использует real journal/HTTP, но никогда ProjectRegistry/NativeDesktop."""

    def dispatch(self, kind, payload, request_id):
        return self.adapter.dispatch(kind, payload, request_id)


def agent_worker(config, stopping):
    agent = PreviewAgent(config, FixtureDesktop())
    try:
        while not stopping.is_set():
            try:
                agent.cycle()
            except Exception:
                pass
            stopping.wait(0.25)
    finally:
        agent.close()


def serve(directory):
    """Новый synthetic owner/host в отдельной БД; bind только127.0.0.1:18765."""
    state = Path(directory)
    config = Config(state / "relay", ROOT / "web", "http://127.0.0.1:18765", False)
    store = Store(config.state)
    host_token = new_token()
    with store.transaction() as db:
        db.execute("INSERT INTO owner VALUES(1,?,?,?,-1)", (USERNAME, hash_password(PASSWORD), PUBLIC_RFC_SECRET))
        db.execute("INSERT INTO hosts(id,name,token_hash) VALUES(?,?,?)",
                   ("qa-host", "Тестовый компьютер · только макет", hash_token(host_token)))
    auth, broker, uploads = Auth(store, config), Broker(store), Uploads(store, config)
    with store.transaction() as db:
        db.execute("INSERT INTO pairing VALUES(1,?,?)", (hash_token("LOCAL-QA-ONLY"), time.time()+600))
    print("Loopback test pairing only: LOCAL-QA-ONLY", flush=True)
    http = server(config, store, auth, broker, uploads, Api(store, auth, broker, uploads), 18765)
    stopping = threading.Event()
    http_thread = threading.Thread(target=http.serve_forever, daemon=True)
    http_thread.start()
    agent_config = {"relayOrigin": config.origin, "testMode": True, "hostId": "qa-host", "hostName": "Тестовый компьютер · только макет",
                    "token": host_token, "allowWrites": True, "allowProjectRegistration": True,
                    "stateDirectory": str(state / "host")}
    worker = threading.Thread(target=agent_worker, args=(agent_config, stopping), daemon=True)
    worker.start()
    print("Synthetic UI QA ready at http://127.0.0.1:18765/; no real desktop or external service.", flush=True)
    try:
        while True: time.sleep(1)
    except KeyboardInterrupt:
        pass
    finally:
        stopping.set()
        worker.join(timeout=5)
        http.shutdown()
        http.server_close()
        http_thread.join(timeout=5)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--totp", action="store_true", help="Print current public RFC fixture code; never a real owner secret")
    args = parser.parse_args()
    if args.totp:
        print(_hotp(base64.b32decode(PUBLIC_RFC_SECRET), int(time.time() // 30)))
        return
    os.umask(0o077)
    parent = ROOT / "state" / "local-qa"
    parent.mkdir(mode=0o700, parents=True, exist_ok=True)
    with tempfile.TemporaryDirectory(prefix="fixture-", dir=parent) as directory:
        serve(directory)


if __name__ == "__main__":
    main()
