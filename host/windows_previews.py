"""Выдаёт миниатюры конкретных скриншотов, добавленных владельцем в выбранный чат."""

import re
from uuid import UUID

from private_files import read_private_json
from windows_messages import FILE_HEADER, visible_text

SHOT = re.compile(r"codex-clipboard-([a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12})\.png")
LABEL = re.compile(r"^📎 (codex-clipboard-[\da-f-]+\.png)$", re.M)
BROWSER = re.compile(r'^::browser-complete\{title="([^"\r\n]{1,160})"\}$')


def references(text):
    """Из штатной оболочки или сохранённой подписи берёт только непрозрачный UUID картинки."""
    if text.lstrip().startswith("# Files mentioned by the user:") and visible_text(text) != text:
        names = FILE_HEADER.findall(text.partition("\n## My request:")[0])
    else:
        names = LABEL.findall(text)
    return [m.group(1) for name in names if (m := SHOT.fullmatch(name))][:4]


def stored_prompt(text):
    """Сохраняет имя clipboard-вложения для привязки миниатюры, удаляя локальный путь."""
    public = visible_text(text)
    for ref in references(text) if public != text else []:
        public = public.replace("📎 Снимок экрана", "📎 codex-clipboard-" + ref + ".png", 1)
    return public


def cache_file(root, thread, ref):
    """Оба идентификатора в имени файла должны быть каноническими UUID."""
    if str(UUID(thread)) != thread or str(UUID(ref)) != ref:
        raise ValueError("invalid_preview_id")
    return root / ("preview-" + thread + "-" + ref + ".private.json")


def decorate(page, root, include_previews=True):
    """Включает в закрытый результат истории только JPEG владельца. Суммарный объём ограничен."""
    remaining = 900000
    for item in page["messages"]:
        raw = item["text"]
        if item["role"] != "user":
            directive = BROWSER.fullmatch(raw.strip())
            if directive:
                item["text"] = directive[1]
            continue
        item["text"] = LABEL.sub("📎 Снимок экрана", visible_text(raw))
        if not include_previews:
            continue
        for ref in references(raw):
            try:
                path = cache_file(root, page["thread"]["id"], ref)
                cached = read_private_json(path, maximum=180000) if path.exists() else {}
            except (ValueError, OSError):
                continue
            data = cached.get("jpeg")
            if isinstance(data, str) and data.startswith("/9j/") and len(data) <= remaining:
                item.setdefault("previews", []).append({"id": ref, "jpeg": data})
                remaining -= len(data)
    return page
