"""GitHub runner client: the dedicated key can upload/deploy only QA releases."""

from contextlib import contextmanager
import importlib.util
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile
import time

from target import validate_run, validate_target


# The remote controller prints a stage before the SSH gate's generic refusal.
# Only constants from this file may be included in an Actions annotation.
REMOTE_STAGES = (
    "verify_archive", "stage_release", "install_runtime", "verify_backend",
    "discover_backend_packages", "review_migrations", "validate_bootstrap_credentials",
    "backup_database", "migrate_database", "bootstrap_database", "cache_backend",
    "activate_release", "refresh_active_cache", "restart_runtime", "verify_http", "complete",
)
PERMANENT_SSH_ERRORS = (
    ("remote host identification has changed", "SSH host key changed"),
    ("host key verification failed", "SSH host key verification failed"),
    ("error in libcrypto", "SSH could not load the private key"),
    ("invalid format", "SSH key or host entry has an invalid format"),
    ("permission denied", "SSH authentication was denied"),
    ("authentication failed", "SSH authentication was denied"),
    ("too many authentication failures", "SSH authentication was denied"),
    ("disk quota exceeded", "Storage quota exceeded"),
    ("no space left on device", "Storage is full"),
    ("qa deployment preflight failed", "Server preflight failed"),
    ("qa command refused.", "The QA server refused the command"),
)
TRANSIENT_SSH_ERRORS = (
    ("connection timed out", "SSH connection timed out"),
    ("operation timed out", "SSH connection timed out"),
    ("connection refused", "SSH connection refused"),
    ("connection reset", "SSH connection reset"),
    ("connection closed", "SSH connection closed"),
    ("broken pipe", "SSH connection interrupted"),
    ("network is unreachable", "SSH network unreachable"),
    ("no route to host", "No route to the SSH host"),
)


class InvalidGateStatus(ValueError):
    """The response did not match the restricted QA gate protocol."""


class ReleaseMismatch(ValueError):
    """The server did not confirm this exact release and commit."""


def failure_reason(error):
    if isinstance(error, InvalidGateStatus):
        return "Unexpected qa-status response. Check the dedicated key's forced command"
    if isinstance(error, ReleaseMismatch):
        return "Active release or commit mismatch"
    if isinstance(error, subprocess.TimeoutExpired):
        return "Operation timed out"
    if isinstance(error, subprocess.CalledProcessError):
        # Never interpolate command arguments, stderr or exception text.
        diagnostic = (error.stderr or b"").decode("utf-8", errors="replace").lower()
        if error.returncode == 127:
            for command in ("qa-status", "qa-upload", "qa-deploy"):
                if re.search(rf"\b{command}: (command )?not found|command not found: {command}\b", diagnostic):
                    return f"{command} not found. Check the dedicated key and its forced command in authorized_keys"
            if "python" in diagnostic:
                return "Server could not start the QA gate interpreter. Check the Python path"
            return "Remote command unavailable (exit 127). Check the forced command and interpreter"
        if "ssh-gate.py" in diagnostic and "no such file or directory" in diagnostic:
            return "QA gate script missing. Check the forced command path"
        for stage in REMOTE_STAGES:
            if f"qa deployment failed during {stage}:" in diagnostic:
                return f"Server failed during {stage}. Check the private QA deployment record"
        for pattern, reason in PERMANENT_SSH_ERRORS + TRANSIENT_SSH_ERRORS:
            if pattern in diagnostic:
                return reason
        if "kex_exchange_identification" in diagnostic:
            return "SSH key exchange failed"
        if error.returncode == 255:
            return "SSH failed before it could confirm completion (exit 255)"
        return f"Remote command exited with code {error.returncode}"
    if isinstance(error, OSError):
        return "Runner file or process operation failed"
    if isinstance(error, json.JSONDecodeError):
        return "Invalid JSON"
    return "Check the inputs for this step"


@contextmanager
def deployment_step(label):
    try:
        yield
    except Exception as error:
        print(f"::error title=QA deployment failed::{label} - {failure_reason(error)}", flush=True)
        raise SystemExit(1) from None


def require(name):
    value = os.environ.get(name, "")
    if not value:
        raise ValueError(f"Required QA deployment configuration is missing: {name}")
    return value


def write_private(path, value):
    with path.open("x", encoding="utf-8") as destination:
        os.chmod(path, 0o600)
        destination.write(value.rstrip() + "\n")


def verify_release(archive, commit):
    spec = importlib.util.spec_from_file_location("qa_verify_package", Path(__file__).with_name("verify-package.py"))
    verifier = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(verifier)
    verifier.verify_archive(archive, commit, checksum_path=Path(str(archive) + ".sha256"))
    return verifier.sha256_file(archive)


def transient_transport_error(error):
    diagnostic = (error.stderr or b"").decode("utf-8", errors="replace").lower()
    if ("qa deployment failed" in diagnostic or "ssh-gate.py" in diagnostic or
            any(pattern in diagnostic for pattern, _ in PERMANENT_SSH_ERRORS)):
        return False
    return isinstance(error, subprocess.TimeoutExpired) or (
        error.returncode == 255 and any(pattern in diagnostic for pattern, _ in TRANSIENT_SSH_ERRORS)
    )


