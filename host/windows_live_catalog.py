"""Читает свежие проекты и карточки с общего Windows App Server через публичный thread/list."""

import hashlib
import ntpath

from desktop_transport import DesktopError
from relay_client import identifier
from windows_catalog import safe_text, stamp


class LiveCatalog:
    """Связывает пути с реальными проектами и оставляет чаты без проекта в общем списке."""

    def __init__(self, proxy, workspaces):
        self.proxy, self.workspaces = proxy, workspaces

    def listing(self, project_id=None, cursor=None, projects=False):
        """Читает одну страницу чатов или все страницы проектов, проверяя продвижение курсора."""
        registered = self.workspaces.projects()
        entries = {p["id"]: dict(p) for p in registered}
        by_path = {ntpath.normcase(p["cwd"]): p["id"] for p in registered if p.get("cwd")}
        async def read(call):
            after, seen = cursor, set()
            while True:
                params = {"currentAccountOnly": True, "limit": 50}
                if after:
                    params["cursor"] = after
                page = await call("thread/list", params)
                cards = []
                for raw in page["data"]:
                    if raw.get("parentThreadId") or raw.get("ephemeral"):
                        continue
                    card = self.card(raw, by_path, entries)
                    if not project_id or project_id == "all-windows" or project_id == card["projectId"]:
                        cards.append(card)
                after = page.get("nextCursor")
                if not projects:
                    return {"threads": cards, "nextCursor": after, "source": "codex", "snapshot": False}
                if not after:
                    break
                if after in seen:
                    raise DesktopError("invalid_app_server_thread_list")
                seen.add(after)
            return {"projects": [{"id": "all-windows", "name": "Все чаты"}] + list(entries.values()),
                    "snapshot": False, "newThreadSupported": False, "windowsPanel": True}
        return self.proxy.request(read)

    @staticmethod
    def card(raw, by_path, entries):
        """Показывает только публичные поля. Путь сопоставляется без учёта регистра Windows."""
        cwd = safe_text(raw.get("cwd"), 2048)
        path = ntpath.normcase(cwd)
        native = raw.get("projectId")
        project = by_path.get(path) or (identifier(native) if native else "")
        if path and not project:
            project = "win-" + hashlib.sha256(path.encode()).hexdigest()[:32]
        if project and project not in entries:
            entries[project] = {"id": project, "name": ntpath.basename(cwd) or cwd or project, "cwd": cwd}
        if path and project:
            by_path[path] = project
        return {"id": identifier(raw["id"]), "source": "codex", "projectId": project, "cwd": cwd,
                "title": safe_text(raw.get("name") or raw.get("preview"), 160) or "Без названия",
                "updatedAt": stamp(raw.get("updatedAt"))}

    def known(self, thread_id):
        """Проверяет актуальную принадлежность аккаунту, в том числе у недавно появившегося чата."""
        thread_id = identifier(thread_id)
        async def read(call):
            page = await call("thread/list", {"currentAccountOnly": True, "includedThreadIds": [thread_id], "limit": 1})
            for raw in page["data"]:
                if raw.get("id") == thread_id and not raw.get("parentThreadId") and not raw.get("ephemeral"):
                    known = self.workspaces.projects()
                    paths = {ntpath.normcase(p["cwd"]): p["id"] for p in known if p.get("cwd")}
                    return self.card(raw, paths, {p["id"]: p for p in known})
            raise DesktopError("thread_not_in_desktop_list")
        return self.proxy.request(read)
