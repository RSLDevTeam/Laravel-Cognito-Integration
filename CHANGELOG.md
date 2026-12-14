# Changelog

## 1.0.2 — Local defaults and per-role Cognito sync

- Assign the configured default Spatie role to new local users and use it at Cognito sign-in when no mapping applies.
- Add a checked-by-default outbound sync checkbox to each role mapping. Preserve Cognito role values outside the checked mappings.
- Export a mapped Cognito role only when the user holds all of its local target roles.
- Sync local role changes with both Spatie Permission 6 and 7.

## 1.0.0 — Cognito role persistence

- Apply saved Cognito role mappings at sign-in in the bundled Laravel app. Store assignments in Spatie's role tables and preserve locally managed roles.
- Accept blank public-path, public-route, and blocked-role fields in the Cognito settings form.

## 0.1.7 — land on home after saving role setup

- Show the app home page immediately after saving role setup when Cognito connection settings are awaiting review. The home page still displays the review notice.
- Return to the app home page after successfully saving Cognito connection settings.

## 0.1.6 — return to the app after role setup

- Return to the host application's home page after saving Cognito role setup. Validation errors return to the setup form.

## 0.1.5 — local roles and Cognito role mapping

- List existing Laravel roles once by name, including roles shared by multiple guards. Roles belonging only to other guards appear as unavailable for mapping.
- Use the host application's role-preservation list to determine which roles are managed locally. The package no longer reserves role names by default.
- Preserve saved mappings while creating, renaming, or deleting unrelated local roles.

## 0.2.0-rc.10 — automatic configuration review and .env settings

- Prompt for connection configuration automatically after installation and package upgrades; redirect authorized settings administrators to the review form and show a notice on other HTML pages.
- Save website-managed Cognito connection settings to the host `.env`, preserving unrelated entries, clearing cached configuration and recording only the reviewed version in setup storage.
- Migrate legacy encrypted connection settings into `.env` after explicit review and save; retain administrator authorization, CSRF checks and private secret handling.

## 0.2.0-rc.9 — local setup and safer defaults

- Add administrator-managed Cognito connection settings and derive unset callback and sign-out URLs from `APP_URL`.
- Allow explicitly opted-in local guest setup to prepare the Cognito and Spatie tables and save localhost sign-in URLs.
- Give local roles and Cognito mappings compact action menus for mobile editing and removal.
- Remove bundled role seeding. Prepare the Spatie tables and map Cognito role values to existing local roles.
- Derive the identity migration foreign key from the host Eloquent user model. Support bigint, UUID and ULID keys on custom user tables.
- Make first-sign-in account creation opt-in for the built-in resolver. Existing identity links continue to work.
- Make global web-route protection opt-in. Apps that relied on the previous default must enable it explicitly or attach Cognito middleware to protected routes.
- Require the host administrator gate for browser role setup by default. Allow guest setup only when explicitly enabled in the local environment. Use Artisan to prepare role support and run migrations. Package discovery and upgrades no longer create installer credentials.
- Replace the prefilled role list with an add/remove mapping builder and preserve saved mappings and validation input.
- Require a valid mapping before enabling role sync.

## 0.2.0-rc.8 — website installer and encrypted sync configuration

- Show a website setup button after installation or a package update, unlocked without login by a private installer code printed during package discovery. Revoke installer access when settings and role mapping are saved.
- Add the standard 12-role seeder, explicit role-support preparation, reviewed database migrations, role seeding and Cognito-to-local role selection to the protected setup screen.
- Configure Cognito sync, AWS region/user pool, registration/profile triggers and custom role-sync destination through the website. Encrypt saved access/secret keys with Laravel's application key and keep them out of forms, configuration caches and queue payloads.
- Offer request-based sync after database commit without a queue worker, alongside existing background sync. Preserve local changes on request-sync failure, log redacted diagnostics and skip rolled-back changes.
- Preserve private single-use setup links as a fallback, renew expired unfinished setup, rate-limit installer-code entry and bind migration execution to the reviewed pending files.
- Verify CSRF protection against the framework's actual production middleware on both Laravel 12 and 13.

