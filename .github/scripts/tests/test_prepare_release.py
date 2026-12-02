import importlib.util
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest

spec = importlib.util.spec_from_file_location("prepare_release", Path(__file__).parents[1] / "prepare_release.py")
release = importlib.util.module_from_spec(spec)
spec.loader.exec_module(release)


class ReleaseValidationTest(unittest.TestCase):
    def setUp(self):
        self.directory = tempfile.TemporaryDirectory(prefix="cognito-release-")
        self.addCleanup(self.directory.cleanup)
        self.repository = Path(self.directory.name)
        self.git("init", "-b", "main")
        self.git("config", "user.name", "Release workflow test")
        self.git("config", "user.email", "release-test@example.invalid")
        (self.repository / "composer.json").write_text(json.dumps({"name": "rsl/laravel-cognito"}))
        self.git("add", "composer.json")
        self.git("commit", "-m", "Initial test package")
        self.git("update-ref", "refs/remotes/origin/main", "HEAD")

    def git(self, *arguments):
        return subprocess.run(["git", "-C", str(self.repository), *arguments], check=True, capture_output=True, text=True).stdout.strip()

    def prepare(self, version="0.1.0", event="workflow_dispatch", ref="refs/heads/main"):
        return release.prepare(self.repository, version, event, ref)

    def test_first_manual_release_normalizes_the_tag_and_pins_the_commit(self):
        result = self.prepare()
        self.assertEqual("v0.1.0", result["tag"])
        self.assertEqual("0.1.0", result["version"])
        self.assertEqual(self.git("rev-parse", "HEAD"), result["sha"])
        self.assertEqual(result, self.prepare("v0.1.0"))

    def test_first_automatic_release(self):
        result = self.prepare("auto", "push", "refs/heads/main")
        self.assertEqual("v0.1.0", result["tag"])
        self.assertEqual(self.git("rev-parse", "HEAD"), result["sha"])

    def test_automatic_release_increments_latest_patch_numerically(self):
        self.git("tag", "v0.9.9")
        self.git("tag", "v0.10.9")
        self.git("tag", "v1.0.0-rc.1")
        (self.repository / "change.txt").write_text("Merged change")
        self.git("add", ".")
        self.git("commit", "-m", "Merge change")
        self.git("update-ref", "refs/remotes/origin/main", "HEAD")
        self.assertEqual("v0.10.10", self.prepare("auto", "push", "refs/heads/main")["tag"])

    def test_automatic_retry_reuses_existing_annotated_tag_even_after_new_release(self):
        old_sha = self.git("rev-parse", "HEAD")
        self.git("tag", "-a", "v0.1.0", "-m", "Released")
        (self.repository / "change.txt").write_text("Later merge")
        self.git("add", ".")
        self.git("commit", "-m", "Later merge")
        self.git("update-ref", "refs/remotes/origin/main", "HEAD")
        self.git("tag", "v0.1.1")
        self.git("checkout", "--detach", old_sha)
        self.assertEqual("v0.1.0", self.prepare("auto", "push", "refs/heads/main")["tag"])

    def test_automatic_releases_require_main_history_and_canonical_tags(self):
        self.git("tag", "0.1.0")
        with self.assertRaises(release.ReleaseError):
            self.prepare("auto", "push", "refs/heads/main")
        self.git("tag", "-d", "0.1.0")
        self.git("checkout", "-b", "feature")
        (self.repository / "change.txt").write_text("Not merged")
        self.git("add", ".")
        self.git("commit", "-m", "Feature")
        with self.assertRaises(release.ReleaseError):
            self.prepare("auto", "push", "refs/heads/main")

    def test_auto_version_cannot_be_used_for_other_triggers(self):
        for event, ref in [("workflow_dispatch", "refs/heads/main"), ("push", "refs/heads/feature"), ("push", "refs/tags/auto")]:
            with self.subTest(event=event, ref=ref), self.assertRaises(release.ReleaseError):
                self.prepare("auto", event, ref)

    def test_valid_annotated_tag_push(self):
        self.git("tag", "-a", "v0.1.0", "-m", "First release")
        self.assertEqual("v0.1.0", self.prepare("v0.1.0", "push", "refs/tags/v0.1.0")["tag"])

    def test_invalid_versions_are_rejected(self):
        for version in ["", "1.2", "01.2.3", "1.02.3", "1.2.03", "1.2.3-rc.1", "1.2.3+build", "1.2.3\ninjected=true", "$(echo unsafe)", "../main"]:
            with self.subTest(version=version), self.assertRaises(release.ReleaseError):
                self.prepare(version)

    def test_duplicate_and_older_versions_are_rejected(self):
        self.git("tag", "v0.2.0")
        for version in ["0.1.0", "0.2.0"]:
            with self.subTest(version=version), self.assertRaises(release.ReleaseError):
                self.prepare(version)
        self.assertEqual("v0.2.1", self.prepare("0.2.1")["tag"])

    def test_versions_are_ordered_numerically(self):
        self.git("tag", "v0.9.0")
        self.assertEqual("v0.10.0", self.prepare("0.10.0")["tag"])
        with self.assertRaises(release.ReleaseError):
            self.prepare("0.8.9")

    def test_noncanonical_duplicate_version_is_rejected(self):
        self.git("tag", "0.1.0")
        with self.assertRaises(release.ReleaseError):
            self.prepare()

    def test_manual_release_requires_main(self):
        with self.assertRaises(release.ReleaseError):
            self.prepare(ref="refs/heads/feature")

    def test_commits_outside_main_are_rejected(self):
        self.git("checkout", "-b", "feature")
        (self.repository / "change.txt").write_text("Not on main")
        self.git("add", "change.txt")
        self.git("commit", "-m", "Feature change")
        with self.assertRaises(release.ReleaseError):
            self.prepare()

    def test_pushed_tag_must_match_the_checked_out_commit(self):
        self.git("tag", "v0.1.0")
        (self.repository / "change.txt").write_text("New commit")
        self.git("add", "change.txt")
        self.git("commit", "-m", "New test commit")
        self.git("update-ref", "refs/remotes/origin/main", "HEAD")
        with self.assertRaises(release.ReleaseError):
            self.prepare("v0.1.0", "push", "refs/tags/v0.1.0")

    def test_pushed_tag_must_be_canonical_and_present(self):
        with self.assertRaises(release.ReleaseError):
            self.prepare("0.1.0", "push", "refs/tags/0.1.0")
        with self.assertRaises(release.ReleaseError):
            self.prepare("v0.1.0", "push", "refs/tags/v0.1.0")

    def test_fixed_composer_version_and_wrong_package_are_rejected(self):
        for metadata in [{"name": "rsl/laravel-cognito", "version": "0.1.0"}, {"name": "other/package"}]:
            (self.repository / "composer.json").write_text(json.dumps(metadata))
            with self.subTest(metadata=metadata), self.assertRaises(release.ReleaseError):
                self.prepare()

    def test_cli_writes_safe_github_outputs_and_invalid_input_cannot_append(self):
        output = self.repository / "github-output"
        command = [sys.executable, str(Path(release.__file__).resolve()), "--repository", str(self.repository), "--event=workflow_dispatch", "--ref=refs/heads/main"]
        environment = {**os.environ, "GITHUB_OUTPUT": str(output)}
        success = subprocess.run(command + ["--version=0.1.0"], env=environment, capture_output=True, text=True)
        self.assertEqual(0, success.returncode, success.stderr)
        self.assertEqual(self.prepare(), dict(line.split("=", 1) for line in output.read_text().splitlines()))
        previous = output.read_text()
        failure = subprocess.run(command + ["--version=0.1.0\ninjected=true"], env=environment, capture_output=True, text=True)
        self.assertNotEqual(0, failure.returncode)
        self.assertEqual(previous, output.read_text())

    def test_other_events_are_rejected(self):
        with self.assertRaises(release.ReleaseError):
            self.prepare(event="pull_request")


if __name__ == "__main__":
    unittest.main()
