"""Проверка регистрации и сигналов только во временном каталоге Linux."""

import json
from pathlib import Path
import shlex
import subprocess
import sys
import tempfile
import unittest
import uuid

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "operator"))
import linux_hook_setup as setup


@unittest.skipUnless(sys.platform == "linux", "только Linux")
class HookTests(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory(prefix="hook тест '")
        self.addCleanup(temp.cleanup)
        base = Path(temp.name)
        self.file = base / "hooks.json"
        self.root = base / "hook files"

    def run_action(self, action):
        return setup.configure(self.file, self.root, action)

    def test_preserve_and_remove(self):
        other = {"hooks": [{"type": "command", "command": "test-only"}]}
        self.file.write_text(json.dumps({"custom": 1, "hooks": {"Stop": [other]}}))
        self.file.chmod(0o600)
        self.assertTrue(self.run_action("install")["changed"])
        self.assertFalse(self.run_action("install")["changed"])
        self.assertEqual(self.run_action("status")["registered"], 2)
        self.assertEqual(self.file.stat().st_mode & 0o777, 0o600)
        self.run_action("remove")
        data = json.loads(self.file.read_text())
        self.assertEqual(data["custom"], 1)
        self.assertEqual(data["hooks"]["Stop"], [other])
        self.assertFalse(self.run_action("remove")["changed"])

    def test_stdin_and_scope(self):
        self.run_action("install")
        hooks = json.loads(self.file.read_text())["hooks"]
        thread = str(uuid.uuid4())
        event = {"session_id": thread, "prompt": "PRIVATE", "last_assistant_message": "PRIVATE"}
        start = setup.signals.watch(self.root, thread)
        for name in ("UserPromptSubmit", "Stop"):
            command = shlex.split(hooks[name][0]["hooks"][0]["command"])
            for change in ({"agent_id": "child"}, {"session_id": str(uuid.uuid4())}, {}):
                data = json.dumps({**event, "hook_event_name": name, **change})
                result = subprocess.run(command, input=data, text=True, capture_output=True, check=True)
                self.assertEqual((result.stdout.strip(), result.stderr), ("{}", ""))
                end = setup.signals.watch(self.root, thread)
                self.assertEqual(start == end, bool(change))
                start = end
        self.assertEqual([p.read_bytes() for p in self.root.glob("*.watch")], [b""])

    def test_reject_bad_config(self):
        self.file.write_text("{")
        self.file.chmod(0o600)
        with self.assertRaises(ValueError):
            self.run_action("install")
        self.assertEqual(self.file.read_text(), "{")
        linked = self.file.with_name("link")
        linked.symlink_to(self.file)
        with self.assertRaises(OSError):
            setup.configure(linked, self.root, "install")


if __name__ == "__main__":
    unittest.main()
