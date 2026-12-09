"""Только temporary dirs + fake native. Настоящие проекты и desktop не изменяются."""

import os
import subprocess
import tempfile
import unittest
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import patch

from agent import Agent
from desktop_transport import DesktopError
from ledger import Ledger
from project_registry import ProjectRegistry
from relay_client import RelayError


class RegistryFixture:
    def __init__(self):
        self.rows = []
        self.verifications = 0
        self.desktop = SimpleNamespace(context={"appPath": "/fake-app"}, verify_app=self.verify)

    def verify(self): self.verifications += 1
    def projects(self): return {"projects": list(self.rows)}
    def registered(self, app, path):
        self.rows.append({"id": "native-real-project-id", "cwd": str(path)})


class ProjectTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.base = Path(self.temp.name) / "projects"
        self.base.mkdir()
        self.fixture = RegistryFixture()
        self.registry = ProjectRegistry({"baseDirectory": str(self.base), "allowWrites": True,
                                         "allowProjectRegistration": True}, self.fixture)

    def tearDown(self): self.temp.cleanup()

    def register(self, name, mode):
        with patch.object(self.registry, "_primary_running", return_value=True):
            with patch.object(self.registry, "_invoke", side_effect=self.fixture.registered) as invoke:
                result = self.registry.register(name, mode)
                return result, invoke

    def test_create_directory_0700_and_return_only_native_project_id(self):
        result, invoke = self.register("Тест проекта", "create")
        self.assertEqual(result, {"projectId": "native-real-project-id",
                         "cwd": str(self.base / "Тест проекта"), "accepted": True})
        self.assertEqual((self.base / "Тест проекта").stat().st_mode & 0o777, 0o700)
        self.assertEqual(invoke.call_count, 1)
        self.assertEqual(self.fixture.verifications, 1)

    def test_registration_is_separately_disabled_by_default(self):
        registry = ProjectRegistry({"baseDirectory": str(self.base), "allowWrites": True}, self.fixture)
        self.assertFalse(registry.directories()["canCreate"])
        with self.assertRaisesRegex(DesktopError, "project_registration_disabled"):
            registry.register("not-created", "create")
        self.assertEqual(list(self.base.iterdir()), [])

    def test_existing_real_immediate_child_registers(self):
        (self.base / "existing").mkdir()
        result, _ = self.register("existing", "existing")
        self.assertTrue(result["accepted"])

    def test_create_never_overwrites_existing_directory_or_files(self):
        path = self.base / "existing"
        path.mkdir()
        (path / "keep.txt").write_text("keep")
        with self.assertRaisesRegex(DesktopError, "project_directory_already_exists"):
            self.register("existing", "create")
        self.assertEqual((path / "keep.txt").read_text(), "keep")

    def test_invalid_names_rejected_without_any_directory_creation(self):
        for name in ("", ".", "..", ".hidden", "../escape", "a/b", "a\\b", "a:b", "\n", " trailing ", "x" * 81):
            with self.assertRaisesRegex(DesktopError, "invalid_project_directory_name"):
                self.register(name, "create")
        self.assertEqual(list(self.base.iterdir()), [])

    def test_child_symlink_cannot_escape_or_register(self):
        outside = Path(self.temp.name) / "outside"
        outside.mkdir()
        (self.base / "escape").symlink_to(outside, target_is_directory=True)
        with self.assertRaisesRegex(DesktopError, "project_directory_not_real_directory"):
            self.register("escape", "existing")
        self.assertEqual(list(outside.iterdir()), [])

    def test_file_is_not_existing_directory(self):
        (self.base / "file").write_text("untouched")
        with self.assertRaisesRegex(DesktopError, "project_directory_not_real_directory"):
            self.register("file", "existing")

    def test_existing_missing_does_not_create(self):
        with self.assertRaisesRegex(DesktopError, "project_directory_not_found"):
            self.register("missing", "existing")
        self.assertFalse((self.base / "missing").exists())

    def test_read_only_configuration_prevents_mkdir_and_registration(self):
        self.registry.allow_writes = False
        with self.assertRaisesRegex(DesktopError, "mutation_disabled"):
            self.register("not-created", "create")
        self.assertEqual(list(self.base.iterdir()), [])

    def test_primary_absent_does_not_start_app_or_create_directory(self):
        with patch.object(self.registry, "_primary_running", return_value=False):
            with patch.object(self.registry, "_invoke") as invoke:
                with self.assertRaisesRegex(DesktopError, "desktop_primary_not_running"):
                    self.registry.register("not-created", "create")
                self.assertFalse(invoke.called)
        self.assertEqual(list(self.base.iterdir()), [])

    def test_failed_app_fingerprint_prevents_mkdir(self):
        with patch.object(self.fixture.desktop, "verify_app", side_effect=DesktopError("desktop_app_changed")):
            with self.assertRaisesRegex(DesktopError, "desktop_app_changed"):
                self.register("not-created", "create")
        self.assertEqual(list(self.base.iterdir()), [])

    def test_already_native_registered_existing_does_not_switch_composer(self):
        path = self.base / "known"
        path.mkdir()
        self.fixture.registered("unused", path)
        result, invoke = self.register("known", "existing")
        self.assertEqual(result["projectId"], "native-real-project-id")
        self.assertFalse(invoke.called)

    def test_unknown_registration_result_is_uncertain_without_repeating_command(self):
        (self.base / "existing").mkdir()
        with patch.object(self.registry, "_primary_running", return_value=True):
            with patch.object(self.registry, "_invoke") as invoke:
                with patch("project_registry.time.monotonic", side_effect=[0, 20]):
                    with self.assertRaisesRegex(DesktopError, "delivery_uncertain"):
                        self.registry.register("existing", "existing")
                self.assertEqual(invoke.call_count, 1)

    def test_primary_command_is_argv_without_shell(self):
        with patch("project_registry.subprocess.run", return_value=SimpleNamespace(returncode=0)) as run:
            ProjectRegistry._invoke("/fake-app", self.base / "space name")
            self.assertEqual(run.call_args.args[0], ["/fake-app", "--open-project", str(self.base / "space name")])
            self.assertNotIn("shell", run.call_args.kwargs)

    def test_only_actual_primary_role_counts_not_renderer_or_zygote(self):
        self.assertTrue(ProjectRegistry._primary_role(bytes([0]).join([b"/fake-app", b""])))
        for role in (b"--type=renderer", b"--type=zygote", b"--type=utility", b"--type"):
            self.assertFalse(ProjectRegistry._primary_role(bytes([0]).join([b"/fake-app", role, b""])))
        self.assertFalse(ProjectRegistry._primary_role(b""))

    def test_primary_timeout_is_uncertain(self):
        with patch("project_registry.subprocess.run", side_effect=subprocess.TimeoutExpired("not printed", 15)):
            with self.assertRaisesRegex(DesktopError, "delivery_uncertain"):
                ProjectRegistry._invoke("/fake-app", self.base / "test")

    def test_listing_excludes_symlinks_files_hidden_and_uses_configured_base_only(self):
        (self.base / "visible").mkdir()
        (self.base / ".hidden").mkdir()
        (self.base / "file").write_text("x")
        (self.base / "link").symlink_to(self.base / "visible", target_is_directory=True)
        self.fixture.registered("unused", self.base / "visible")
        result = self.registry.directories()
        self.assertEqual([x["name"] for x in result["directories"]], ["visible"])
        self.assertTrue(result["directories"][0]["registered"])

    def test_base_symlink_and_swapped_inode_rejected(self):
        link = Path(self.temp.name) / "link"
        link.symlink_to(self.base, target_is_directory=True)
        with self.assertRaisesRegex(DesktopError, "unsafe_project_base"):
            ProjectRegistry({"baseDirectory": str(link)}, self.fixture)
        self.base.rename(self.base.with_name("old-base"))
        self.base.mkdir()
        with self.assertRaisesRegex(DesktopError, "project_base_changed"):
            self.registry.directories()

    def test_agent_disallows_non_codex_registration(self):
        with self.assertRaisesRegex(RelayError, "project_source_must_be_codex"):
            Agent.validate("register_project", {"source": "chatgpt"}, "job")

    def test_registry_claim_crash_never_replays_registration(self):
        ledger = Ledger(Path(self.temp.name) / "journal", "host")
        job = {"id": "register1", "kind": "register_project", "payload": {
               "directoryName": "fixture", "mode": "create", "requestId": "register1"}}
        ledger.claim(job)
        ledger.close()
        recovered = Ledger(Path(self.temp.name) / "journal", "host")
        self.assertFalse(recovered.claim(job))
        self.assertEqual(recovered.pending()[0][1]["state"], "uncertain")
        recovered.close()


if __name__ == "__main__":
    unittest.main()
