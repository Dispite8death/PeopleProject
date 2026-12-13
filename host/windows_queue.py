"""Принимает только явный ввод владельца и один точный ID чата для штатной очереди Codex."""

import os
import re
import subprocess
from uuid import UUID

from desktop_transport import DesktopError


def queue_message(cli, thread, text, *, env=None, cwd=None):
    """Проверяет квитанцию CLI. Тайм-аут после запуска даёт неопределённый исход без повтора."""
    try:
        if str(UUID(thread)) != thread:
            raise ValueError()
    except (AttributeError, TypeError, ValueError):
        raise DesktopError("invalid_thread_id") from None
    if not isinstance(text, str) or not text.strip() or "\x00" in text:
        raise DesktopError("invalid_prompt")
    args = [os.fspath(cli), "queue", "--thread", thread, "--message=" + text]
    if len(subprocess.list2cmdline(args).encode("utf-16-le")) // 2 >= 32767:
        raise DesktopError("windows_message_too_long")
    try:
        result = subprocess.run(args, stdin=subprocess.DEVNULL, capture_output=True, timeout=20,
                                env=env, cwd=cwd, creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0))
    except OSError:
        raise DesktopError("windows_queue_start_failed") from None
    except subprocess.TimeoutExpired:
        raise DesktopError("delivery_uncertain") from None
    receipt = re.fullmatch(r"Queued message ([A-Za-z0-9_-]+) for thread " + re.escape(thread) + r"\.?",
                           result.stdout.decode("utf-8", "replace").strip())
    if result.returncode or not receipt:
        raise DesktopError("delivery_uncertain")
    return {"threadId": thread, "accepted": True, "queued": True, "queueId": receipt.group(1)}
