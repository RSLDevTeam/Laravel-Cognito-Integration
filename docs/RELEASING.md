# Composer versioning and GitHub releases

Composer discovers this private VCS package through stable Git tags such as `v0.1.0` and `v0.1.1`. The normalized Composer versions are `0.1.0` and `0.1.1`; a GitHub release provides release notes around the tag. No Packagist registration or separate Composer registry is required. Do not add a `version` field to the package's `composer.json`.

## Recommended release workflow

1. Merge the intended package changes into `main` and update `CHANGELOG.md` for the release. The workflow does not infer version bumps from commit messages or rewrite the changelog.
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

Failed validation or tests in a manual release create no tag. Fix the cause on `main` and start the workflow again.

If the publish job creates a tag but then fails before creating the GitHub release, use **Re-run failed jobs** on that run. The publish step accepts the already-created tag only when it still points to that run's validated commit; it does not move it. Starting an entirely new manual run for the same version is rejected as a duplicate. Existing GitHub releases are never edited or overwritten automatically. Resolve an indeterminate publish result by inspecting the existing tag/release before retrying.

GitHub releases retain the repository's visibility. This automation does not deploy a Laravel application, change Cognito resources or publish a public package.

## Local workflow checks

```sh
python3 -m unittest discover -s .github/scripts/tests -v
python3 .github/scripts/prepare_release.py --version=0.1.0 --event=workflow_dispatch --ref=refs/heads/main
```

The second command validates the local checkout and prints the candidate tag and commit without creating anything. Use an unused version newer than local stable tags. CI runs the helper tests alongside the package checks.

References: [Composer tags and versions](https://getcomposer.org/doc/articles/versions.md), [Composer lockfile installs](https://getcomposer.org/doc/01-basic-usage.md#installing-dependencies), and [GitHub workflow triggering rules](https://docs.github.com/en/actions/how-tos/write-workflows/choose-when-workflows-run/trigger-a-workflow).
