"""Условное чтение последней страницы. Курсоры ранних страниц сохраняют прежнее значение."""

import hashlib
import json
import re
import windows_pending

from windows_image_parts import fill
from windows_mode import saved_mode
from windows_previews import decorate


def history(events, card, cursor, model_sender=None):
    """Лёгкая первая страница и короткий ответ для уже полученной версии содержимого."""
    first_text = cursor == "w-text"
    conditional = isinstance(cursor, str) and re.fullmatch(r"w-rev-[0-9a-f]{32}", cursor)
    actual = None if first_text or conditional else cursor
    page = events.page(card, actual)
    if card["source"] == "codex" and not actual:
        page["pendingInputs"] = windows_pending.inputs(events, card)
        page["savedMode"] = saved_mode(events, card)
        if model_sender and events.in_scope(card):
            page["modelChoices"] = model_sender.choices()
    if first_text:
        from windows_previews import references
        has_images = any(m["role"] == "user" and references(m["text"]) for m in page["messages"])
        page = decorate(page, events.catalog.root, include_previews=False)
        if has_images:
            return {**page, "previewsFollow": True}
    else:
        fill(events, page)
        page = decorate(page, events.catalog.root)
    if actual:
        return page
    encoded = json.dumps(page, sort_keys=True, ensure_ascii=False, separators=(",", ":")).encode()
    revision = "w-rev-" + hashlib.sha256(encoded).hexdigest()[:32]
    return {"unchanged": True, "revision": revision} if revision == cursor else {**page, "revision": revision}
