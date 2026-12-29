"""Check the private forced command without accessing the host's runtimes."""

from pathlib import Path
import shlex
import subprocess
import sys
import tempfile
import unittest


class LauncherTests(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name)
        self.launcher = self.root / "ssh-gate.sh"
        source = Path(__file__).with_name("ssh-gate.sh").read_text()
        # Keep the production paths fixed. Redirect them only in this fixture.
        self.launcher.write_text(source.replace("/opt/alt/", "./alt/").replace("/usr/bin/", "./usr/bin/"))
        (self.root / "ssh-gate.py").write_text(
            "import os, sys\n"
            "assert sys.flags.ignore_environment and sys.flags.no_user_site\n"
            "assert len(sys.argv) == 1\n"
            "print(os.environ['SSH_ORIGINAL_COMMAND'], flush=True)\n"
            "sys.stdout.buffer.write(sys.stdin.buffer.read())\n"
            "sys.exit(int(os.environ['GATE_RESULT']))\n"
        )

    def interpreter(self, path, probe=0):
        stub = self.root / path
        stub.parent.mkdir(parents=True, exist_ok=True)
        # Simulate the Linux-only pidfd probe even when running tests on macOS.
        stub.write_text(f'#!/bin/sh\nif [ "$4" = -c ]; then exit {probe}; fi\n'
                        f'exec {shlex.quote(sys.executable)} "$@"\n')
        stub.chmod(0o700)

    def launch(self, result=0):
        return subprocess.run(
            ["/bin/sh", str(self.launcher)], cwd=self.root, capture_output=True, input=b"archive\x00data",
            env={"PATH": str(self.root), "SSH_ORIGINAL_COMMAND": "qa-upload sample",
                 "GATE_RESULT": str(result)},
        )

    def test_missing_system_link_and_incompatible_interpreter_leave_input_intact(self):
        self.interpreter("alt/python311/bin/python3", probe=1)
        self.interpreter("alt/python312/bin/python3.12")
        response = self.launch()
        self.assertEqual(response.returncode, 0, response.stderr)
        self.assertEqual(response.stdout, b"qa-upload sample\narchive\x00data")

    def test_no_supported_runtime_never_uses_path(self):
        self.interpreter("python3")
        response = self.launch()
        self.assertEqual(response.returncode, 127)
        self.assertEqual(response.stdout, b"")
        self.assertIn(b"Python", response.stderr)

    def test_gate_failure_is_final(self):
        self.interpreter("alt/python311/bin/python3")
        self.interpreter("usr/bin/python3")
        response = self.launch(result=1)
        self.assertEqual(response.returncode, 1)
        self.assertEqual(response.stdout.count(b"qa-upload sample"), 1)
