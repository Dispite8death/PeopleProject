"""Регрессия для пакета Windows с двумя launcher EXE. Только публичные тестовые файлы."""

import sys
import tempfile
import unittest
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import patch

from desktop_paths import resolve_layout
from windows_package import NS, require_cli_version


class WindowsPackageTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name) / "app"
        plugin = self.root / "resources/plugins/openai-bundled/plugins/codex-app-tools/server.mjs"
        plugin.parent.mkdir(parents=True)
        for name in ("ChatGPT.exe", "Codex.exe", "resources/app.asar", "resources/codex.exe"):
            (self.root / name).write_bytes(b"fixture")
        plugin.write_bytes(b"fixture")

    def manifest(self, executable="app/ChatGPT.exe", identity="OpenAI.Codex"):
        data = (f'<Package xmlns="{NS[1:-1]}"><Identity Name="{identity}"/><Applications>'
                f'<Application Id="Host" Executable="background.exe"/>'
                f'<Application Id="App" Executable="{executable}"/></Applications></Package>')
        (self.root.parent / "AppxManifest.xml").write_text(data, encoding="utf-8")

    def application(self):
        return resolve_layout({"appRoot": str(self.root)}, "win32", {})["appPath"]

    def test_msix_entrypoint_resolves_two_candidates(self):
        for declared, filename in (("app/ChatGPT.exe", "ChatGPT.exe"), (r"App\Codex.exe", "Codex.exe")):
            with self.subTest(declared=declared):
                self.manifest(declared)
                self.assertEqual(self.application(), str(self.root / filename))

    def test_unknown_package_and_unlisted_executable_keep_ambiguity(self):
        for path, name in (("app/ChatGPT.exe", "other"), ("../app/ChatGPT.exe", "OpenAI.Codex")):
            with self.subTest(executable=path, package=name):
                self.manifest(path, name)
                with self.assertRaisesRegex(OSError, "desktop_app_path_required"):
                    self.application()

    def test_windows_bootstrap_stops_before_requesting_a_session_on_version_mismatch(self):
        operator_dir = Path(__file__).resolve().parents[1] / "operator"
        with patch.object(sys, "path", [str(operator_dir)] + sys.path):
            import manage
        self.manifest()
        args = SimpleNamespace(app_root=str(self.root), cli_path=None, plugin_path=None,
                               app_path=None, app_asar_path=None)
        with patch.object(sys, "platform", "win32"), patch.dict("os.environ", {}, clear=True), \
                patch("windows_package.subprocess.run", return_value=SimpleNamespace(returncode=0, stdout="new")), \
                patch("refresh_context.refresh") as refresh:
            with self.assertRaisesRegex(OSError, "unsupported_desktop_version"):
                manage.bootstrap("config.json", {"contextFile": "unused"}, args)
        refresh.assert_not_called()

    def test_matching_version_passes_windows_preflight(self):
        with patch("windows_package.subprocess.run", return_value=SimpleNamespace(returncode=0, stdout="pinned\n")):
            require_cli_version("fixture.exe", "pinned")
