"""Verify QA runner annotations without opening any real SSH connections."""

from contextlib import ExitStack, redirect_stdout
import io
import json
import os
from pathlib import Path
import subprocess
import tempfile
import unittest
from unittest.mock import call, patch

import deploy
from test_target import FAKE_DIGEST, FAKE_TARGET

COMMIT = "a" * 40
SECRET = "private-fixture-value"
EMPTY = subprocess.CompletedProcess([], 0, b'{"status":"uninitialized","release":null,"commit":null}')
ACTIVE = subprocess.CompletedProcess([], 0, json.dumps({
    "status": "ok", "release": "qa-aaaaaaaaaaaa-123-1", "commit": COMMIT,
}).encode())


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
        self.sleep = stack.enter_context(patch.object(deploy.time, "sleep"))

    def assert_failure(self, message):
        with self.assertRaises(SystemExit) as exit_code:
            deploy.main()
        self.assertEqual(exit_code.exception.code, 1)
        lines = [line for line in self.output.getvalue().splitlines() if not line.startswith(("::add-mask::", "::notice::"))]
        self.assertEqual(lines, ["::error title=QA deployment failed::" + message])
        self.assertNotIn(SECRET, self.output.getvalue())

    def test_bad_archive_stops_before_ssh(self):
        self.verify.side_effect = ValueError(SECRET)
        self.assert_failure("Verify downloaded QA archive - Check the inputs for this step")
        self.ssh.assert_not_called()

    def test_upload_hides_command_and_untrusted_output(self):
        diagnostic = f"{SECRET}@192.0.2.1: Permission denied (publickey).\n::error::{SECRET}".encode()
        self.ssh.side_effect = [ACTIVE, subprocess.CalledProcessError(255, [SECRET], stderr=diagnostic)]
        self.assert_failure("Upload QA archive - SSH authentication was denied")
        self.assertEqual(self.ssh.call_count, 2)
        self.sleep.assert_not_called()

    def test_connect_timeout_does_not_disclose_the_host(self):
        diagnostic = b"ssh: connect to host 192.0.2.11 port 65002: Connection timed out"
        self.ssh.side_effect = subprocess.CalledProcessError(255, [SECRET], stderr=diagnostic)
        self.assert_failure("Check QA SSH gate - SSH connection timed out")
        self.assertEqual(self.ssh.call_count, 3)
        self.assertEqual(self.sleep.call_args_list, [call(2), call(5)])
        self.assertNotIn("192.0.2.11", self.output.getvalue())

    def test_status_retries_do_not_repeat_deploy(self):
        reset = subprocess.CalledProcessError(255, [SECRET], stderr=b"Connection reset by peer")
        self.ssh.side_effect = [reset, EMPTY, None, None, subprocess.TimeoutExpired([SECRET], 30), ACTIVE]
        deploy.main()
        self.assertEqual([entry.args[0][-1].split()[0] for entry in self.ssh.call_args_list],
                         ["qa-status", "qa-status", "qa-upload", "qa-deploy", "qa-status", "qa-status"])
        self.assertIn("QA deployment verified", self.output.getvalue())
        self.assertNotIn(SECRET, self.output.getvalue())

    def test_upload_retry_reopens_same_archive_from_byte_zero(self):
        uploads = []

        def transfer(command, **kwargs):
            if command[-1].startswith("qa-upload "):
                uploads.append((command[-1], kwargs["stdin"].read()))
                if len(uploads) == 1:
                    raise subprocess.CalledProcessError(255, [SECRET], stderr=b"Broken pipe")
            return ACTIVE

        self.ssh.side_effect = transfer
        deploy.main()
        self.assertEqual(len(uploads), 2)
        self.assertEqual(uploads[0][1], b"fixture")
        self.assertEqual(uploads[0], uploads[1])
        self.sleep.assert_called_once_with(2)

    def test_host_key_error_overrides_connection_close(self):
        diagnostic = b"Host key verification failed.\nConnection closed by remote host."
        self.ssh.side_effect = subprocess.CalledProcessError(255, [SECRET], stderr=diagnostic)
        self.assert_failure("Check QA SSH gate - SSH host key verification failed")
        self.ssh.assert_called_once()
        self.sleep.assert_not_called()

    def test_upload_refusal_is_final(self):
        refusal = subprocess.CalledProcessError(1, [SECRET], stderr=b"QA command refused.")
        self.ssh.side_effect = [ACTIVE, refusal]
        self.assert_failure("Upload QA archive - The QA server refused the command")
        self.assertEqual(self.ssh.call_count, 2)
        self.sleep.assert_not_called()

    def test_disconnected_deploy_is_never_replayed_or_inferred_from_the_current_link(self):
        failure = subprocess.CalledProcessError(255, [SECRET], stderr=b"Connection reset by peer")
        self.ssh.side_effect = [ACTIVE, None, failure, ACTIVE]
        self.assert_failure("Deploy QA release - SSH connection reset")
        self.assertEqual(self.ssh.call_count, 3)
        self.sleep.assert_not_called()

    def test_active_cache_failure_is_reported_without_private_details(self):
        diagnostic = f"QA deployment failed during refresh_active_cache: {SECRET}\nQA command refused.".encode()
        self.ssh.side_effect = [ACTIVE, None, subprocess.CalledProcessError(1, [SECRET], stderr=diagnostic)]
        self.assert_failure("Deploy QA release - Server failed during refresh_active_cache. "
                            "Check the private QA deployment record")
        self.sleep.assert_not_called()

    def test_remote_stage_takes_priority_over_generic_refusal(self):
        diagnostic = f"QA deployment failed during review_migrations: {SECRET}\nQA command refused.".encode()
        self.ssh.side_effect = [ACTIVE, None, subprocess.CalledProcessError(1, [SECRET], stderr=diagnostic)]
        self.assert_failure("Deploy QA release - Server failed during review_migrations. "
                            "Check the private QA deployment record")

    def test_unrecognized_message_and_stage_stay_private(self):
        diagnostic = f"QA deployment failed during {SECRET}: {SECRET}".encode() + b"\\xff"
        self.ssh.side_effect = [ACTIVE, None, subprocess.CalledProcessError(1, [SECRET], stderr=diagnostic)]
        self.assert_failure("Deploy QA release - Remote command exited with code 1")

    def test_status_timeout_hides_ssh_arguments(self):
        self.ssh.side_effect = [ACTIVE, None, None] + [subprocess.TimeoutExpired([SECRET], 30)] * 3
        self.assert_failure("Confirm active QA release - Operation timed out")
        self.assertEqual(self.ssh.call_count, 6)

    def test_wrong_active_release_is_still_a_failure(self):
        self.ssh.side_effect = [ACTIVE, None, None, EMPTY]
        self.assert_failure("Confirm active QA release - Active release or commit mismatch")

    def test_missing_gate_command_never_sends_archive(self):
        diagnostic = f"bash: line 1: qa-status: command not found\n::error::{SECRET}".encode()
        self.ssh.side_effect = subprocess.CalledProcessError(127, [SECRET], stderr=diagnostic)
        self.assert_failure("Check QA SSH gate - qa-status not found. Check the dedicated key "
                            "and its forced command in authorized_keys")
        self.ssh.assert_called_once()
        self.assertEqual(self.ssh.call_args.args[0][-1], "qa-status")
        self.assertEqual(self.ssh.call_args.kwargs["stdin"], subprocess.DEVNULL)

    def test_missing_interpreter_does_not_disclose_path(self):
        diagnostic = f"/home/{SECRET}/python3: No such file or directory".encode()
        self.ssh.side_effect = subprocess.CalledProcessError(127, [SECRET], stderr=diagnostic)
        self.assert_failure("Check QA SSH gate - Server could not start the QA gate interpreter. "
                            "Check the Python path")
        self.ssh.assert_called_once()

    def test_unexpected_success_response_stops_before_upload(self):
        self.ssh.return_value = subprocess.CompletedProcess([], 0, b'{"status":"ok"}')
        self.assert_failure("Check QA SSH gate - Unexpected qa-status response. "
                            "Check the dedicated key's forced command")
        self.ssh.assert_called_once()

    def test_mismatched_release_identity_stops_before_upload(self):
        response = json.dumps({"status": "ok", "release": "qa-bbbbbbbbbbbb-123-1", "commit": COMMIT})
        self.ssh.return_value = subprocess.CompletedProcess([], 0, response.encode())
        self.assert_failure("Check QA SSH gate - Unexpected qa-status response. "
                            "Check the dedicated key's forced command")
        self.ssh.assert_called_once()

    def test_success_still_checks_status_and_captures_all_ssh_output(self):
        self.ssh.side_effect = [EMPTY, None, None, ACTIVE]
        deploy.main()
        self.assertIn("QA deployment verified", self.output.getvalue())
        self.assertNotIn("::error", self.output.getvalue())
        self.assertEqual([call.args[0][-1].split()[0] for call in self.ssh.call_args_list],
                         ["qa-status", "qa-upload", "qa-deploy", "qa-status"])
        for call in self.ssh.call_args_list:
            self.assertTrue(call.kwargs["capture_output"])
            self.assertTrue(call.kwargs["check"])
            self.assertNotIn(SECRET, call.kwargs["env"].values())
