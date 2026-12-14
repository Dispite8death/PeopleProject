"""Подмена общего сервера Linux и проверка маршрутизации без работы с запущенными чатами."""

import asyncio
import os
from pathlib import Path
import stat
from types import SimpleNamespace
import unittest
from unittest.mock import patch
from uuid import uuid4

from desktop_transport import DesktopError, NativeDesktop
from linux_panel import LinuxPanel
from test_linux_panel import Desktop


class AppServer:
    """Имитирует текущее состояние загруженных чатов той же учётной записи."""

    def __init__(self, desktop):
        self.desktop = desktop
        self.loaded = [desktop.current, desktop.idle, desktop.active]
        self.out = []
        self.turn = "turn"
        self.fail = False

    def request(self, operation):
        return asyncio.run(operation(self.call))

    async def call(self, method, args):
        if method == "thread/list":
            assert args["currentAccountOnly"] is True
            identity = args["includedThreadIds"][0]
            state = self.desktop.card(identity)["status"]
            return {"data": [{"id": identity, "status": {"type": state}}]}
        if method == "thread/loaded/list":
            return {"data": self.loaded}
        if method == "thread/turns/list":
            return {"data": [{"id": self.turn, "status": "inProgress"}]}
        if method in ("turn/steer", "turn/start"):
            self.out.append((method, args))
            if self.fail:
                raise OSError("lost receipt")
            return {"turnId": self.turn, "turn": {"id": "started"}}
        raise AssertionError("unexpected operation")


class ProxyTests(unittest.TestCase):
    def setUp(self):
        self.d = Desktop()
        self.panel = LinuxPanel(self.d, {"sharedDesktopProxy": False})
        self.proxy = self.panel.proxy
        self.server = AppServer(self.d)
        self.proxy.request = self.server.request
        self.endpoint = self.enterContext(patch("linux_proxy.endpoint", return_value=(1, 2)))

    def test_active_and_idle_while_third_is_open(self):
        self.assertTrue(self.proxy.check())
        self.assertTrue(self.panel.message(self.d.active, "a", "one")["steered"])
        self.assertFalse(self.panel.message(self.d.idle, "b", "two")["steered"])
        first, second = self.server.out
        self.assertEqual((first[0], first[1]["threadId"]), ("turn/steer", self.d.active))
        self.assertEqual(first[1]["expectedTurnId"], self.server.turn)
        self.assertEqual((second[0], second[1]["threadId"]), ("turn/start", self.d.idle))
        self.assertFalse(self.d.out)

    def test_unknown_daemon_is_not_used(self):
        self.server.turn = "not-the-desktop-turn"
        self.assertFalse(self.proxy.check())
        self.panel.message(self.d.active, "a", "one")
        self.assertEqual(len(self.d.out), 1)
        self.assertFalse(self.server.out)

    def test_dormant_thread_goes_straight_to_desktop(self):
        self.assertTrue(self.proxy.check())
        self.server.loaded.remove(self.d.idle)
        self.panel.message(self.d.idle, "wake", "one")
        self.assertEqual(self.d.out[0][1]["threadId"], self.d.idle)
        self.assertFalse(self.server.out)

    def test_uncertain_direct_write_cannot_trigger_native_send(self):
        self.assertTrue(self.proxy.check())
        self.server.fail = True
        with self.assertRaisesRegex(DesktopError, "delivery_uncertain"):
            self.panel.message(self.d.active, "a", "one")
        self.assertEqual(len(self.server.out), 1)
        self.assertFalse(self.d.out)

    def test_replaced_socket_revokes_direct_capability(self):
        self.assertTrue(self.proxy.check())
        self.endpoint.return_value = (1, 3)
        self.assertFalse(self.proxy.available())
        with self.assertRaisesRegex(DesktopError, "shared_desktop_unverified"):
            self.proxy.message(self.d.idle, "no")
        self.assertFalse(self.server.out)


@unittest.skipUnless(hasattr(os, "getuid"), "Linux uid")
class EndpointTests(unittest.TestCase):
    def test_uid_scoped_socket_and_permissions(self):
        uid = os.getuid()
        path = f"/tmp/codex-app-tools-{uid}/{uuid4()}.sock"
        context = {"socketPath": path, "socketIdentity": [2, 3]}
        client = NativeDesktop(context)
        folder = SimpleNamespace(st_mode=stat.S_IFDIR | 0o700, st_uid=uid)
        sock = SimpleNamespace(st_mode=stat.S_IFSOCK | 0o600, st_uid=uid, st_dev=2, st_ino=3)

        def info(obj):
            return sock if str(obj) == path else folder

        with patch.object(Path, "lstat", info), patch.object(Path, "resolve", lambda p: p):
            client._verify_endpoint("linux")
            folder.st_mode |= 0o020
            with self.assertRaisesRegex(DesktopError, "unsafe_socket_directory"):
                client._verify_endpoint("linux")
            folder.st_mode = stat.S_IFDIR | 0o700
            sock.st_uid += 1
            with self.assertRaisesRegex(DesktopError, "socket_owner_mismatch"):
                client._verify_endpoint("linux")
            context["socketPath"] = path.replace(".sock", ".other")
            with self.assertRaisesRegex(DesktopError, "unexpected_socket_path"):
                client._verify_endpoint("linux")
