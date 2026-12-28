"""Verify QA runner annotations without opening any real SSH connections."""

from contextlib import ExitStack, redirect_stdout
import io
import json
import os
from pathlib import Path
import subprocess
import tempfile
import unittest
from unittest.mock import patch

import deploy
from test_target import FAKE_DIGEST, FAKE_TARGET

COMMIT = "a" * 40
SECRET = "private-fixture-value"


class DeploymentAnnotationTests(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        archive = Path(tmp.name) / "release.tar.gz"
        archive.write_bytes(b"fixture")
        stack = ExitStack()
        self.addCleanup(stack.close)
        self.output = io.StringIO()
        stack.enter_context(redirect_stdout(self.output))
        stack.enter_context(patch.dict(os.environ, {
            "GITHUB_REPOSITORY": FAKE_TARGET["repository"], "GITHUB_REF": "refs/heads/qa",
            "GITHUB_EVENT_NAME": "push", "GITHUB_SHA": COMMIT,
            "GITHUB_RUN_ID": "123", "GITHUB_RUN_ATTEMPT": "1",
            "QA_SSH_PRIVATE_KEY": SECRET, "QA_SSH_KNOWN_HOSTS": SECRET,
            "QA_DEPLOY_TARGET": json.dumps(FAKE_TARGET),
        }, clear=True))
        stack.enter_context(patch("target.ACCOUNT_DIGEST", FAKE_DIGEST))
        stack.enter_context(patch("sys.argv", ["deploy.py", str(archive)]))
        self.verify = stack.enter_context(patch.object(deploy, "verify_release", return_value="0" * 64))
        self.ssh = stack.enter_context(patch.object(subprocess, "run"))

    def assert_failure(self, message):
        with self.assertRaises(SystemExit) as exit_code:
            deploy.main()
        self.assertEqual(exit_code.exception.code, 1)
        lines = [line for line in self.output.getvalue().splitlines() if not line.startswith("::add-mask::")]
        self.assertEqual(lines, ["::error title=QA deployment failed::" + message])
        self.assertNotIn(SECRET, self.output.getvalue())

    def test_bad_archive_stops_before_ssh(self):
        self.verify.side_effect = ValueError(SECRET)
        self.assert_failure("Verify downloaded QA archive - Check the inputs for this step")
        self.ssh.assert_not_called()

    def test_upload_hides_command_and_untrusted_output(self):
        diagnostic = f"{SECRET}@192.0.2.1: Permission denied (publickey).\n::error::{SECRET}".encode()
        self.ssh.side_effect = subprocess.CalledProcessError(255, [SECRET], stderr=diagnostic)
        self.assert_failure("Upload QA archive - SSH authentication was denied")
        self.ssh.assert_called_once()

    def test_connect_timeout_does_not_disclose_the_host(self):
        diagnostic = b"ssh: connect to host 192.0.2.1 port 65002: Connection timed out"
        self.ssh.side_effect = subprocess.CalledProcessError(255, [SECRET], stderr=diagnostic)
        self.assert_failure("Upload QA archive - SSH connection timed out")

    def test_remote_stage_takes_priority_over_generic_refusal(self):
        diagnostic = f"QA deployment failed during review_migrations: {SECRET}\nQA command refused.".encode()
        self.ssh.side_effect = [None, subprocess.CalledProcessError(1, [SECRET], stderr=diagnostic)]
        self.assert_failure("Deploy QA release - Server failed during review_migrations. "
                            "Check the private QA deployment record")

    def test_unrecognized_message_and_stage_stay_private(self):
        diagnostic = f"QA deployment failed during {SECRET}: {SECRET}".encode() + b"\\xff"
        self.ssh.side_effect = [None, subprocess.CalledProcessError(1, [SECRET], stderr=diagnostic)]
        self.assert_failure("Deploy QA release - Remote command exited with code 1")

    def test_status_timeout_hides_ssh_arguments(self):
        self.ssh.side_effect = [None, None, subprocess.TimeoutExpired([SECRET], 30)]
        self.assert_failure("Confirm active QA release - Operation timed out")

    def test_wrong_active_release_is_still_a_failure(self):
        response = json.dumps({"release": SECRET, "commit": COMMIT}).encode()
        self.ssh.side_effect = [None, None, subprocess.CompletedProcess([], 0, response)]
        self.assert_failure("Confirm active QA release - Active release or commit mismatch")

    def test_success_still_checks_status_and_captures_all_ssh_output(self):
        response = json.dumps({"release": "qa-aaaaaaaaaaaa-123-1", "commit": COMMIT}).encode()
        self.ssh.side_effect = [None, None, subprocess.CompletedProcess([], 0, response)]
        deploy.main()
        self.assertIn("QA deployment verified", self.output.getvalue())
        self.assertNotIn("::error", self.output.getvalue())
        self.assertEqual(self.ssh.call_count, 3)
        for call in self.ssh.call_args_list:
            self.assertTrue(call.kwargs["capture_output"])
            self.assertTrue(call.kwargs["check"])
            self.assertNotIn(SECRET, call.kwargs["env"].values())