## 0.2.0-rc.6 — environment-driven roles, sync and automatic route protection

- Enable role mapping from a JSON environment allowlist and queued sync from one master switch, with independent overrides and automatic mapped-role creation.
- Add explicit cognito:setup for Spatie model/config/migration preparation, scoped built-in sync authorization and durable redacted sync audit records. Preserve custom bindings and keep password/verification/deletion denied.
- Fix role-change sync for inferred host models and support public-page configuration through environment lists.

- Protect every web-group route with Cognito authentication by default, ordered ahead of ordinary auth middleware; preserve intended destinations and JSON 401 responses.
- Exempt actual package authentication endpoints and separately protected password routes without broadly opening the Cognito URL/name prefix.
- Support route-name/path public exceptions and an automatic-protection opt-out; leave non-web API authentication unchanged. Keep the seven-value environment setup.

## 0.2.0-rc.5 — automatic Laravel integration

- Automatically bind the Eloquent resolver and active-user policy when the application supplies no override; infer the user model from the configured Laravel guard.
- Register the identity migration with normal artisan migrate; support custom migration/schema opt-out. No migrations execute on boot.
- Detect disabled/soft-deleted users, provide a standard name fallback and infer the model for optional sync observers. Preserve custom bindings and deny-by-default administrative authorization.

## 0.2.0-rc.4 — minimal consuming-app configuration

- Reduce the published config and base environment example to seven Cognito connection settings; remove host-session and optional tuning entries from the required setup.
- Load advanced defaults internally, preserving existing advanced config/environment overrides and all optional features. Merge partial nested option groups without merging role/public-route lists by index.
- Document minimal installation, host-owned sessions and optional overrides.

## 0.2.0-rc.3 — WordPress-compatible broker requests

- Remove PKCE challenge/method from broker `/login` and verifier from `/oauth2/token`; retain session-bound random state and confidential-client Basic authentication.
- Keep nonce and S256 PKCE in direct Cognito mode; bind proof settings to each attempt across configuration changes.
- Document the broker’s confidential-client requirement and the absence of PKCE code-injection protection in compatibility mode.

## 0.2.0-rc.2 — RSL broker compatibility

- Default to the RSL broker contract: `/login`, state and S256 PKCE, omitting unsupported nonce/resource/max_age. Reauthentication uses supported `prompt=login`.
- Retain nonce enforcement for direct Cognito via `COGNITO_BROKER_COMPATIBILITY=false`, binding the expected nonce to each attempt. Signature/issuer/audience/expiry validation and recent-authentication requirements remain active.
- Add nonce-free callback, parameter rejection, reauthentication and in-flight configuration regression tests.

## Unreleased — complete Laravel package integration

- Supersedes the four-parameter compatibility flow: `/login` entry point, plus-encoded scopes, state, nonce and S256 PKCE; token exchange remains `/oauth2/token`.
- Required Spatie Composer dependency and adapter; configurable Eloquent provisioning, durable subject links, safe account collisions, allowlisted role replacement and privileged-role preservation.
- Exact case-sensitive `custom:user_role` blocking before resolver/provisioning, configurable first-account redirect and Cognito-only middleware with public exceptions and JSON errors.
- Disabled-by-default signed legacy migration verify/lookup routes, queued registration/profile/role sync, and recent-authentication/CSRF/rate-limited Cognito password form with explicit legacy ownership authorization.
- Expanded tests and installation, queue, IAM, migration, password and deployment documentation. No runtime updater or automatic host database migration.

## Earlier development changes — 2026-12-02

- Superseded experiment: matched broker authorization URLs to exactly `client_id`, `response_type=code`, `scope=openid+email+profile` and `redirect_uri`. Removed state, nonce, PKCE and provider parameters, token-request `code_verifier`, and mandatory ID-token nonce validation. Callbacks consume one expiring pending sign-in per session; starting another replaces it. Documented reduced login-CSRF/code-injection protection and direct-service API/configuration changes.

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
