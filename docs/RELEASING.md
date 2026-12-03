# Composer versioning and GitHub releases

Composer discovers this private VCS package through stable Git tags such as `v0.1.0` and `v0.1.1`. The normalized Composer versions are `0.1.0` and `0.1.1`; a GitHub release provides release notes around the tag. No Packagist registration or separate Composer registry is required. Do not add a `version` field to the package's `composer.json`.

## Local protection for every developer

Install the tracked [pre-push hook](../.githooks/pre-push) once in **each clone**. From the repository root, run these commands (use Git Bash on Windows):

```sh
chmod +x .githooks/pre-push
git config --local core.hooksPath .githooks
git config --local --get core.hooksPath
```

The last command should print `.githooks`. The setting is local and is not installed automatically by cloning or pulling. Git requires the hook to be executable. If you already use a hook manager or another `core.hooksPath`, integrate this pre-push check into your existing setup instead: setting `core.hooksPath` replaces the active hooks directory, including the default `.git/hooks` directory.

The hook checks the **remote destination branch**, regardless of the current local branch or remote name. It rejects updates, force pushes, creation and deletion of `refs/heads/main`, including `git push origin HEAD:main`. If a push includes main and other refs, it rejects the whole push. Feature branches and tags remain pushable, even when your local source branch is named main.

Use a feature branch for changes, then open and merge a pull request on GitHub:

```sh
git switch -c feature/my-change
git push -u origin feature/my-change
```

To verify the hook without contacting a remote or changing any refs:

```sh
printf '%s\n' 'HEAD 0000000000000000000000000000000000000001 refs/heads/main 0000000000000000000000000000000000000000' | .githooks/pre-push origin unused
```

Expect **Push blocked** and exit status `1`. Automated tests also exercise actual Git pushes against temporary local repositories:

```sh
python3 -m unittest discover -s .github/scripts/tests -p 'test_pre_push.py' -v
```

