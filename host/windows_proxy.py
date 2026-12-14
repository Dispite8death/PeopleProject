"""Доступ через штатный proxy только к уже подключённому общему серверу Windows."""

import asyncio
import subprocess

from app_server_check import check_proxy, read_reply, send
from desktop_adapter import DesktopAdapter
from desktop_transport import DesktopError
from windows_mode import public_mode
from windows_turns import deliver, effort_choices


class SharedDesktop:
    """Не запускает daemon и не возобновляет разговор в другом экземпляре приложения."""

    def __init__(self, executable):
        self.cli = executable

    def check(self):
        return check_proxy(self.cli)

    def command(self):
        """Локальный CLI подключается к существующему серверу без его запуска."""
        return [self.cli, "app-server", "proxy"]

    def request(self, operation):
        """Устанавливает один stdio-proxy на всю операцию, включая проверку владельца разговора."""
        async def connected():
            process = await asyncio.create_subprocess_exec(
                *self.command(), stdin=-1, stdout=-1, stderr=subprocess.DEVNULL,
                limit=8 * 1024 * 1024, creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0))
            seq = 0
            async def call(method, params):
                nonlocal seq
                seq += 1
                await send(process.stdin, method, params, seq)
                return await read_reply(process.stdout, seq)
            try:
                async with asyncio.timeout(15):
                    await call("initialize", {"clientInfo": {"name": "peopleproject_remote", "version": "1"}})
                    await send(process.stdin, "initialized")
                    return await operation(call)
            finally:
                process.stdin.close()
                try:
                    await asyncio.wait_for(process.wait(), 2)
                except TimeoutError:
                    process.kill()
                    await process.wait()
        try:
            return asyncio.run(connected())
        except (OSError, ValueError):
            raise DesktopError("windows_desktop_proxy_unavailable") from None

    def history(self, card, cursor):
        """Читает публичные реплики выбранной страницы; tools и служебные сообщения отбрасываются."""
        async def read(call):
            thread = await self.account_thread(call, card["id"])
            params = {"threadId": card["id"], "limit": 3, "sortDirection": "desc"}
            if cursor:
                params["cursor"] = cursor
            page = await call("thread/turns/list", params)
            messages = []
            for turn in reversed(page["data"]):
                public = [i for i in turn.get("items", []) if i.get("type") == "userMessage" or
                          (i.get("type") == "agentMessage" and i.get("phase") in (None, "commentary", "final_answer"))]
                messages.extend(DesktopAdapter._messages({**turn, "items": public}))
            options = {}
            if not cursor and thread.get("status", {}).get("type") == "idle":
                try:
                    options = await effort_choices(call, thread)
                except (OSError, KeyError, ValueError):
                    pass
            mode = public_mode(thread.get("model"), thread.get("reasoningEffort")) if not cursor else {}
            return {"savedMode": mode, "effortChoices": options, "thread": card,
                    "messages": messages, "nextCursor": page.get("nextCursor"),
                    "hasMore": bool(page.get("nextCursor")), "pendingInputs": [], "approvalsSupported": False}
        return self.request(read)

    @staticmethod
    async def account_thread(call, thread):
        """Проверяет точное совпадение ID в текущей учётной записи публичного App Server."""
        page = await call("thread/list", {"currentAccountOnly": True, "includedThreadIds": [thread], "limit": 1})
        for row in page["data"]:
            if row.get("id") == thread and not row.get("parentThreadId") and not row.get("ephemeral"):
                return row
        raise DesktopError("thread_not_in_desktop_list")

    def message(self, thread, prompt, preference=None):
        """Принимает подтверждённый turn только уже загруженного чата. Повторной отправки нет."""
        if not isinstance(prompt, str) or not prompt.strip() or len(prompt) > 32000:
            raise DesktopError("invalid_prompt")
        async def write(call):
            current = await self.account_thread(call, thread)
            cursor, seen = None, set()
            while True:
                page = await call("thread/loaded/list", {"limit": 100, **({"cursor": cursor} if cursor else {})})
                if thread in page["data"]:
                    break
                cursor = page.get("nextCursor")
                if not cursor or cursor in seen:
                    raise DesktopError("thread_not_loaded_by_desktop")
                seen.add(cursor)
            return await deliver(call, current, prompt, preference)
        return self.request(write)
