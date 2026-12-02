# Changelog

## Unreleased — 2026-12-02

- Added an opt-in local pre-push hook blocking direct updates to remote main branches, with per-clone installation instructions and local Git integration tests.

- Added an importable pull-request-only main ruleset with required compatibility checks, and automatic patch releases after merged pull requests pass the release checks.

- Clarified per-application GitHub repository setup, versioned/unversioned Composer installation, repository-access troubleshooting and matching environment placeholders.

- Added an application upgrade guide covering pinned and compatible updates, breaking versions, configuration/views, deployment, rollback and earlier development installations.

- Added a tested semantic-version release workflow, reusable compatibility CI, main-branch/version guards, and Composer tagged-release installation/update guidance.

- Lowered the minimum to Laravel 12 / PHP 8.2 while retaining Laravel 13 support, with compatible development tools, baseline lockfiles and a framework/runtime CI matrix.

- Renamed the Composer package to `rsl/laravel-cognito` and its PHP namespace to `RSL\LaravelCognito`. Update consuming imports, bindings and Composer requirements together.
- Generalized installation, integration guidance and examples for Laravel applications using RSL self-hosted Cognito sign-in.

## Initial implementation — 2026-12-01 (unreleased)

- Initial private Laravel 13 / PHP 8.5 package and standalone Eloquent example.
- Authorization-code login with server-side state/nonce/PKCE, session locking and one-time callback consumption.
- RS256 ID-token verification, trusted JWKS caching/rotation limits and safe local redirects.
- App-owned identity resolution and pre-login policy; controlled opt-in linking and no email auto-linking.
- CSRF-protected POST logout; disabled-by-default, authorized and allowlisted IAM administration.
- Offline tests, CI and AWS/application integration documentation. Nothing published or deployed.
