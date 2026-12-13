"""Получает уменьшенную копию из типизированного PNG-вложения выбранного разговора."""

import base64
import json
import os
from pathlib import Path
import re
import struct
import subprocess

from private_files import atomic_private_json, read_private_json
from windows_commentary import selected_file
from windows_previews import cache_file, references

USER = re.compile(rb'^\s*\{"timestamp":"[^"]+",(?:"ordinal":\d+,)?"type":"response_item",'
                  rb'"payload":\{"type":"message",(?:(?:"id"|"status"):(?:null|"[^"]*"),){0,2}"role":"user"')
PNG = "data:image/png;base64,"
LIMIT = 16 * 1024 * 1024


def thumbnail(png):
    """Уменьшает проверенный PNG с помощью штатного декодера Windows. Исходник не записывается."""
    if len(png) < 24 or len(png) > 12 * 1024 * 1024 or png[:8] != b"\x89PNG\r\n\x1a\n" or png[12:16] != b"IHDR":
        raise ValueError("invalid_preview_png")
    width, height = struct.unpack(">II", png[16:24])
    if not width or not height or width * height > 24000000:
        raise ValueError("invalid_image_dimensions")
    ps = Path(os.environ["SystemRoot"]) / "System32/WindowsPowerShell/v1.0/powershell.exe"
    script = Path(__file__).resolve().parents[1] / "operator/windows_thumbnail.ps1"
    cmd = [str(ps), "-NoProfile", "-NonInteractive", "-File", str(script)]
    result = subprocess.run(cmd, input=base64.b64encode(png), capture_output=True, timeout=10,
                            creationflags=subprocess.CREATE_NO_WINDOW, check=True)
    jpeg = result.stdout.decode("ascii").strip()
    if not jpeg.startswith("/9j/") or len(jpeg) > 170000:
        raise ValueError("invalid_preview_jpeg")
    data = base64.b64decode(jpeg, validate=True)
    start = data.index(b"\xff\xc0")
    h, w = struct.unpack(">HH", data[start+5:start+9])
    scale = min(1.0, 960 / width, 720 / height)
    if abs(w - max(1, int(width * scale))) > 1 or abs(h - max(1, int(height * scale))) > 1:
        raise ValueError("incorrect_thumbnail_dimensions")
    return jpeg


def attached_images(raw, wanted):
    """Только у подлинной пользовательской записи связывает имена с её собственными input_image."""
    if not USER.match(raw[:512]) or not any(ref.encode() in raw for ref in wanted):
        return
    try:
        payload = json.loads(raw)["payload"]
        if payload.get("role") != "user" or payload.get("type") != "message":
            return
        parts = payload["content"]
        names = [ref for p in parts if p.get("type") == "input_text" for ref in references(p.get("text", ""))]
        images = [p.get("image_url") for p in parts if p.get("type") == "input_image"]
        if len(names) != len(images):
            return
        for ref, image in zip(names, images):
            if ref in wanted and isinstance(image, str) and image.startswith(PNG):
                yield ref, base64.b64decode(image[len(PNG):], validate=True)
    except (KeyError, TypeError, ValueError, AttributeError):
        return


def needs_preview(path):
    """Исправляет старую однопиксельную копию при следующем чтении её страницы."""
    if not path.exists():
        return True
    if path.stat().st_size >= 1600:
        return False
    return read_private_json(path).get("version") != 2


def fill(history, page):
    """Готовит недостающие миниатюры открытой страницы только при отдельном разрешении на этот UUID."""
    card = page["thread"]
    if card.get("source") != "codex" or not history.policy.exists():
        return
    policy = read_private_json(history.policy)
    if card["id"] not in policy.get("previewThreadIds", []) or not history.in_scope(card):
        return
    wanted = {ref for m in page["messages"] if m["role"] == "user" for ref in references(m["text"])
              if needs_preview(cache_file(history.catalog.root, card["id"], ref))}
    if not wanted:
        return
    try:
        path = selected_file(Path(policy["sessionDirectory"]), card["id"])
        if not path:
            return
        info = path.lstat()
        with path.open("rb") as stream:
            if not os.path.samestat(info, os.fstat(stream.fileno())):
                return
            stream.seek(max(0, info.st_size - 2 * LIMIT))
            while wanted and stream.tell() < info.st_size:
                line = stream.readline(min(LIMIT, info.st_size - stream.tell()))
                if not line.endswith(b"\n"):
                    continue
                for ref, png in attached_images(line, wanted):
                    atomic_private_json(cache_file(history.catalog.root, card["id"], ref), {"version": 2, "jpeg": thumbnail(png)})
                    wanted.discard(ref)
    except (OSError, ValueError, subprocess.SubprocessError):
        return
