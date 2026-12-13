"""Проверяет адрес и получателя пробуждения на временном Windows-пакете, без запуска GUI."""

from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

from desktop_transport import DesktopError
from windows_package import NS
from windows_wake import wake_thread


class WindowsWakeTests(unittest.TestCase):
    THREAD = "00000000-0000-4000-8000-000000000123"

    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        root = Path(self.temp.name) / "app"
        self.cli = root / "resources" / "codex.exe"
        self.app = root / "ChatGPT.exe"
        for target in (self.cli, self.app, root / "Codex.exe", root / "resources/app.asar",
                       root / "resources/plugins/openai-bundled/plugins/codex-app-tools/server.mjs"):
            target.parent.mkdir(parents=True, exist_ok=True)
            target.touch()
        self.manifest = root.parent / "AppxManifest.xml"
        self.manifest.write_text(f'<Package xmlns="{NS[1:-1]}"><Identity Name="OpenAI.Codex"/>'
                                 '<Applications><Application Id="App" Executable="app/ChatGPT.exe"/>'
                                 '</Applications></Package>', encoding="utf8")
        self.open = self.enterContext(patch("windows_wake.os.startfile", create=True))

    def test_only_target_id_reaches_packaged_desktop(self):
        self.assertEqual(wake_thread(self.cli, self.THREAD), {"wakeRequested": True})
        self.open.assert_called_once_with(str(self.app), "open", "--single-argument codex://threads/wake/" + self.THREAD)

    def test_invalid_thread_never_opens_app(self):
        for value in (self.THREAD + "?prompt=hello", self.THREAD + "#", None, self.THREAD.replace("-", "")):
            with self.subTest(value=value), self.assertRaisesRegex(DesktopError, "invalid_thread_id"):
                wake_thread(self.cli, value)
        self.open.assert_not_called()

    def test_cli_and_manifest_must_match_declared_app(self):
        for cli in (self.cli.with_name("other.exe"), self.cli):
            if cli == self.cli:
                self.manifest.write_text("<Package/>", encoding="utf8")
            with self.assertRaisesRegex(DesktopError, "windows_desktop_wake_unavailable"):
                wake_thread(cli, self.THREAD)
        self.open.assert_not_called()

    def test_launch_error_does_not_retry_or_enqueue(self):
        self.open.side_effect = OSError()
        with self.assertRaisesRegex(DesktopError, "windows_desktop_wake_unavailable"):
            wake_thread(self.cli, self.THREAD)
        self.open.assert_called_once()
