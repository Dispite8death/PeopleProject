"""Только synthetic descriptor/tmp; настоящий executor/desktop здесь не используется."""

import json
import os
import tempfile
import unittest
from pathlib import Path
from unittest.mock import Mock, patch

from desktop_transport import DesktopError
from refresh_context import refresh


class ContextTests(unittest.TestCase):
    def test_refresh_is_read_only_atomic_private_and_does_not_print_context(self):
        with tempfile.TemporaryDirectory() as root:
            output = Path(root) / "private" / "context.private.json"
            native = Mock(context={"socketPath": "/synthetic/socket", "callerThreadId": "synthetic-thread"})
            with patch("refresh_context.NativeDesktop.from_environment", return_value=native) as factory:
                result = refresh(output)
            factory.assert_called_once_with(allow_mutations=False)
            native.call.assert_called_once_with("list_projects", {})
            self.assertEqual(json.loads(output.read_text()), native.context)
            self.assertEqual(output.stat().st_mode & 0o777, 0o600)
            self.assertEqual(output.parent.stat().st_mode & 0o777, 0o700)
            self.assertEqual(result, {"refreshed": True, "nativeWriteCalls": 0, "bridgeRestartRequired": True})
            self.assertNotIn("synthetic-thread", json.dumps(result))

    def test_symlink_output_and_world_accessible_parent_rejected_before_native(self):
        with tempfile.TemporaryDirectory() as root:
            parent = Path(root)
            destination = parent / "real"
            destination.write_text("untouched")
            link = parent / "link"
            link.symlink_to(destination)
            with patch("refresh_context.NativeDesktop.from_environment") as factory:
                with self.assertRaisesRegex(DesktopError, "unsafe_existing_context"):
                    refresh(link)
                factory.assert_not_called()
            parent.chmod(0o755)
            with patch("refresh_context.NativeDesktop.from_environment") as factory:
                with self.assertRaisesRegex(DesktopError, "unsafe_context_directory"):
                    refresh(parent / "new-context")
                factory.assert_not_called()

    def test_failed_native_check_does_not_replace_previous_descriptor(self):
        with tempfile.TemporaryDirectory() as root:
            output = Path(root) / "context"
            output.write_text("previous")
            output.chmod(0o600)
            native = Mock()
            native.verify.side_effect = DesktopError("desktop_socket_changed")
            with patch("refresh_context.NativeDesktop.from_environment", return_value=native):
                with self.assertRaisesRegex(DesktopError, "desktop_socket_changed"):
                    refresh(output)
            self.assertEqual(output.read_text(), "previous")


if __name__ == "__main__":
    unittest.main()
