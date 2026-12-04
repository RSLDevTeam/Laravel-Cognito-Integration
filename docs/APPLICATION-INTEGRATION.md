# Integrate RSL Cognito with a Laravel application

The package supports independent Laravel applications using the same existing Cognito pool. Prefer a separate app client per application. Use the supported Laravel/PHP versions listed in the README; upgrade and test an older host application separately before installing.

If the application already has this package installed, use the [upgrade guide](UPGRADING.md) to move between versions.

## Connect an application

1. Follow the [installation guide](INSTALLATION.md) to configure the GitHub VCS repository before running `composer require rsl/laravel-cognito`, then add the matching placeholders to the application’s `.env.example`. A local path repository remains available for development as described in the README. Laravel auto-discovers `RSL\LaravelCognito\CognitoServiceProvider`.
2. Publish `cognito-config` and configure this app's region, pool ID, trusted OAuth domain, client ID, optional secret, exact callback URI and sign-out URI. RSL's self-hosted sign-in interface must participate in the supported OAuth authorization-code flow. The package does not create or host the sign-in UI.
3. Add this app's callback and sign-out URLs to its Cognito app-client allowlists. Preserve other applications' entries. Enable authorization-code grant, `openid email profile`, and only the readable/writable attributes this application needs. User-writable claims must never grant application privileges.
4. For a standard Eloquent app, the package automatically binds its resolver and active-user policy and infers the user model from the Laravel auth guard. No AppServiceProvider changes are needed. Override `UserResolver` / `AccessPolicy` only for custom provisioning, tenancy, subscriptions or application admission rules; existing bindings are preserved.
5. Use the configured Laravel session guard for browser authentication. Preserve any independent API guards, JWT/token systems and endpoints. Do not switch API authentication to a session guard accidentally.
6. Web routes are protected automatically and redirect guests directly to Cognito before Laravel's normal auth middleware. Add route-name/path public exceptions in config as needed. Default package routes use the `cognito.` name prefix and are exempt automatically; register a login link and CSRF-protected POST logout form where useful. Remove legacy GET logout routes and decode-only token authentication when deliberately adopting the package.
7. Configure server-side sessions and shared lock-capable storage. Block all host session writers, use independent application keys and cookies, enforce production HTTPS, and rebuild configuration/route caches. See the main README for the complete session-lock settings.

## Review the additive identity migration

The package registers the identity migration automatically with `artisan migrate`; it never executes it during boot. Review it against the host database/user key before the normal staging/deployment migration. Publish `cognito-migrations` only when a custom schema needs adaptation before applying.

The migration uses the configured guard's Eloquent model, or `provisioning.model`, to find the user table and primary key. Laravel infers the foreign-key type for standard bigint, UUID and ULID keys. Set `provisioning.user_key_type` to `'bigint'`, `'uuid'` or `'ulid'` if your model needs an explicit type. Create the host user table first on the same database connection. Set any custom `provisioning.identity_table` before migrating and keep that name stable for rollback. Use case-sensitive/binary comparison for issuer and subject. Keep the unique issuer+subject constraint and restrictive foreign key. Never apply the standalone example's users-table migration to an existing application.

Store immutable issuer+subject separately from mutable email/display username. Multiple identities may belong to one local user, but each identity has exactly one owner. Keep identity tombstones for deleted accounts; never silently assign a previously owned identity to a new account.

## Existing accounts and account linking

Prepare an audited mapping report of existing local accounts to immutable Cognito subject, issuer and remote Username. Email/username matches are candidates for review, not proof of ownership. Resolve ambiguous matches, deleted users and account collisions explicitly. Do not reset passwords or change shared remote attributes while preparing the mapping.

Insert mappings only after authenticated ownership or a deliberate administrative decision, with database uniqueness constraints and transactions. The optional `AccountLinker` contract separates linking from normal login. The example linker requires the local owner to be authenticated and a fresh verified Cognito identity from a dedicated ownership flow; it refuses reassignment. No public linking endpoint is exposed.

Provision only fields required by the host schema. Preserve existing password hashes; create an unusable random local password only on initial provisioning if the schema requires one. Track `last_login_at` only if the host supports that field. Block disabled/deleted accounts before session authentication, and do not let password-login or reset routes provide a second login path for Cognito-only accounts.

## Authorization and optional administration

Implement app-specific access decisions before `Auth::login` and retain appropriate authorization middleware for subsequent requests. Do not inherit another application's custom role claims. An optional role adapter requires an explicit app-specific claim, allowlist and update/removal policy. Local user removal must never delete the shared Cognito identity.

Administration is separate from login and disabled by default. Explicitly enable each needed feature, configure attribute allowlists, provide host authorization/auditing and use scoped IAM permissions. Existing-account lookup/linking must not reset a password or update shared attributes incidentally. Global identity deletion affects every application using the pool.

AWS writes and local database transactions are not atomic. Inspect remote immutable identity state after partial failures and reconcile deliberately; a local rollback cannot undo a remote write. Preserve mappings when rolling back an application release, and never restore unsafe decode-only authentication as a rollback strategy.

## Stage before rollout

Test sign-in and denial, expiry and replay, account collisions, local access rejection, intended navigation, session regeneration and POST logout with an approved test account. Confirm that unrelated API authentication and other applications' pool configuration continue to work. Hosted login requires real external configuration and has not been tested by the local package suite.

## Built-in optional adapters and features

A configurable Eloquent resolver and Spatie adapter are now available alongside the custom contracts above. Spatie is a required Composer dependency and is installed into the host automatically if absent. Migration endpoints, queued registration/profile/role sync and the recent-authentication password form are independently configurable and disabled by default. Follow [FEATURES.md](FEATURES.md) for the host model/roles setup, signed migration format, IAM authorization, queue workers and controlled legacy ownership flow. Login redirects use `/login` with state (plus S256 PKCE and nonce in direct Cognito mode).

## Automatic setup for standard applications

The package now supplies `EloquentUserResolver` and `EloquentAccessPolicy` when the host has not bound those contracts. It infers the user model from the configured Laravel auth guard's Eloquent provider. No AppServiceProvider changes or provisioning model override are necessary for a standard users table. The built-in resolver requires an existing identity link unless `COGNITO_AUTO_CREATE_USERS=true` or `provisioning.create_users` is enabled. The built-in policy permits active persisted local users; it rejects soft deletion and an existing disabled flag. More restrictive membership/role policies remain application-owned overrides.

The identity migration is registered with `artisan migrate` automatically. For unsupported key types such as binary or composite keys, adapt the host schema and resolver as needed. To supply your own identity migration, publish and adapt the unapplied migration using the same filename, or disable migration loading with `provisioning.load_migrations=false`. Existing applied identity migrations are not rerun. No migrations execute during an HTTP request or provider boot.
