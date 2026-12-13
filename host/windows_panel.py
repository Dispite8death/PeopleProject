"""Адаптер личной веб-панели для Windows. Источники и возможности проверяются раздельно."""

from datetime import datetime

from app_server_check import VERSION
from desktop_paths import resolve_layout
from desktop_transport import DesktopError
from windows_catalog import Catalog, source_name
from windows_package import require_cli_version
from windows_workspaces import Workspaces


class WindowsPanel:
    """Linux-адаптер не импортирует этот backend; команды приходят только из очереди владельца."""

    def __init__(self, config):
        files = resolve_layout({"appRoot": config["windowsAppRoot"]}, platform="win32", environ={})
        self.cli = files["cliPath"]
        require_cli_version(self.cli, VERSION)
        self.catalog = Catalog(config["stateDirectory"])
        self.workspaces = Workspaces(config, self.cli, self.catalog)
        self.proxy = None
        if config.get("sharedDesktopProxy") is True:
            from windows_proxy import SharedDesktop
            self.proxy = SharedDesktop(self.cli)
            self.proxy.check()
        self.send_enabled = self.proxy is not None and config.get("allowWrites") is True

    def panel_capabilities(self):
        """Выдаёт возможности работающего транспорта. Права создавать папку и писать в чат независимы."""
        caps = ["projects", "threads", "chatgpt_threads", "project_dirs"]
        for source, capability in (("codex", "thread"), ("chatgpt", "chatgpt_thread")):
            cards, _ = self.catalog.cards("threads", source)
            if (source == "codex" and self.proxy) or any(
                    (self.catalog.root / (source + "-" + c["id"] + ".private.json")).exists() for c in cards):
                caps.append(capability)
        if self.workspaces.enabled:
            caps.append("register_project")
        if self.send_enabled:
            caps.append("message")
        return caps

    def dispatch(self, kind, payload, request_id):
        """Проекты создаются под ReposAI. Для отправки требуется уже загруженный сервером ID."""
        source = source_name(payload.get("source", "codex"))
        if kind in ("project_dirs", "register_project") and source != "codex":
            raise DesktopError("project_source_must_be_codex")
        if kind == "project_dirs":
            return self.workspaces.directories()
        if kind == "register_project":
            return self.workspaces.register(payload.get("directoryName"), payload.get("mode"))
        if kind == "projects":
            rows, asof = self.catalog.cards("projects", source)
            if source == "codex":
                rows = self.workspaces.projects()
            caption = "Все чаты · снимок " + datetime.fromtimestamp(asof).strftime("%d.%m %H:%M")
            return {"projects": [{"id": "all-windows", "name": caption}] + rows,
                    "asOf": asof, "snapshot": True, "newThreadSupported": False}
        if kind == "threads":
            rows, asof = self.catalog.cards("threads", source)
            project = payload.get("projectId")
            if project and project != "all-windows":
                rows = [row for row in rows if row["projectId"] == project]
            return {"threads": rows, "asOf": asof, "snapshot": True, "nextCursor": None, "source": source}
        if kind in ("thread", "message"):
            card = self.catalog.known(payload.get("threadId"), source)
            if kind == "thread":
                if self.proxy and source == "codex":
                    return self.proxy.history(card, payload.get("cursor"))
                return self.catalog.page(card["id"], source)
            if self.send_enabled and source == "codex" and not payload.get("attachmentIds"):
                return self.proxy.message(card["id"], payload.get("text"))
        raise DesktopError("windows_live_operation_unavailable")
