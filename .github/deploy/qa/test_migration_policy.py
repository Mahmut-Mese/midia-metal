"""Catch unreviewed migration additions before a release reaches the QA host."""

import hashlib
import json
from pathlib import Path
import unittest


class RepositoryMigrationPolicyTests(unittest.TestCase):
    def test_every_migration_matches_a_reviewed_declaration(self):
        root = Path(__file__).resolve().parents[3]
        policy = json.loads(Path(__file__).with_name("migration-policy.json").read_text())
        reviewed = dict(policy["initial_bootstrap"]["migrations"])
        for name, declaration in policy["backwards_compatible"].items():
            self.assertTrue(declaration["rationale"].strip(), name)
            reviewed[name] = declaration["sha256"]

        backend = root / "backend"
        actual = {
            path.relative_to(backend).as_posix(): hashlib.sha256(path.read_bytes()).hexdigest()
            for path in (backend / "database/migrations").glob("*.php")
        }
        self.assertEqual(actual, reviewed,
                         "Review new or changed migrations in the QA migration policy before deployment")


if __name__ == "__main__":
    unittest.main()
