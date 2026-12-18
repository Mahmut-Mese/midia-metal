"""Archive inactive QA builds while the trusted controller holds deploy.lock."""

from datetime import datetime, timezone
import gzip
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import stat
import tarfile
import tempfile
import time

from target import BRANCH, REPOSITORY, URL


RELEASE = re.compile(r"qa-([a-f0-9]{12})-[0-9]+-[0-9]+")
READY_FILES = (
    "frontend/server.mjs", "frontend/dist/server/entry.mjs", "frontend/node_modules/astro/package.json",
    "backend/public/index.php", "backend/vendor/autoload.php", "backend/bootstrap/cache/config.php",
)


def _owned(path, directory=False):
    info = path.lstat()
    expected = stat.S_ISDIR if directory else stat.S_ISREG
    if (not expected(info.st_mode) or info.st_uid != os.geteuid() or info.st_mode & 0o022
            or path.resolve(strict=True) != path):
        raise ValueError("Unsafe QA retention path")
    return path


def _record(root, folder):
    _owned(folder, directory=True)
    record = _owned(root / "shared/deployments" / (folder.name + ".json"))
    event = json.loads(record.read_bytes())
    commit = event["commit"]
    if (event["release"] != folder.name or event["branch"] != BRANCH or event["repository"] != REPOSITORY
            or event["url"] != URL or not re.fullmatch("[0-9a-f]{40}", commit)
            or RELEASE.fullmatch(folder.name)[1] != commit[:12]):
        raise ValueError("Unexpected QA release identity")
    return event


def _check_manifest(folder, event):
    manifest = json.loads(_owned(folder / "release.json").read_bytes())
    if any(manifest[key] != event[key] for key in ("branch", "commit", "repository")):
        raise ValueError("Unexpected QA release manifest")


def _ready(root, folder, event):
    if event["status"] != "success" or event["stage"] != "complete":
        return False
    _check_manifest(folder, event)
    for relative in READY_FILES:
        _owned(folder / relative)
    for name, target in ((".env", "backend.env"), ("storage", "storage")):
        link = folder / "backend" / name
        if not link.is_symlink() or link.resolve(strict=True) != root / "shared" / target:
            raise ValueError("QA runtime has unexpected shared links")
    return True


def _busy(folder):
    # A stale Node worker can outlive its restart signal.
    for process in Path("/proc").glob("[0-9]*"):
        try:
            if process.stat().st_uid != os.geteuid():
                continue
            if folder.name in os.readlink(process / "cwd") or folder.name.encode() in (process / "cmdline").read_bytes():
                return True
        except (FileNotFoundError, ProcessLookupError):
            continue
    return False


def _check_time(deadline):
    if time.monotonic() > deadline:
        raise TimeoutError("QA retention budget reached")


def _entries(folder, deadline):
    """Inventory real entries only. Laravel's shared storage links stay links."""
    entries = {}
    device = folder.lstat().st_dev

    def visit(path):
        _check_time(deadline)
        meta = path.lstat()
        if meta.st_uid != os.geteuid() or meta.st_dev != device:
            raise ValueError("Unexpected owner or filesystem")
        entries[path.relative_to(folder.parent).as_posix()] = (
            meta.st_ino, meta.st_mode, meta.st_size, meta.st_mtime_ns, meta.st_ctime_ns,
        )
        if stat.S_ISDIR(meta.st_mode):
            for child in path.iterdir():
                visit(child)
        elif not stat.S_ISLNK(meta.st_mode) and not (stat.S_ISREG(meta.st_mode) and meta.st_nlink == 1):
            raise ValueError("Unsupported QA release entry")

    visit(folder)
    return entries


def _digest(stream):
    digest = hashlib.sha256()
    for block in iter(lambda: stream.read(1024 * 1024), b""):
        digest.update(block)
    return digest.hexdigest()


def _verify(archive, folder, entries, deadline):
    remaining = set(entries)
    with gzip.open(archive, "rb") as data:
        with tarfile.open(fileobj=data, mode="r|") as bundle:
            for member in bundle:
                _check_time(deadline)
                if member.name not in remaining:
                    raise ValueError("Unexpected archive path")
                remaining.remove(member.name)
                source = folder.parent / member.name
                mode = entries[member.name][1]
                if member.mode != stat.S_IMODE(mode):
                    raise ValueError("Archive permissions differ")
                if member.issym() and stat.S_ISLNK(mode) and os.readlink(source) == member.linkname:
                    continue
                if member.isdir() and stat.S_ISDIR(mode):
                    continue
                if member.isfile() and stat.S_ISREG(mode):
                    with source.open("rb") as original, bundle.extractfile(member) as saved:
                        if _digest(original) == _digest(saved):
                            continue
                raise ValueError("Archive content differs")
        # Read to the end so gzip also validates the compressed stream's CRC.
        while data.read(1024 * 1024):
            _check_time(deadline)
    if remaining:
        raise ValueError("Incomplete QA archive")


