"""Готовит миниатюры явно выбранных владельцем вложений для одного разговора Windows."""

import argparse
import os
from pathlib import Path
import stat
import sys
from uuid import UUID

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "host"))
from local_config import default_config, load
from private_files import atomic_private_json, read_private_json
from windows_image_parts import thumbnail
from windows_catalog import Catalog
from windows_events import EventHistory
from windows_previews import cache_file, references


def make_jpeg(path):
    """Проверяет PNG и размер до декодирования. Кодеку Windows передаёт только проверенные байты."""
    if any(p.is_symlink() or p.is_junction() for p in (path, *path.parents)):
        raise ValueError("unsafe_preview_file")
    info = path.lstat()
    if not stat.S_ISREG(info.st_mode) or info.st_size > 12 * 1024 * 1024:
        raise ValueError("invalid_preview_file")
    with path.open("rb") as stream:
        if not os.path.samestat(info, os.fstat(stream.fileno())):
            raise ValueError("preview_file_changed")
        png = stream.read(12 * 1024 * 1024 + 1)
    if len(png) != info.st_size:
        raise ValueError("preview_changed")
    return thumbnail(png), info.st_birthtime


def register(history, card, ref):
    """Связывает разрешённую картинку с существующей репликой или добавляет отдельное вложение."""
    path = cache_file(history.catalog.root, card["id"], ref)
    name = "codex-clipboard-" + ref + ".png"
    jpeg, when = make_jpeg(Path(os.environ["TEMP"]) / name)
    with history.database() as db:
        rows = db.execute("SELECT seq,text,created FROM events WHERE source='codex' AND thread=? AND role='user'",
                          (card["id"],)).fetchall()
        if not any(ref in references(row["text"]) for row in rows):
            baseline = history.catalog.root / ("codex-" + card["id"] + ".private.json")
            imported = history.catalog.page(card["id"], "codex")["messages"] if baseline.exists() else []
            if not any(ref in references(m["text"]) for m in imported if m["role"] == "user"):
                label = "📎 " + name
                candidates = [r for r in rows if r["text"] == "📎 Снимок экрана" and 0 <= r["created"] - when < 4]
                if len(candidates) == 1:
                    db.execute("UPDATE events SET text=? WHERE seq=?", (label, candidates[0]["seq"]))
                else:
                    db.execute("INSERT OR IGNORE INTO events(source,thread,turn,role,text,created) VALUES(?,?,?,?,?,?)",
                               ("codex", card["id"], "attachment/" + ref, "user", label, when))
        atomic_private_json(path, {"version": 2, "jpeg": jpeg})
    return len(jpeg)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--thread", required=True)
    parser.add_argument("--future-attached-screenshots", action="store_true")
    parser.add_argument("clipboard_ids", nargs="*")
    args = parser.parse_args()
    catalog = Catalog(load(default_config())["stateDirectory"])
    history = EventHistory(catalog)
    card = catalog.known(str(UUID(args.thread)), "codex")
    if not history.in_scope(card):
        raise ValueError("thread_outside_hook_scope")
    if args.future_attached_screenshots:
        policy = read_private_json(history.policy)
        ids = sorted(set(policy.get("previewThreadIds", [])) | {card["id"]})
        atomic_private_json(history.policy, {**policy, "previewThreadIds": ids})
    for ref in args.clipboard_ids:
        register(history, card, str(UUID(ref)))
    print("Prepared previews:", len(args.clipboard_ids))


if __name__ == "__main__":
    main()
