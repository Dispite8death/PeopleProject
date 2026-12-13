"""Передача ввода в уже загруженный разговор общего Windows App Server."""

import asyncio

from desktop_transport import DesktopError


async def effort_choices(call, thread):
    """Находит уровни текущей модели в каталоге сервера. Возвращает только публичные настройки."""
    model = thread.get("model")
    if not model:
        return {}
    cursor, seen = None, set()
    while True:
        page = await call("model/list", {"limit": 100, **({"cursor": cursor} if cursor else {})})
        for row in page["data"]:
            if model not in (row.get("model"), row.get("id")):
                continue
            levels = [option["reasoningEffort"] for option in row.get("supportedReasoningEfforts", [])
                      if isinstance(option.get("reasoningEffort"), str) and 0 < len(option["reasoningEffort"]) <= 64]
            return {"model": model, "levels": levels, "current": thread.get("reasoningEffort")}
        cursor = page.get("nextCursor")
        if not cursor or cursor in seen:
            return {}
        seen.add(cursor)


async def deliver(call, thread, text, preference):
    """Проверяет состояние перед единственной записью. При потере квитанции исключает повтор."""
    identity = thread["id"]
    state = thread.get("status", {}).get("type")
    params = {"threadId": identity, "input": [{"type": "text", "text": text}]}
    if state == "active":
        if preference is not None:
            raise DesktopError("effort_requires_new_turn")
        page = await call("thread/turns/list", {"threadId": identity, "sortDirection": "desc",
                                                "limit": 1, "itemsView": "notLoaded"})
        turn = next(iter(page["data"]), {})
        if turn.get("status") != "inProgress" or not turn.get("id"):
            raise DesktopError("thread_state_changed")
        params["expectedTurnId"] = turn["id"]
        method = "turn/steer"
    elif state == "idle":
        method = "turn/start"
        if preference is not None:
            choices = await effort_choices(call, thread)
            if (not isinstance(preference, dict) or preference.get("model") != choices.get("model")
                    or preference.get("effort") not in choices.get("levels", [])):
                raise DesktopError("thread_effort_unavailable")
            params["effort"] = preference["effort"]
            params["model"] = choices["model"]
    else:
        raise DesktopError("thread_state_changed")
    try:
        result = await call(method, params)
        if state == "active":
            if result.get("turnId") != params["expectedTurnId"]:
                raise ValueError()
        elif not isinstance(result.get("turn", {}).get("id"), str) or not result["turn"]["id"]:
            raise ValueError()
    except (OSError, ValueError, TypeError, AttributeError, asyncio.CancelledError):
        raise DesktopError("delivery_uncertain") from None
    return {"threadId": identity, "accepted": True, "steered": state == "active"}
