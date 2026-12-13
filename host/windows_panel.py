"""Адаптер личной веб-панели для Windows. Источники и возможности проверяются раздельно."""

from datetime import datetime

from app_server_check import VERSION
from desktop_paths import resolve_layout
from desktop_transport import DesktopError
from windows_catalog import Catalog, source_name
from windows_events import EventHistory
from windows_live_catalog import LiveCatalog
from windows_previews import decorate
from windows_history_delivery import history
from windows_models import ModelSender
import windows_pending
from windows_package import require_cli_version
from windows_workspaces import Workspaces


class WindowsPanel:
    """Linux-адаптер не импортирует этот backend; команды приходят только из очереди владельца."""

    model_sender = None

    def __init__(self, config):
        try:
            files = resolve_layout({"appRoot": config["windowsAppRoot"]}, platform="win32", environ={})
        except FileNotFoundError:
            raise OSError("windows_app_package_missing") from None
        self.cli = files["cliPath"]
        if config.get("sharedDesktopProxy") is True:
            require_cli_version(self.cli, VERSION)
        else:
            require_cli_version(self.cli, VERSION, "codex-cli 0.177.4")
        self.catalog = Catalog(config["stateDirectory"])
        self.events = EventHistory(self.catalog)
        self.workspaces = Workspaces(config, self.cli, self.catalog)
        self.proxy = None
        if config.get("sharedDesktopProxy") is True:
            from windows_proxy import SharedDesktop
            self.proxy = SharedDesktop(self.cli)
            self.proxy.check()
        self.use_queue = config.get("nativeCodexQueue") is True
        self.send_enabled = (self.proxy is not None or self.use_queue) and config.get("allowWrites") is True

        if self.send_enabled and self.use_queue and not self.proxy:
            self.model_sender = ModelSender.load(config)

    def panel_capabilities(self):
        """Выдаёт возможности работающего транспорта. Права создавать папку и писать в чат независимы."""
        caps = ["projects", "threads", "chatgpt_threads", "project_dirs"]
        for source, capability in (("codex", "thread"), ("chatgpt", "chatgpt_thread")):
            cards, _ = self.catalog.cards("threads", source)
            if (source == "codex" and (self.proxy or self.events.policy.exists())) or any(
                    (self.catalog.root / (source + "-" + c["id"] + ".private.json")).exists() for c in cards):
                caps.append(capability)
        if self.workspaces.enabled:
            caps.append("register_project")
        if self.send_enabled:
            caps.append("message")
            if self.proxy:
                caps.append("direct_turns")
            elif self.model_sender and self.model_sender.choices():
                caps.append("model_choice")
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
        if source == "codex" and self.proxy and kind in ("projects", "threads"):
            return LiveCatalog(self.proxy, self.workspaces).listing(payload.get("projectId"), payload.get("cursor"),
                                                                projects=kind == "projects")
        if kind == "projects":
            rows, asof = self.catalog.cards("projects", source)
            if source == "codex":
                rows = self.workspaces.projects()
            updated = bool(self.events.updates(source))
            caption = "Все чаты · с обновлениями" if updated else (
                "Все чаты · снимок " + datetime.fromtimestamp(asof).strftime("%d.%m %H:%M"))
            index = self.dispatch("threads", {"source": source}, request_id)
            bundled = {"threadIndex": index} if len(index["threads"]) <= 200 else {}
            return {**bundled, "fastHistory": True, "projects": [{"id": "all-windows", "name": caption}] + rows,
                    "asOf": asof, "snapshot": not updated, "newThreadSupported": False, "windowsPanel": True}
        if kind == "threads":
            rows, asof = self.catalog.cards("threads", source)
            seen = {r["id"] for r in rows}
            rows += [r for r in self.events.discovered(source) if r["id"] not in seen]
            updates = self.events.updates(source)
            rows = [{**r, "updatedAt": max(r.get("updatedAt") or 0, updates[r["id"]])}
                    if r["id"] in updates and self.events.in_scope(r) else r for r in rows]
            rows.sort(key=lambda r: r.get("updatedAt") or 0, reverse=True)
            project = payload.get("projectId")
            if project and project != "all-windows":
                rows = [row for row in rows if row["projectId"] == project]
            return {"threads": rows, "asOf": max([asof, *updates.values()]), "snapshot": not bool(updates),
                    "nextCursor": None, "source": source}
        if kind in ("thread", "message"):
            thread_id = payload.get("threadId")
            card = (LiveCatalog(self.proxy, self.workspaces).known(thread_id) if self.proxy and source == "codex"
                    else self.known(thread_id, source))
            if kind == "thread":
                if self.proxy and source == "codex":
                    return decorate(self.proxy.history(card, payload.get("cursor")), self.catalog.root)
                return history(self.events, card, payload.get("cursor"), self.model_sender)
            if self.send_enabled and source == "codex" and not payload.get("attachmentIds"):
                if self.proxy:
                    return self.proxy.message(card["id"], payload.get("text"), payload.get("reasoning"))
                if "reasoning" in payload:
                    if not self.model_sender or not self.use_queue or not self.events.in_scope(card):
                        raise DesktopError("model_connection_unavailable")
                    return self.model_sender.send(card["id"], payload.get("text"), payload["reasoning"], request_id)
                if self.use_queue and self.events.in_scope(card):
                    return windows_pending.send(self.events, self.cli, card, payload.get("text"), request_id)
        raise DesktopError("windows_live_operation_unavailable")

    def known(self, thread_id, source):
        """ID принимается только из списка Desktop или проверенного события его проекта."""
        try:
            return self.catalog.known(thread_id, source)
        except DesktopError as error:
            if error.code != "thread_not_in_desktop_list":
                raise
            for card in self.events.discovered(source):
                if card["id"] == thread_id:
                    return card
            raise
