"""Проверка общего App Server через официальный CLI Windows. Данные чатов остаются в процессе."""

import asyncio
import json
from pathlib import Path
import subprocess

VERSION = "codex-cli 0.177.0-alpha.2.1"


async def read_reply(stream, request_id):
    """Принимает только ответ на свой запрос. Не отвечает на запросы разрешений сервера."""
    for _ in range(128):
        line = await stream.readline()
        if not line:
            raise OSError("app_server_proxy_unavailable")
        message = json.loads(line)
        if not isinstance(message, dict):
            raise OSError("invalid_app_server_reply")
        if "method" in message:
            if "id" in message:
                raise OSError("app_server_human_input_required")
            continue
        if message.get("id") == request_id:
            if not isinstance(message.get("result"), dict):
                raise OSError("app_server_rpc_failed")
            return message["result"]
    raise OSError("invalid_app_server_reply")


async def send(stream, method, params=None, request_id=None):
    """Отправляет одну JSONL-запись официального протокола по локальному stdio."""
    value = {"method": method}
    if params is not None:
        value["params"] = params
    if request_id is not None:
        value["id"] = request_id
    stream.write(json.dumps(value).encode("utf-8") + b"\n")
    await stream.drain()


async def check_connection(command, env=None):
    """Проводит initialize и одно чтение. Завершает только запущенный клиентский процесс."""
    process = await asyncio.create_subprocess_exec(
        *command, stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
        env=env, limit=512 * 1024, creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0))
    try:
        async with asyncio.timeout(12):
            info = {"name": "peopleproject_remote", "title": "PeopleProject", "version": "1"}
            await send(process.stdin, "initialize", {"clientInfo": info}, 1)
            hello = await read_reply(process.stdout, 1)
            if not isinstance(hello.get("userAgent"), str):
                raise OSError("invalid_app_server_initialization")
            await send(process.stdin, "initialized")
            await send(process.stdin, "thread/list", {"limit": 1, "currentAccountOnly": True}, 2)
            page = await read_reply(process.stdout, 2)
            if not isinstance(page.get("data"), list):
                raise OSError("invalid_app_server_thread_list")
            return {"appServerConnected": True, "threadListVerified": True, "writeCalls": 0}
    except (BrokenPipeError, ConnectionResetError, TimeoutError):
        raise OSError("app_server_proxy_unavailable") from None
    except (ValueError, UnicodeError):
        raise OSError("invalid_app_server_reply") from None
    finally:
        process.stdin.close()
        try:
            await asyncio.wait_for(process.wait(), 2)
        except TimeoutError:
            process.kill()
            await process.wait()


def check_proxy(executable):
    """Проверяет явный путь к CLI и версию. Proxy подключается только к существующему серверу."""
    path = Path(executable)
    if not path.is_absolute() or path.name.lower() != "codex.exe" or not path.is_file():
        raise OSError("absolute_codex_cli_required")
    version = subprocess.run([str(path), "--version"], capture_output=True, text=True,
                             timeout=5, creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0))
    if version.returncode or version.stdout.strip() != VERSION:
        raise OSError("unsupported_app_server_cli_version")
    return asyncio.run(check_connection([str(path), "app-server", "proxy"]))