This is an accidental-push safeguard, not enforced access control. Developers can bypass or disable local hooks, and changes made through GitHub's website/API are not checked. Git clients must support Git hooks. For guaranteed PR-only changes, use enforced GitHub branch protection on a supported plan. See [Git's pre-push documentation](https://git-scm.com/docs/githooks#_pre_push).

## Protect main on GitHub (repository administrator setup)

The importable rule is in [main-ruleset.json](../.github/main-ruleset.json). A committed JSON file does **not** activate GitHub protection. After the workflow changes are submitted as a pull request and its **Package checks** job has appeared, a repository administrator must apply this rule in GitHub:

1. Open **Settings → Rules → Rulesets → New ruleset → Import a ruleset** and import `.github/main-ruleset.json`.
2. Confirm enforcement is **Active**, the target is `main`, and the bypass list is empty, including administrators and apps.
3. Confirm **Require a pull request before merging**, **Require status checks to pass** (`Package checks`, GitHub Actions), **Require branches to be up to date**, **Block force pushes**, **Restrict deletions**, and resolved review threads are enabled. Save the rule and verify it on the rulesets page.

The rule requires a pull request and passing tests, with zero mandatory reviewer approvals. It blocks direct pushes for everyone without requiring a second maintainer to approve every change. An administrator can still edit repository rules; restricting rule administration is an organisation permission decision. Existing organisation/repository rules continue to apply. If this named rule already exists, update it rather than importing a duplicate. Private repositories require a GitHub plan that supports rulesets.

Alternatively, from this checkout with an administrator signed into `gh`, create the rule with:

```sh
gh api --method POST repos/RSLDevTeam/Laravel-Cognito-Integration/rulesets --input .github/main-ruleset.json
gh api repos/RSLDevTeam/Laravel-Cognito-Integration/rules/branches/main
```

## Automatic releases after merged pull requests

Merge a pull request into protected `main`. The release workflow handles the resulting push, confirms that the exact pushed commit matches a merged pull request targeting this repository's `main`, and skips ordinary direct pushes. Running after the push also supports merged fork pull requests without giving unmerged pull request code write permissions.

The next version is a patch increment of the highest stable Git tag (for example `v0.1.0` → `v0.1.1`), or `v0.1.0` if there are no stable tags. The workflow checks the exact merged commit with the full compatibility matrix before creating its tag and GitHub release. Failed checks create no tag or release. Update `CHANGELOG.md` in the pull request; generated GitHub release notes are produced automatically. Versions are not inferred from commit messages.

Re-running an automatic release reuses an existing stable tag on the same commit, verifies the remote tag target and leaves an existing GitHub release intact. Shared release concurrency serializes publishers; GitHub can replace an older pending run with a newer pending run during a burst of merges, in which case the newest release includes those changes.

## Manual releases for minor or major versions

Use a manual release when you need an explicit minor or major version. Automatic releases subsequently continue patch increments from the highest stable version. Coordinate manual releases with pending automatic runs to avoid an unintended additional patch release.

1. Merge the intended package changes into `main` and update `CHANGELOG.md` for the release. The workflow does not rewrite the changelog.
2. Open **Actions → Release Composer package → Run workflow** in `RSLDevTeam/Laravel-Cognito-Integration`.
3. Select `main`, enter a stable version (for example `0.1.0` for the first release, then `0.1.1`), and run it. An optional leading `v` is accepted.
4. The workflow validates the package name, absence of a fixed Composer version, main-branch ancestry, and that the requested version is newer than existing stable tags. It then calls the full reusable test workflow, including the PHP 8.2 / Laravel 12 baseline and Laravel 13 checks.
5. Only after every matrix job passes, it creates `vMAJOR.MINOR.PATCH` at the exact validated commit and publishes a GitHub release with generated notes. It never moves or overwrites an existing tag. The release job alone receives `contents: write`; validation and tests have read permission.

Use the standard repository `GITHUB_TOKEN`; no personal access token or new secret is needed. Repository/organisation Actions policy must permit the release job's `contents: write` permission. The workflow directly calls the reusable tests because tag events created with `GITHUB_TOKEN` do not normally start another workflow run. Release runs use a shared concurrency group so two publishers do not run at the same time.

The workflow supports stable three-part versions only: `v0.1.0`, `v0.1.1`, `v0.2.0`, `v1.0.0`. Prerelease/build suffixes, leading zeroes, duplicate versions and older versions are rejected. Before 1.0, increment the minor version for incompatible API changes and the patch version for compatible fixes; after 1.0 use semantic major/minor/patch changes. Never retag a released version to different code.

## Install a version in a consuming application

For applications already using an older release, follow the [step-by-step upgrade guide](UPGRADING.md). It covers exact pins, compatible and breaking upgrades, published configuration/views, testing, deployment and rollback.

The package is hosted directly in GitHub rather than Packagist. Configure the repository in each consuming application before requiring it, using an account or deploy credential that can read it. The [installation guide](INSTALLATION.md) covers repository access, package-not-found errors and matching environment variables.

For the latest compatible stable release:

```sh
composer config repositories.cognito vcs 'git@github.com:RSLDevTeam/Laravel-Cognito-Integration.git'
composer require rsl/laravel-cognito
```

To pin the first release exactly, run `composer require 'rsl/laravel-cognito:0.1.0'` after the repository setup command.

For compatible patch updates within the pre-1.0 minor line:

```sh
composer require 'rsl/laravel-cognito:^0.1'
```

`^0.1` means `>=0.1.0 <0.2.0`; it does not silently opt into `0.2.0`. After updating the required range, Composer writes the selected version and commit into the **consuming app's** lockfile. Commit that lockfile with the application.

Deploy the recorded version:

```sh
composer install --no-dev --prefer-dist --optimize-autoloader
```

Choose a newer version deliberately, verify the application's behavior, and commit the resulting lockfile:

```sh
composer update rsl/laravel-cognito --with-dependencies
```

A fresh `composer require` cannot select a stable version before the first stable tag exists. The local path-repository example's `options.versions` value is only a development override, not a published version and not the source of remote release versions. Both this package and a consuming app keep independent lockfiles.

## Optional direct tag push

A maintainer can also create an annotated tag on a commit already in `main` and push it:

```sh
git checkout main
git pull --ff-only
git tag -a v0.1.1 -m 'Release v0.1.1'
git push origin v0.1.1
```

This triggers the same validation, matrix checks and GitHub release creation. A directly pushed tag is already visible to Composer before checks finish, so use the manual workflow when the tag itself must be gated by passing tests. A failed tag-triggered run does not delete the externally created tag automatically.

## Failure and retry behavior

Failed validation or tests in an automatic or manual release create no tag. Fix the cause through a pull request into `main`, or retry failed jobs for a transient failure.

If the publish job creates a tag but then fails before creating the GitHub release, use **Re-run failed jobs** on that run. The publish step accepts the already-created tag only when it still points to that run's validated commit; it does not move it. Starting an entirely new manual run for the same version is rejected as a duplicate. If a release already exists and its tag still points to the validated commit, publication succeeds without editing it. Existing GitHub releases are never edited or overwritten automatically. Resolve an indeterminate publish result by inspecting the existing tag/release before retrying.

GitHub releases retain the repository's visibility. This automation does not deploy a Laravel application, change Cognito resources or publish a public package.

## Local workflow checks

```sh
python3 -m unittest discover -s .github/scripts/tests -v
python3 .github/scripts/prepare_release.py --version=0.1.0 --event=workflow_dispatch --ref=refs/heads/main
```

The second command validates the local checkout and prints the candidate tag and commit without creating anything. Use an unused version newer than local stable tags. CI runs the helper tests alongside the package checks. To preview automatic version selection without publishing, use `--version=auto --event=push --ref=refs/heads/main`.

References: [GitHub rulesets API](https://docs.github.com/en/rest/repos/rules#create-a-repository-ruleset), [GitHub pull request events](https://docs.github.com/en/actions/reference/workflows-and-actions/events-that-trigger-workflows#pull_request), [Composer tags and versions](https://getcomposer.org/doc/articles/versions.md), [Composer lockfile installs](https://getcomposer.org/doc/01-basic-usage.md#installing-dependencies), and [GitHub workflow triggering rules](https://docs.github.com/en/actions/how-tos/write-workflows/choose-when-workflows-run/trigger-a-workflow).

## Testing a feature branch with a release candidate

Stable releases retain their main-branch checks. To test an unmerged branch, push the branch and a new immutable candidate tag such as `v0.2.0-rc.1` at the exact reviewed commit. The release-candidate workflow validates the tag, runs the complete compatibility workflow, verifies the remote tag still points at that commit and creates a GitHub **prerelease**. It never marks it as the latest stable release. The stable workflow excludes hyphenated prerelease tags.

A consuming application can explicitly select the candidate without lowering global Composer stability:

```sh
composer require 'rsl/laravel-cognito:0.2.0-rc.1' --with-all-dependencies
```

Keep its private VCS repository configuration, review the lockfile, apply the setup in `FEATURES.md` and test in staging. Use a new candidate tag for changes; never move an existing tag. Publishing a candidate does not merge the feature branch or change the stable release.
