"""Явные public layout/pins: временные файлы, без Codex/сокетов/реестра Windows."""

import os
import tempfile
import unittest
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import patch

from desktop_paths import resolve_layout
from desktop_transport import DesktopError, NativeDesktop
from test_windows_pipe import ENDPOINT


class DesktopPathsTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.root = Path(self.temp.name) / "Application"
        self.resources = self.root / "resources"
        self.plugin = self.resources / "plugins/openai-bundled/plugins/codex-app-tools/server.mjs"
        self.plugin.parent.mkdir(parents=True)
        for path in (self.plugin, self.root / "Codex.exe", self.resources / "codex.exe", self.resources / "app.asar"):
            path.write_bytes(b"SYNTHETIC_PUBLIC_FILE")
        self.layout = {"appRoot": str(self.root)}

    def tearDown(self): self.temp.cleanup()

    def test_explicit_windows_root_resolves_only_known_existing_candidates(self):
        result = resolve_layout(self.layout, "win32", {})
        self.assertEqual(result["cliPath"], str(self.resources / "codex.exe"))
        self.assertEqual(result["appPath"], str(self.root / "Codex.exe"))
        self.assertEqual(result["pluginPath"], str(self.plugin))

    def test_windows_requires_explicit_root_or_explicit_resources_environment(self):
        with self.assertRaisesRegex(OSError, "desktop_app_root_required"):
            resolve_layout(None, "win32", {})
        result = resolve_layout(None, "win32", {"CODEX_ELECTRON_RESOURCES_PATH": str(self.resources)})
        self.assertEqual(result["appAsarPath"], str(self.resources / "app.asar"))

    def test_cli_override_is_allowed_only_inside_trusted_root(self):
        alternate = self.root / "approved-cli.exe"
        alternate.write_bytes(b"FIXTURE")
        result = resolve_layout({**self.layout, "cliPath": str(alternate)}, "win32", {})
        self.assertEqual(result["cliPath"], str(alternate))
        outside = Path(self.temp.name) / "other.exe"
        outside.write_bytes(b"OTHER")
        with self.assertRaisesRegex(OSError, "desktop_path_outside_app_root"):
            resolve_layout({**self.layout, "cliPath": str(outside)}, "win32", {})
        with self.assertRaisesRegex(OSError, "desktop_path_outside_app_root"):
            resolve_layout(self.layout, "win32", {"CODEX_CLI_PATH": str(outside)})

    def test_no_descriptors_ids_or_unknown_fields_can_be_supplied_in_layout(self):
        for field in ("socketPath", "callerThreadId", "token", "resourcesPath"):
            with self.subTest(field=field), self.assertRaisesRegex(OSError, "invalid_desktop_layout"):
                resolve_layout({**self.layout, field: "never-used"}, "win32", {})

    def test_symlink_files_and_parent_components_cannot_escape(self):
        outside = Path(self.temp.name) / "outside.exe"
        outside.write_bytes(b"OUTSIDE")
        alias = self.root / "alias.exe"
        alias.symlink_to(outside)
        with self.assertRaises(OSError):
            resolve_layout({**self.layout, "cliPath": str(alias)}, "win32", {})
        inside = self.root / "inside"
        inside.mkdir()
        alias.unlink()
        alias.symlink_to(self.resources / "codex.exe")
        with self.assertRaisesRegex(OSError, "unsafe_desktop_layout_path"):
            resolve_layout({**self.layout, "cliPath": str(alias)}, "win32", {})

    def test_ambiguous_app_candidates_require_explicit_app_path(self):
        other = self.root / "ChatGPT.exe"
        other.write_bytes(b"FIXTURE")
        with self.assertRaisesRegex(OSError, "desktop_app_path_required"):
            resolve_layout(self.layout, "win32", {})
        result = resolve_layout({**self.layout, "appPath": str(other)}, "win32", {})
        self.assertEqual(result["appPath"], str(other))

    def test_platform_without_implementation_fails_closed(self):
        with self.assertRaisesRegex(OSError, "unsupported_desktop_platform"):
            resolve_layout(self.layout, "darwin", {})

    def test_real_executor_env_is_required_before_layout_or_peer_capture(self):
        with patch.dict(os.environ, {}, clear=True), patch("desktop_paths.resolve_layout") as resolver:
            with self.assertRaisesRegex(DesktopError, "missing_executor_context"):
                NativeDesktop.from_environment(layout=self.layout)
        resolver.assert_not_called()

    def test_windows_bootstrap_pins_files_and_peer_without_rpc_or_fake_caller(self):
        env = {"CODEX_APP_TOOLS_PIPE_PATH": ENDPOINT, "CODEX_THREAD_ID": "synthetic-real-env"}
        peer = {"pid": 10, "created": 20, "sid": "S-1-test", "exePath": str(self.root / "Codex.exe"), "exeSha256": "a" * 64}
        with patch.dict(os.environ, env, clear=True), patch("desktop_transport.sys.platform", "win32"):
            with patch("windows_pipe.capture_identity", return_value=peer) as capture:
                native = NativeDesktop.from_environment(layout=self.layout)
        capture.assert_called_once_with(ENDPOINT, str(self.root / "Codex.exe"))
        self.assertEqual(native.context["callerThreadId"], "synthetic-real-env")
        self.assertEqual(native.context["windowsPeer"], peer)
        self.assertNotIn("socketIdentity", native.context)
        self.assertFalse(native.allow_mutations)
        for label in ("cli", "plugin", "app", "appAsar"):
            self.assertEqual(len(native.context[label + "Sha256"]), 64)

    def test_linux_descriptor_cannot_be_silently_reused_on_windows(self):
        with patch("desktop_transport.sys.platform", "win32"):
            with self.assertRaisesRegex(DesktopError, "desktop_platform_mismatch"):
                NativeDesktop({}).verify()

    def test_exact_version_gate_still_blocks_unreviewed_windows_version(self):
        context = {"platform": "win32", "socketPath": ENDPOINT, "windowsPeer": {}}
        paths = resolve_layout(self.layout, "win32", {})
        context.update(paths)
        for label in ("cli", "plugin", "app", "appAsar"):
            path = Path(paths[label + "Path"])
            context[label + "Identity"] = NativeDesktop._file_identity(path)
            context[label + "Sha256"] = NativeDesktop._digest(path)
        with patch("desktop_transport.sys.platform", "win32"):
            with patch("desktop_transport.subprocess.run", return_value=SimpleNamespace(returncode=0, stdout="different version")):
                with self.assertRaisesRegex(DesktopError, "unsupported_desktop_version"):
                    NativeDesktop(context).verify()


if __name__ == "__main__": unittest.main()
