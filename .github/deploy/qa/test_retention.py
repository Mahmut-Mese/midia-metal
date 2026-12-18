"""Exercise QA retention against disposable release trees only."""

from datetime import datetime, timedelta, timezone
import hashlib
import json
from pathlib import Path
import tarfile
import tempfile
import unittest
from unittest.mock import patch

import retention
from target import BRANCH, REPOSITORY, URL


class RetentionTests(unittest.TestCase):
    def setUp(self):
        fixture = tempfile.TemporaryDirectory()
        self.addCleanup(fixture.cleanup)
        self.root = Path(fixture.name).resolve() / ".midia-qa"
        # Exercise worker detection against our own processes, independent of the
        # runner's permissions on unrelated Linux /proc entries.
        self.proc = self.root.parent / "proc"
        self.proc.mkdir()
        paths = patch.object(retention, "Path", lambda path: self.proc if path == "/proc" else Path(path))
        paths.start()
        self.addCleanup(paths.stop)
        self.releases = self.root / "releases"
        self.archives = self.root / "release-archives"
        self.shared = self.root / "shared"
        self.events = self.shared / "deployments"
        self.public = self.shared / "storage/app/public"
        for directory in (self.releases, self.archives, self.events, self.public, self.root.parent / "public_html"):
            directory.mkdir(mode=0o700, parents=True)
        (self.shared / "backend.env").write_text("private test config")
        (self.shared / "backend.env").chmod(0o600)
        (self.public / "order.txt").write_text("shared file")
        self.ready = []

    def release(self, number, status="success"):
        # Release names deliberately sort differently from deployment dates.
        commit = hashlib.sha256(str(number).encode()).hexdigest()[:40]
        name = f"qa-{commit[:12]}-{number}-1"
        directory = self.releases / name
        identity = {"repository": REPOSITORY, "branch": BRANCH, "commit": commit}
        files = ["frontend/server.mjs", "frontend/dist/server/entry.mjs", "backend/public/index.php",
                 "backend/vendor/autoload.php", "backend/artisan", "frontend/.env"]
        if status == "success":
            files += ["backend/bootstrap/cache/config.php", "frontend/node_modules/astro/package.json"]
        for relative in files:
            path = directory / relative
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_text(name)
        (directory / "backend/.env").symlink_to(self.shared / "backend.env")
        (directory / "backend/storage").symlink_to(self.shared / "storage", target_is_directory=True)
        (directory / "backend/public/storage").symlink_to(self.public, target_is_directory=True)
        (directory / "release.json").write_text(json.dumps(identity))
        started = datetime(2026, 1, number, tzinfo=timezone.utc)
        event = dict(identity, release=name, url=URL, status=status,
                     stage="complete" if status == "success" else "install_runtime",
                     started_at=started.isoformat(), completed_at=(started + timedelta(minutes=1)).isoformat(),
                     previous_release=f"releases/{self.ready[-1]}" if self.ready else None)
        (self.events / f"{name}.json").write_text(json.dumps(event))
        if status == "success":
            self.ready.append(name)
            current = self.root / "current"
            current.unlink(missing_ok=True)
            current.symlink_to(f"releases/{name}", target_is_directory=True)
        return name

    def test_keeps_three_ready_releases_and_archives_older_and_failed_attempts_once(self):
        old = self.release(1)
        self.release(2)
        self.release(3)
        failed = self.release(4, "failed")
        active = self.release(5)
        result = retention.archive_old_releases(self.root, active)
        self.assertCountEqual(result["kept"], self.ready[-3:])
        self.assertCountEqual(result["archived"], [old, failed])
        self.assertCountEqual([p.name for p in self.releases.iterdir()], self.ready[-3:])
        self.assertEqual((self.root / "current").resolve(), self.releases / active)
        for name in (old, failed):
            path = self.archives / f"{name}.tar.gz"
            self.assertEqual(path.stat().st_mode & 0o077, 0)
            checksum = hashlib.sha256(path.read_bytes()).hexdigest()
            self.assertEqual((self.archives / f"{path.name}.sha256").read_text().split()[0], checksum)
            self.assertEqual(json.loads((self.archives / f"{name}.verified.json").read_text())["sha256"], checksum)
            with tarfile.open(path, "r:gz") as archive:
                self.assertEqual(archive.extractfile(f"{name}/frontend/server.mjs").read(), name.encode())
                for link in ("backend/.env", "backend/storage", "backend/public/storage"):
                    self.assertTrue(archive.getmember(f"{name}/{link}").issym())
                self.assertFalse(any(p.endswith("order.txt") for p in archive.getnames()))
        self.assertEqual((self.shared / "backend.env").read_text(), "private test config")
        self.assertEqual((self.public / "order.txt").read_text(), "shared file")
        self.assertEqual(retention.archive_old_releases(self.root, active)["archived"], [])

    def assert_preserved(self, active, candidate):
        try:
            result = retention.archive_old_releases(self.root, active)
        except (ValueError, OSError, RuntimeError):
            pass  # A safety check may reject the whole run or skip this release.
        else:
            self.assertNotIn(candidate, result["archived"])
        self.assertEqual((self.releases / candidate / "frontend/server.mjs").read_text(), candidate)

    def test_does_not_prune_before_three_successes(self):
        self.release(1)
        failed = self.release(2, "failed")
        self.assert_preserved(self.release(3), failed)

    def test_does_not_overwrite_existing_archive_or_remove_its_source(self):
        old, _, _, active = [self.release(i) for i in range(1, 5)]
        path = self.archives / f"{old}.tar.gz"
        path.write_bytes(b"existing archive")
        self.assert_preserved(active, old)
        self.assertEqual(path.read_bytes(), b"existing archive")

    def test_failed_archive_verification_preserves_original_files(self):
        old, _, _, active = [self.release(i) for i in range(1, 5)]
        with patch.object(retention, "_verify", side_effect=ValueError("bad archive")) as verify:
            self.assert_preserved(active, old)
            verify.assert_called()
        self.assertFalse((self.archives / f"{old}.verified.json").exists())

    def test_preserves_an_old_release_with_a_running_worker(self):
        old, _, _, active = [self.release(i) for i in range(1, 5)]
        worker = self.proc / "123"
        worker.mkdir()
        (worker / "cwd").symlink_to(self.releases / old / "frontend", target_is_directory=True)
        (worker / "cmdline").write_bytes(b"node\x00server.mjs")
        self.assertTrue(retention._busy(self.releases / old))
        self.assert_preserved(active, old)

    def test_preserves_a_still_running_attempt(self):
        pending = self.release(1, "running")
        record = self.events / f"{pending}.json"
        data = json.loads(record.read_text())
        data.pop("completed_at")
        record.write_text(json.dumps(data))
        self.release(2)
        self.release(3)
        self.assert_preserved(self.release(4), pending)

    def test_refuses_changed_current_link(self):
        old, _, previous, active = [self.release(i) for i in range(1, 5)]
        current = self.root / "current"
        current.unlink()
        current.symlink_to(f"releases/{previous}", target_is_directory=True)
        self.assert_preserved(active, old)
        self.assertEqual(current.resolve(), self.releases / previous)

    def test_preserves_a_release_with_mismatched_manifest(self):
        old, _, _, active = [self.release(i) for i in range(1, 5)]
        path = self.releases / old / "release.json"
        path.write_text(json.dumps({**json.loads(path.read_text()), "branch": "other"}))
        self.assert_preserved(active, old)

    def test_does_not_follow_a_symlinked_release_directory(self):
        old, _, _, active = [self.release(i) for i in range(1, 5)]
        source = self.releases / old
        target = self.root.parent / "unmanaged"
        source.rename(target)
        source.symlink_to(target, target_is_directory=True)
        self.assert_preserved(active, old)
        self.assertTrue(source.is_symlink())


if __name__ == "__main__":
    unittest.main()
