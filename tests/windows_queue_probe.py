"""Проверка установленного CLI на временном профиле и локальной модели. Нужен явный путь к codex.exe."""

import argparse
import asyncio
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import threading

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'host'))
from app_server_check import send, read_reply
from windows_panel_fixture import through_panel


class Model(BaseHTTPRequestHandler):
    """Возвращает фиксированную строку по Responses API. Запросы и заголовки не журналирует."""

    started = threading.Event()
    release = threading.Event()

    def log_message(self, *_):
        pass

    def do_POST(self):
        self.rfile.read(int(self.headers.get("Content-Length", 0)))
        self.started.set()
        if not self.release.wait(30):
            self.send_error(503)
            return
        item = {"id": "msg_local", "type": "message", "role": "assistant", "status": "completed",
                "content": [{"type": "output_text", "text": "fixture reply", "annotations": []}]}
        events = [{"type": "response.created", "response": {"id": "r_fixture", "status": "in_progress"}},
                  {"type": "response.output_item.done", "output_index": 0, "item": item},
                  {"type": "response.completed", "response": {"id": "r_fixture", "status": "completed",
                                                              "output": [item]}}]
        body = "".join("event: " + e["type"] + "\ndata: " + json.dumps(e) + "\n\n" for e in events).encode()
        self.send_response(200)
        self.send_header("Content-Type", "text/event-stream")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)


def environment(root, port):
    """Изолирует состояние и модель от аккаунта владельца; наружу тестовые ходы не направляются."""
    env = {k: os.environ[k] for k in ("SYSTEMROOT", "WINDIR", "PATH", "COMSPEC", "PATHEXT") if k in os.environ}
    for key in ("CODEX_HOME", "USERPROFILE", "LOCALAPPDATA", "APPDATA", "TMP", "TEMP"):
        directory = root / key
        directory.mkdir()
        env[key] = str(directory)
    config = f'''model_provider = "test_local"
model = "test-local"
[model_providers.test_local]
name = "Loopback"
base_url = "http://127.0.0.1:{port}/v1"
wire_api = "responses"
supports_websockets = false
'''
    (root / "CODEX_HOME" / "config.toml").write_text(config, encoding="utf-8")
    return env


async def rpc(proc, number, method, params):
    await send(proc.stdin, method, params, number)
    return await read_reply(proc.stdout, number)


async def completed(proc):
    """Ждёт явного завершения хода загруженного чата, не отвечает на запросы разрешений."""
    while True:
        raw = await proc.stdout.readline()
        if not raw:
            raise OSError("fixture_server_closed")
        msg = json.loads(raw)
        if "method" in msg and "id" in msg:
            raise OSError("fixture_requires_human_input")
        if msg.get("method") == "turn/completed":
            return msg["params"]["turn"]["status"]


async def exercise(cli, root, env, busy):
    """Создаёт один тестовый разговор, ставит сообщение в его очередь и наблюдает тот же сервер."""
    proc = await asyncio.create_subprocess_exec(cli, "app-server", "--stdio", env=env, cwd=root,
                                                stdin=-1, stdout=-1, stderr=-3, limit=2 ** 20)
    try:
        async with asyncio.timeout(45):
            await rpc(proc, 1, "initialize", {"clientInfo": {"name": "windows_panel_probe", "version": "1"}})
            await send(proc.stdin, "initialized")
            thread = (await rpc(proc, 2, "thread/start", {"cwd": str(root), "sandbox": "read-only",
                                                         "approvalPolicy": "on-request"}))["thread"]["id"]
            await rpc(proc, 3, "turn/start", {"threadId": thread, "input": [{"type": "text", "text": "fixture one"}]})
            if not await asyncio.to_thread(Model.started.wait, 10):
                raise OSError("fixture_model_did_not_start")
            if not busy and await completed(proc) != "completed":
                raise OSError("fixture_model_turn_failed")
            queued = await asyncio.to_thread(through_panel, cli, thread, env, root)
            Model.release.set()
            if busy and await completed(proc) != "completed":
                raise OSError("fixture_active_turn_failed")
            receipt = queued["accepted"] and queued["threadId"] == thread
            try:
                second = await asyncio.wait_for(completed(proc), 10) if receipt else None
            except TimeoutError:
                second = None
            page = await rpc(proc, 4, "thread/turns/list", {"threadId": thread, "limit": 5})
            items = [item for turn in page["data"] for item in turn.get("items", [])]
            sent = any(item["type"] == "userMessage" and any(p.get("text") == "fixture two"
                       for p in item.get("content", [])) for item in items)
            replies = sum(i["type"] == "agentMessage" and i.get("text") == "fixture reply" for i in items)
            return {"queuedWhileBusy": busy, "httpProjectAndThreadSelected": True, "nativeQueueAccepted": receipt, "ownerCompletedSecondTurn": second == "completed",
                    "sameThreadTurnCount": len(page["data"]), "secondUserInputVisible": sent, "fixtureReplies": replies}
    finally:
        proc.stdin.close()
        try:
            await asyncio.wait_for(proc.wait(), 3)
        except TimeoutError:
            proc.kill()
            await proc.wait()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--cli", required=True, type=Path)
    parser.add_argument("--busy", action="store_true")
    args = parser.parse_args()
    if not args.busy:
        Model.release.set()
    with tempfile.TemporaryDirectory() as name, ThreadingHTTPServer(("127.0.0.1", 0), Model) as server:
        threading.Thread(target=server.serve_forever, daemon=True).start()
        try:
            result = asyncio.run(exercise(args.cli, Path(name), environment(Path(name), server.server_port), args.busy))
            print(json.dumps(result))
            if not result["ownerCompletedSecondTurn"] or not result["secondUserInputVisible"] or result["fixtureReplies"] != 2:
                raise SystemExit(1)
        finally:
            Model.release.set()
            server.shutdown()


if __name__ == "__main__":
    main()
