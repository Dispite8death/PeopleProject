"""Сверяет квитанции очереди с публичным событием появления ввода в выбранном чате."""

import time
from desktop_transport import DesktopError
from windows_queue import queue_message
from windows_wake import wake_thread


def send(history, cli, card, text, request):
    """Регистрирует попытку до запуска CLI, чтобы быстрый hook не опередил запись."""
    thread = card["id"]
    now = time.time()
    with history.database() as db:
        db.execute("DELETE FROM pending WHERE created<?", (now - 86400,))
        db.execute("INSERT INTO pending VALUES(?,?,?,?,0)", (request, thread, text, now))
    try:
        receipt = queue_message(cli, thread, text)
    except Exception:
        with history.database() as db:
            db.execute("DELETE FROM pending WHERE id=?", (request,))
        raise
    with history.database() as db:
        waiting = db.execute("UPDATE pending SET accepted=1 WHERE id=?", (request,)).rowcount
    if not waiting:
        # UserPromptSubmit уже подтвердил ввод, пока CLI возвращал квитанцию.
        return {**receipt, "queued": False}
    try:
        return {**receipt, **wake_thread(cli, thread)}
    except DesktopError:
        # Сам ввод уже принят. Даже при ошибке запуска нельзя посылать его повторно.
        return {**receipt, "wakeRequested": False}


def inputs(history, card):
    """Отдаёт последние квитанции для этого чата до появления соответствующей реплики."""
    if not history.path.exists() or not history.in_scope(card):
        return []
    with history.database() as db:
        rows = db.execute("SELECT id,text,created FROM pending WHERE thread=? AND accepted=1 AND created>? "
                          "ORDER BY created DESC LIMIT 8", (card["id"], time.time() - 86400))
        return [{"id": r["id"], "text": r["text"], "createdAt": r["created"]} for r in rows]
