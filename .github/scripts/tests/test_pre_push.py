"""Exercise the pre-push hook through Git, without network access."""
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest


class PrePushTest(unittest.TestCase):
    def setUp(self):
        self.directory = tempfile.TemporaryDirectory(prefix="cognito-hook-")
        self.addCleanup(self.directory.cleanup)
        self.root = Path(self.directory.name)
        self.repository = self.root / "work"
        self.remote = self.root / "remote.git"
        self.git("init", "--bare", str(self.remote), cwd=self.root)
        self.git("init", "-b", "main", str(self.repository), cwd=self.root)
        self.git("config", "user.name", "Hook test")
        self.git("config", "user.email", "hook-test@example.invalid")
        self.git("commit", "--allow-empty", "-m", "Initial")
        self.git("remote", "add", "origin", str(self.remote))
        self.git("push", "origin", "main")
        hook_directory = self.repository / ".githooks"
        hook_directory.mkdir()
        source = Path(__file__).resolve().parents[3] / ".githooks" / "pre-push"
        shutil.copyfile(source, hook_directory / "pre-push")
        (hook_directory / "pre-push").chmod(0o755)
        self.git("config", "core.hooksPath", ".githooks")
        self.git("commit", "--allow-empty", "-m", "Change")

    def git(self, *args, cwd=None, check=True):
        return subprocess.run(["git", *args], cwd=cwd or self.repository,
                              capture_output=True, text=True, check=check)

    def assert_blocked(self, *args):
        before = self.git("show-ref", cwd=self.remote).stdout
        result = self.git("push", *args, check=False)
        self.assertNotEqual(0, result.returncode)
        self.assertIn("Push blocked", result.stderr)
        self.assertEqual(before, self.git("show-ref", cwd=self.remote).stdout)

    def test_normal_push_to_main_is_blocked(self):
        self.assert_blocked("origin", "main")

    def test_feature_branch_to_main_is_blocked(self):
        self.git("switch", "-c", "feature")
        self.assert_blocked("origin", "feature:main")

    def test_force_push_and_head_refspec_are_blocked(self):
        self.assert_blocked("--force", "origin", "HEAD:main")

    def test_deleting_main_is_blocked(self):
        self.assert_blocked("origin", "--delete", "main")

    def test_every_remote_is_protected(self):
        self.git("remote", "add", "other", str(self.remote))
        self.assert_blocked("other", "HEAD:main")

    def test_mixed_push_is_rejected_without_partial_updates(self):
        self.assert_blocked("origin", "HEAD:refs/heads/feature", "HEAD:main")

    def test_feature_branches_and_main_named_tags_are_allowed(self):
        self.git("tag", "main")
        self.git("push", "origin", "HEAD:refs/heads/feature", "refs/tags/main")
        self.git("push", "origin", "--delete", "feature")

    def test_creating_main_is_blocked(self):
        empty_remote = self.root / "empty.git"
        self.git("init", "--bare", str(empty_remote))
        result = self.git("push", str(empty_remote), "HEAD:main", check=False)
        self.assertNotEqual(0, result.returncode)
        self.assertIn("Push blocked", result.stderr)
        self.assertEqual(1, self.git("show-ref", cwd=empty_remote, check=False).returncode)


if __name__ == "__main__":
    unittest.main()