def retry_transport(operation):
    """Retry status queries and uploads that the gate can safely verify again."""
    for delay in (2, 5):
        try:
            return operation()
        except (subprocess.CalledProcessError, subprocess.TimeoutExpired) as error:
            if not transient_transport_error(error):
                raise
            print(f"::notice::QA SSH connection interrupted. Retrying in {delay} seconds.", flush=True)
            time.sleep(delay)
    return operation()


def gate_status(ssh, env):
    result = retry_transport(lambda: subprocess.run(
        ssh + ["qa-status"], stdin=subprocess.DEVNULL, env=env, check=True, capture_output=True, timeout=30,
    ))
    try:
        status = json.loads(result.stdout)
    except (ValueError, TypeError):
        raise InvalidGateStatus() from None
    if status == {"status": "uninitialized", "release": None, "commit": None}:
        return status
    if not isinstance(status, dict) or status.get("status") != "ok":
        raise InvalidGateStatus()
    commit, release = status.get("commit"), status.get("release")
    if (not isinstance(commit, str) or not re.fullmatch(r"[0-9a-f]{40}", commit)
            or not isinstance(release, str) or not re.fullmatch(rf"qa-{commit[:12]}-[0-9]+-[0-9]+", release)):
        raise InvalidGateStatus()
    return status


def main():
    with deployment_step("Validate QA run and target"):
        if len(sys.argv) != 2:
            raise ValueError("Expected one QA release archive")
        release = validate_run(require("GITHUB_REPOSITORY"), require("GITHUB_REF"),
                               require("GITHUB_EVENT_NAME"), require("GITHUB_SHA"),
                               require("GITHUB_RUN_ID"), require("GITHUB_RUN_ATTEMPT"))
        target = validate_target(json.loads(require("QA_DEPLOY_TARGET")))
        commit = require("GITHUB_SHA")
    with deployment_step("Verify downloaded QA archive"):
        archive = Path(sys.argv[1]).resolve(strict=True)
        digest = verify_release(archive, commit)
    # Keep account metadata out of Actions logs, as well as credential values.
    for value in (target["ssh"]["host"], target["ssh"]["user"], target["root"],
                  target["database"]["name"], target["database"]["user"]):
        print("::add-mask::" + value, flush=True)
    with tempfile.TemporaryDirectory(prefix="midia-qa-ssh-") as temporary:
        key = Path(temporary) / "deploy-key"
        known = Path(temporary) / "known_hosts"
        with deployment_step("Prepare QA SSH credentials"):
            write_private(key, require("QA_SSH_PRIVATE_KEY"))
            write_private(known, require("QA_SSH_KNOWN_HOSTS"))
        ssh = ["ssh", "-i", str(key), "-p", str(target["ssh"]["port"]),
               "-o", "BatchMode=yes", "-o", "IdentitiesOnly=yes", "-o", "StrictHostKeyChecking=yes",
               "-o", "UserKnownHostsFile=" + str(known), "-o", "GlobalKnownHostsFile=/dev/null",
               "-o", "ConnectTimeout=15", "-o", "ServerAliveInterval=15", "-o", "ServerAliveCountMax=3",
               target["ssh"]["user"] + "@" + target["ssh"]["host"]]
        child_env = {key: value for key, value in os.environ.items()
                     if key not in {"SSH_AUTH_SOCK", "QA_SSH_PRIVATE_KEY", "QA_SSH_KNOWN_HOSTS", "QA_DEPLOY_TARGET"}}
        # Do not stream the release to a key that cannot reach the QA gate.
        with deployment_step("Check QA SSH gate"):
            gate_status(ssh, child_env)

        def upload():
            with archive.open("rb") as source:
                subprocess.run(ssh + [f"qa-upload {release} {commit} {digest}"],
                               stdin=source, env=child_env, check=True, capture_output=True, timeout=300)

        with deployment_step("Upload QA archive"):
            retry_transport(upload)
        # A disconnected deployment may already have run migrations or switched releases.
        with deployment_step("Deploy QA release"):
            subprocess.run(ssh + [f"qa-deploy {release} {commit} {digest}"],
                           env=child_env, check=True, capture_output=True, timeout=900)
        with deployment_step("Confirm active QA release"):
            status = gate_status(ssh, child_env)
            if status["release"] != release or status["commit"] != commit:
                raise ReleaseMismatch()
    summary = os.environ.get("GITHUB_STEP_SUMMARY")
    if summary:
        with open(summary, "a", encoding="utf-8") as destination:
            destination.write(f"Deployed QA commit `{commit}` as `{release}`.\n\n"
                              "Verified website: https://test.midiametal.com/\n")
    print(f"QA deployment verified: {release} ({commit})")


if __name__ == "__main__":
    with deployment_step("QA runner setup or reporting"):
        main()
