#!/usr/bin/env python3
"""Явная read-only проверка: настоящий relay backend + текущий desktop, всё HTTP только loopback."""

import argparse
import json
import os
import sys
import tempfile
import threading
from pathlib import Path
from urllib.parse import urlencode
from urllib.request import ProxyHandler, Request, build_opener

from agent import Agent
from desktop_adapter import DesktopAdapter
from desktop_transport import NativeDesktop
from relay_client import private_json

SERVER = Path(__file__).resolve().parents[1] / "server"
sys.path.insert(0, str(SERVER))
from api import Api
from auth import Auth
from broker import Broker
from config import Config
from http_server import server
from security import hash_password, hash_token, new_token, new_totp_secret
from store import Store
from uploads import Uploads


class ReadGuard:
    """Дополнительный guard: этот smoke физически не вызывает write tool ни при каких jobs."""

    def __init__(self, native):
        self.native, self.calls = native, []

    def call(self, tool, arguments, request_id=None):
        if tool not in NativeDesktop.READ_TOOLS:
            raise RuntimeError("Live write forbidden in read-only smoke")
        self.calls.append(tool)
        return self.native.call(tool, arguments)


class Smoke:
    """Fixtures существуют только в новой temporary SQLite; настоящие БД/логин не затрагиваются."""

    def __init__(self, root, native):
        self.checks = 0
        self.root = Path(root)
        self.host = "live-read-fixture"
        self.config = Config(self.root / "relay", SERVER.parent / "web", "http://127.0.0.1:18765", False)
        self.store = Store(self.config.state)
        token = new_token()
        self.fixture_owner(token)
        self.auth = Auth(self.store, self.config)
        _, self.cookie = self.auth.new_session("fixture-owner")
        broker = Broker(self.store)
        uploads = Uploads(self.store, self.config)
        api = Api(self.store, self.auth, broker, uploads)
        self.http = server(self.config, self.store, self.auth, broker, uploads, api, port=0)
        self.thread = threading.Thread(target=self.http.serve_forever, daemon=True)
        self.thread.start()
        self.origin = "http://127.0.0.1:" + str(self.http.server_address[1])
        self.guard = ReadGuard(native)
        configuration = {"relayOrigin": self.origin, "testMode": True, "hostId": self.host,
                         "hostName": "Read-only fixture", "token": token, "allowWrites": False,
                         "stateDirectory": str(self.root / "host")}
        self.agent = Agent(configuration, DesktopAdapter(self.guard))
        self.browser = build_opener(ProxyHandler({}))

    def fixture_owner(self, token):
        """Создаёт синтетического владельца/host только в изолированной новой relay-БД."""
        with self.store.transaction() as db:
            db.execute("INSERT INTO owner VALUES(1,?,?,?,-1)",
                       ("fixture-owner", hash_password("Synthetic-only-password-123!"), new_totp_secret()))
            db.execute("INSERT INTO hosts(id,name,token_hash) VALUES(?,?,?)",
                       (self.host, "Read-only fixture", hash_token(token)))

    def check(self, condition):
        """Фиксирует только факт; не выводит message bodies, cookies, IDs и названия чатов."""
        if not condition:
            raise AssertionError("read-only relay smoke assertion failed")
        self.checks += 1

    def get(self, path, query=None):
        """Владелец использует настоящую session cookie, только для GET read-only API."""
        if query:
            path += "?" + urlencode(query)
        request = Request(self.origin + path, headers={"Cookie": "codexremote_dev=" + self.cookie})
        with self.browser.open(request, timeout=40) as response:
            raw = response.read(4 * 1024 * 1024 + 1)
        self.check(len(raw) <= 4 * 1024 * 1024)
        return json.loads(raw)

    def job(self, path, values=None):
        """Реальная API очередь → HTTP agent poll → native read → HTTP result → owner GET."""
        queued = self.get(path, {"hostId": self.host, **(values or {})})
        self.check(queued["state"] == "queued")
        self.check(self.agent.cycle() == 1)
        result = self.get("/api/requests/" + queued["id"])
        self.check(result["state"] == "delivered")
        self.check(self.agent.ledger.pending() == [])
        self.last_ack = {"hostId": self.host, "requestId": queued["id"],
                         "state": "delivered", "result": result["result"]}
        return result["result"]

    def run(self):
        """Проверяет проекты/чаты, две страницы истории, whitelist и повтор ACK без повторения read."""
        projects = self.job("/api/projects")["projects"]
        threads = self.job("/api/threads")["threads"]
        self.check(bool(projects) and bool(threads))
        selected = threads[0]["id"]
        first = self.job("/api/thread", {"threadId": selected})
        self.check(first["hasMore"] and bool(first["nextCursor"]))
        older = self.job("/api/thread", {"threadId": selected, "cursor": first["nextCursor"]})
        self.page(first)
        self.page(older)
        recent_times = [m["createdAt"] for m in first["messages"] if isinstance(m["createdAt"], int)]
        older_times = [m["createdAt"] for m in older["messages"] if isinstance(m["createdAt"], int)]
        self.check(bool(recent_times) and bool(older_times) and max(older_times) <= min(recent_times))
        self.check(not ({m["id"] for m in first["messages"]} & {m["id"] for m in older["messages"]}))
        cloud = self.chatgpt()
        self.ack_replay()
        self.check(set(self.guard.calls) <= NativeDesktop.READ_TOOLS)
        self.check(self.agent.allow_writes is False)
        return {"checks": self.checks, "projects": len(projects), "threads": len(threads),
                "page1Messages": len(first["messages"]), "page2Messages": len(older["messages"]),
                "messageOrder": "oldest_first", "timestampUnit": "seconds",
                "olderHistoryVerified": True, "actualRelayBackend": True,
                "chatgptExistingThreads": cloud["threads"], "chatgptReadMessages": cloud["messages"],
                "actualDesktopRead": True, "nativeWriteCalls": 0, "networkScope": "loopback-only"}

    def page(self, result):
        """Проверяет уже очищенный HTTP DTO, не переписывая его в отчёт."""
        messages = result["messages"]
        self.check(result["messageOrder"] == "oldest_first")
        self.check(result["timestampUnit"] == "seconds")
        self.check(result["pendingInputs"] == [] and result["approvalsSupported"] is False)
        required = {"id", "role", "text", "createdAt"}
        self.check(all(required <= set(m) <= required | {"phase", "origin"} for m in messages))
        self.check(all(m.get("phase") in (None, "commentary", "final_answer") for m in messages))
        self.check(all(m.get("origin") in (None, "linked_chat") for m in messages))
        self.check(all(m["role"] in ("user", "assistant") for m in messages))
        times = [m["createdAt"] for m in messages if isinstance(m["createdAt"], int)]
        self.check(times == sorted(times))
        self.check(type(result["thread"]["updatedAt"]) in (int, float))

    def chatgpt(self):
        """Только чтение существующего обычного ChatGPT через тот же настоящий owner API."""
        result = self.job("/api/threads", {"source": "chatgpt"})
        self.check(result["newThreadSupported"] is False)
        self.check(bool(result["threads"]))
        first = result["threads"][0]
        self.check(first["source"] == "chatgpt")
        page = self.job("/api/thread", {"source": "chatgpt", "threadId": first["id"]})
        self.page(page)
        self.check(page["thread"]["source"] == "chatgpt")
        return {"threads": len(result["threads"]), "messages": len(page["messages"])}

    def ack_replay(self):
        """Потерянный ACK безопасно повторяет только exact terminal-result в настоящем Broker."""
        envelope = self.last_ack
        before = len(self.guard.calls)
        self.check(self.agent.relay.acknowledge(envelope).get("ok") is True)
        self.check(len(self.guard.calls) == before)

    def close(self):
        """Останавливает только свой ephemeral relay; не трогает Codex и другие локальные стенды."""
        self.agent.close()
        self.http.shutdown()
        self.http.server_close()
        self.thread.join(timeout=5)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--context", required=True)
    parser.add_argument("--report", required=True)
    args = parser.parse_args()
    os.umask(0o077)
    native = NativeDesktop(private_json(args.context), allow_mutations=False)
    with tempfile.TemporaryDirectory(prefix="codex-relay-read-only-") as root:
        smoke = Smoke(root, native)
        try:
            result = smoke.run()
        finally:
            smoke.close()
    report = Path(args.report)
    report.write_text(json.dumps(result, ensure_ascii=False, indent=2))
    report.chmod(0o600)
    print(json.dumps(result, ensure_ascii=False))


if __name__ == "__main__":
    main()
