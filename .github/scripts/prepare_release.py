#!/usr/bin/env python3
"""Validate a stable Composer release against the checked-out Git history."""
import argparse
import json
import os
from pathlib import Path
import re
import subprocess
import sys

VERSION = re.compile(r"v?(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\Z")


class ReleaseError(ValueError):
    pass


def parse_version(value):
    match = VERSION.fullmatch(value)
    if match is None:
        raise ReleaseError("Use a stable version such as 0.1.0 or v0.1.0, without leading zeroes or a prerelease suffix.")
    return tuple(int(part) for part in match.groups())


def git(repository, *arguments):
    return subprocess.run(
        ["git", "-C", str(repository), *arguments],
        check=True, capture_output=True, text=True,
    ).stdout.strip()


def prepare(repository, value, event, ref):
    repository = Path(repository)
    automatic = event == "push" and ref == "refs/heads/main" and value == "auto"
    sha = git(repository, "rev-parse", "HEAD")
    tags = git(repository, "tag", "--list").splitlines()
    if automatic:
        stable = [existing for existing in tags if VERSION.fullmatch(existing)]
        # Re-running a successful run must reuse its version, even if newer
        # releases have since been published. Never tag the same commit twice.
        matching = [existing for existing in stable if git(repository, "rev-parse", "refs/tags/" + existing + "^{commit}") == sha]
        if matching:
            value = max(matching, key=parse_version)
            if not value.startswith("v"):
                raise ReleaseError("The release commit already has a noncanonical stable tag; inspect it before publishing.")
        elif stable:
            major, minor, patch = max(parse_version(existing) for existing in stable)
            value = f"{major}.{minor}.{patch + 1}"
        else:
            value = "0.1.0"
    version = parse_version(value)
    normalized = ".".join(str(part) for part in version)
    tag = "v" + normalized
    if event == "workflow_dispatch":
        if ref != "refs/heads/main":
            raise ReleaseError("Start manual releases from the main branch.")
    elif event == "push":
        if not automatic and ref != "refs/tags/" + tag:
            raise ReleaseError("Pushed release tags must use the canonical vMAJOR.MINOR.PATCH format.")
    else:
        raise ReleaseError("Releases require workflow_dispatch or a version-tag push.")

    metadata = json.loads((repository / "composer.json").read_text())
    if metadata.get("name") != "rsl/laravel-cognito":
        raise ReleaseError("The release must contain the rsl/laravel-cognito Composer package.")
    if "version" in metadata:
        raise ReleaseError("Remove composer.json's version field: Composer must derive the version from the Git tag.")

    try:
        git(repository, "merge-base", "--is-ancestor", sha, "refs/remotes/origin/main")
    except subprocess.CalledProcessError:
        raise ReleaseError("Release commits must belong to origin/main's history.") from None

    if event == "workflow_dispatch" and tag in tags:
        raise ReleaseError("That tag already exists. Release a new version instead of moving an existing tag.")
    if event == "push" and not automatic:
        try:
            tagged_sha = git(repository, "rev-parse", "refs/tags/" + tag + "^{commit}")
        except subprocess.CalledProcessError:
            raise ReleaseError("The pushed version tag is missing from the checkout.") from None
        if tagged_sha != sha:
            raise ReleaseError("The version tag does not point to the checked-out release commit.")

    for existing in tags:
        if event == "push" and existing == tag:
            continue
        if automatic and matching:
            continue
        if VERSION.fullmatch(existing) and parse_version(existing) >= version:
            raise ReleaseError("Release versions must be newer than every existing stable version tag.")

    return {"version": normalized, "tag": tag, "sha": sha}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--version", required=True)
    parser.add_argument("--event", required=True)
    parser.add_argument("--ref", required=True)
    parser.add_argument("--repository", default=".")
    arguments = parser.parse_args()
    try:
        result = prepare(arguments.repository, arguments.version, arguments.event, arguments.ref)
    except (ReleaseError, subprocess.CalledProcessError, OSError, json.JSONDecodeError) as error:
        print("Release validation failed: " + str(error), file=sys.stderr)
        return 1
    if os.environ.get("GITHUB_OUTPUT"):
        with open(os.environ["GITHUB_OUTPUT"], "a") as output:
            for key, value in result.items():
                output.write(key + "=" + value + "\n")
    print("Validated " + result["tag"] + " at " + result["sha"])
    return 0


if __name__ == "__main__":
    sys.exit(main())