def _check_active(root, active):
    if not RELEASE.fullmatch(active) or os.readlink(root / "current") != "releases/" + active:
        raise ValueError("QA active release changed")


def _archive(root, active, folder, event, archives, deadline):
    name = folder.name
    destination = archives / (name + ".tar.gz")
    receipt = archives / (name + ".verified.json")
    checksum = archives / (destination.name + ".sha256")
    if any(os.path.lexists(path) for path in (destination, receipt, checksum)):
        raise FileExistsError("Existing QA archive requires review")
    if _busy(folder):
        raise ValueError("QA release still in use")
    _check_manifest(folder, event)
    entries = _entries(folder, deadline)
    with tempfile.TemporaryDirectory(dir=archives) as work:
        temporary = Path(work) / destination.name
        with temporary.open("xb") as stream:
            os.fchmod(stream.fileno(), 0o600)
            with tarfile.open(fileobj=stream, mode="w:gz", compresslevel=3, dereference=False) as bundle:
                for relative in entries:
                    _check_time(deadline)
                    bundle.add(folder.parent / relative, arcname=relative, recursive=False)
            stream.flush()
            os.fsync(stream.fileno())
        _verify(temporary, folder, entries, deadline)
        with temporary.open("rb") as stream:
            digest = _digest(stream)
        metadata = {
            "archive": destination.name, "release": name, "commit": event["commit"], "branch": BRANCH,
            "status": event["status"], "sha256": digest, "entries": len(entries), "bytes": temporary.stat().st_size,
            "restore_in": "releases/", "verified_at": datetime.now(timezone.utc).isoformat(),
        }
        # Publish without replacing any prior archive, even on a retry.
        os.link(temporary, destination)
        for path, text in ((checksum, f"{digest}  {destination.name}\n"), (receipt, json.dumps(metadata) + "\n")):
            with path.open("x", encoding="utf-8") as stream:
                os.fchmod(stream.fileno(), 0o600)
                stream.write(text)
                stream.flush()
                os.fsync(stream.fileno())
        descriptor = os.open(archives, os.O_DIRECTORY | os.O_RDONLY)
        try:
            os.fsync(descriptor)
        finally:
            os.close(descriptor)
    with _owned(destination).open("rb") as stream:
        if _digest(stream) != digest:
            raise ValueError("Published archive checksum mismatch")
    if (_entries(folder, deadline) != entries or _record(root, folder) != event or _busy(folder)):
        raise ValueError("Candidate changed during verification")
    _check_active(root, active)
    shutil.rmtree(folder)  # Never traverse links into shared storage.


def archive_old_releases(root, active):
    """Called only after saving a successful QA deployment under the exclusive lock."""
    _check_active(root, active)
    if not shutil.rmtree.avoids_symlink_attacks:
        raise RuntimeError("Safe removal is unavailable")
    deadline = time.monotonic() + 180
    releases = _owned(root / "releases", directory=True)
    _owned(root / "shared/deployments", directory=True)
    archives = root / "release-archives"
    archives.mkdir(mode=0o700, exist_ok=True)
    if _owned(archives, directory=True).stat().st_mode & 0o077:
        raise ValueError("Archive directory must be private")
    result = {"kept": [], "archived": [], "skipped": []}
    events = {}
    successes = []
    for folder in releases.iterdir():
        if not RELEASE.fullmatch(folder.name):
            continue
        try:
            event = _record(root, folder)
            if _ready(root, folder, event):
                successes.append((datetime.fromisoformat(event["completed_at"]), folder.name))
            elif event["status"] != "failed":
                result["skipped"].append(folder.name)
                continue
            events[folder.name] = event
        except (OSError, ValueError, KeyError, TypeError):
            result["skipped"].append(folder.name)

    kept = [name for _, name in sorted(successes, reverse=True)[:3]]
    result["kept"] = kept
    if not kept or kept[0] != active:
        raise ValueError("Active QA build is not the newest ready release")
    if len(kept) < 3:
        return result
    if events[active]["previous_release"] != "releases/" + kept[1]:
        raise ValueError("Rollback target requires review")
    for name, event in events.items():
        if name in kept:
            continue
        try:
            _check_time(deadline)
            _archive(root, active, releases / name, event, archives, deadline)
            result["archived"].append(name)
        except (OSError, ValueError, KeyError, tarfile.TarError):
            result["skipped"].append(name)
    return result
