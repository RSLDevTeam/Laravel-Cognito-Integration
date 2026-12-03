# Optional features in a consuming Laravel application

This remains a Composer package. It uses the host application's users, session guard, password hasher, database, queue and permissions. No production host model or database is modified during installation. Optional role mapping, migration, sync and password actions default to disabled. The existing standalone example remains a minimal login example with its own resolver; choose the adapter below for the full configurable integration.

The source WordPress plugin was inspected in the neighbouring `WP-Cognito/wp-content/plugins/wp-cognito-sso` checkout: SSO, provisioning, settings, migration endpoints, profile/registration sync, password shortcode and update mechanism. Laravel replaces WordPress hooks with model/Spatie events, the shortcode with Blade/routes, REST authentication with middleware and plugin updates with Composer/deployment. Unsafe email-only account adoption and automatic email verification are deliberately replaced by explicit ownership policies.

## Minimal installation

The base package `.env.example` and published `config/cognito.php` contain only seven connection settings: region, pool ID, domain, client ID, client secret, callback URI and logout URI. The package automatically binds its Eloquent resolver and active-user access policy, using the configured guard's Eloquent user model. No host provider changes are required for standard users. Advanced defaults live inside the package in `config/defaults.php` and load automatically; do not publish or edit that internal file. Add only needed feature overrides to the host's `config/cognito.php`. The optional environment flags below are supported for existing installs, but are not a required checklist. Laravel session/cache/queue infrastructure stays under the host application's own configuration. The identity migration runs through normal `php artisan migrate`; package boot does not execute database migrations. Custom schemas can publish/adapt that migration or set `provisioning.load_migrations=false` and manage their own table.

For example, enabling the password form needs only `'password' => ['enabled' => true]` alongside its documented model/admin/ownership setup; the remaining password defaults are inherited. Empty role-preservation lists replace the defaults rather than retaining privileged role names implicitly.

## Environment-only role mapping and sync (0.2.0-rc.6)

Keep the seven connection values and add only the features needed:

```dotenv
COGNITO_ROLE_MAP='{"teacher":"teacher","student":"student"}'
COGNITO_SYNC_ENABLED=true
```

A nonempty JSON role map automatically enables Cognito-to-Laravel role mapping. Only names in this map can be assigned; unknown token roles cannot create roles. Configured local roles are created as needed in the selected guard. Existing `admin` / `super_admin` roles are preserved and cannot be newly granted from a claim by default.

The sync master switch enables queued local registration/profile sync; when mapping is enabled it also enables mapped-role sync. This is an explicit opt-in to writing the configured pool. A role map alone needs no IAM access. Sync alone needs no Spatie model trait. Nothing writes to Cognito until sync is enabled and a local event/job runs.

Run once in the consuming application after setting the environment:

```sh
php artisan config:clear
php artisan cognito:setup
php artisan migrate
php artisan queue:work database --queue=cognito
```

When Spatie roles are enabled, `cognito:setup` publishes missing permission config/migrations and the standard role seeder without overwriting existing files and adds the fully qualified `HasRoles` trait to the inferred host user model. It is an explicit CLI source change: review/commit the modified model and new migration. It never changes source during ordinary requests or provider boot, and never runs migrations or seeders by itself. The **Prepare database** button uses the same role preparation logic as the command and keeps setup access active, then applies the reviewed migrations and any standard permission migration it publishes, and lets the installer create or select Laravel roles afterward. Laravel's normal Composer package discovery opens public pending setup and prints its URL on installation or a changed release. The website button opens setup directly without a code or login; saving closes this public configuration window and hides the button. Any visitor can perform setup actions while this window is open, so finish setup before exposing the deployment to untrusted traffic. Discovery also writes an optional single-use fallback URL to `storage/app/cognito/setup-link.txt`; this file is owner-only and its secret URL is never printed. The [role setup screen](../README.md#administrator-role-setup-screen) supports database preparation, local role creation and independent Cognito role values before saving the mapping without logging in. The setup command can explicitly replace a lost or expired link in the same private file. Open the link once within 30 minutes; the browser grant ends at that deadline or when a mapping is saved. Until a mapping is saved, the next web request or package discovery automatically replaces expired access with a new private link. Retrieve it from the same private file without running a command. Live sessions remain valid until expiry; completion stops renewal for that release. Generating another link replaces previous temporary access. Ongoing administrator access can use the host's setup gate. Existing Spatie trait use is retained; conflicting custom role methods/properties require a custom adapter instead of being overwritten. UUID/ULID hosts must prepare a compatible Spatie schema before this automatic standard-bigint setup. Restart long-running application/queue workers after setup so they load the model trait.

No `AppServiceProvider` or PHP configuration changes are required for standard sync. The package supplies a sync-only AdminAuthorization policy, enables only required create/update operations and allowlists only profile fields plus the selected custom role attribute. The policy refuses reads/writes outside the sync execution scope and always denies password setting, verification and deletion. Existing custom authorization bindings remain in control. Successful remote sync writes are persisted in `cognito_sync_audits` with local user ID, immutable username, action, attribute names and time, without attribute values or secrets. Its migration is registered automatically when sync is enabled; run normal migrations before starting workers. Remote-success/audit-failure stays a terminal reconciliation case.

AWS credentials/IAM and the queue infrastructure still belong to deployment. Use an execution role or the standard AWS credential chain, grant the configured pool only `ListUsers`, `AdminGetUser`, `AdminCreateUser` (registration) and `AdminUpdateUserAttributes` (updates), and run a worker. The package does not create credentials, IAM policies or AWS custom attributes. It never automatically verifies email or adopts an existing remote identity by email.

Optional environment overrides, only when needed:

| Variable | Default / purpose |
| --- | --- |
| `COGNITO_ROLES_ENABLED` | Inferred from a nonempty `COGNITO_ROLE_MAP`; explicit false disables inbound mapping |
| `COGNITO_ROLE_CLAIM` | `custom:user_role` |
| `COGNITO_PRESERVE_ROLES` | `admin,super_admin` |
| `COGNITO_CREATE_MAPPED_ROLES` | True for an environment role map; create only approved local roles |
| `COGNITO_SYNC_REGISTRATION` / `COGNITO_SYNC_PROFILE` | Inherit the sync master switch; separately overridable |
| `COGNITO_SYNC_ROLES` | Master switch AND mapping enabled; separately overridable |
| `COGNITO_SYNC_ROLE_ATTRIBUTE` | `custom:user_role`; must be a custom attribute owned by this application |
| `COGNITO_QUEUE_CONNECTION` | `database`; `sync.queue` remains `cognito` |
| `COGNITO_PUBLIC_PATHS` | Comma-separated public URL patterns, e.g. `/,about,legal/*` |
| `COGNITO_PUBLIC_ROUTES` | Comma-separated public route-name patterns, e.g. `health,public.*` |
| `COGNITO_PROTECT_WEB_ROUTES` | True; false restores manual middleware selection |

Malformed JSON/role-map values fail configuration rather than silently permitting arbitrary roles. Explicit host PHP configuration and bindings still override package defaults. In older published configs, remove stale default-only `roles`, `sync` or `admin` overrides if you want the new environment-derived defaults; an explicit `COGNITO_ADMIN_ENABLED=false` also continues to deny sync administration. Keep intentionally restrictive overrides.

## Sign-in URL and security

The browser is redirected to:

```text
https://sso.rslgroup.io/login?client_id=<configured-client>&response_type=code&scope=openid+email+profile&redirect_uri=<encoded-callback>&state=<random>
```

The domain and callback come from environment/configuration; staging hostnames and real client IDs are not embedded. Session-bound random state is mandatory and cannot be overridden by browser query parameters. To match the WordPress flow, broker mode omits `code_challenge`/`code_challenge_method` from login and `code_verifier` from the token exchange. The broker must return state. `COGNITO_BROKER_COMPATIBILITY=true` is the default for the inspected RSL broker, which rejects `nonce`, `resource` and `max_age`; these are omitted and nonce is not required in the signed broker token. Direct Cognito/OIDC deployments should set `COGNITO_BROKER_COMPATIBILITY=false` to enable S256 PKCE and nonce validation. This requirement is captured with each login attempt and cannot be downgraded by a later config change. Token exchange remains `/oauth2/token`. Client secrets remain server-side. The inspected RSL broker requires a confidential client secret when PKCE is omitted, so configure `COGNITO_CLIENT_SECRET` for broker mode. PKCE code-injection protection is absent in this mode; signature/claims and state validation still apply. JWKS is cached and issuer/audience/expiry/signature checks remain in force.

Relative `url.intended` values take priority over the fallback. Set `COGNITO_FIRST_LOGIN_REDIRECT=/welcome` for newly provisioned local accounts when there is no intended destination. External redirects are rejected. Custom resolvers can return a newly created Eloquent user with `wasRecentlyCreated`; host-specific onboarding state can instead be implemented inside the host flow.

## Install Spatie and choose provisioning

Spatie is a **required package dependency**: `composer require rsl/laravel-cognito` installs it in the main Laravel project automatically when absent. Composer reuses an existing compatible version. To record it as an explicit top-level application requirement, the requested command is:

```sh
composer require spatie/laravel-permission
```

For a **new Spatie installation**, follow its [installation documentation](https://spatie.be/docs/laravel-permission/v6/installation-laravel):

```sh
php artisan vendor:publish --provider="Spatie\Permission\PermissionServiceProvider"
```

Review the published migration/config for the host's key types, table names, cache and team settings **before** the normal deployment migration. The explicit `cognito:setup` command can add `HasRoles` to the existing model automatically. Alternatively add that trait manually; do not overwrite the model. Do not repeat publication over an existing permission setup. Seed only deliberately approved roles, with `guard_name` equal to `cognito.guard`; the adapter never creates arbitrary roles from tokens. The environment map enables creation of its approved local roles; PHP-only maps retain explicit pre-creation unless `roles.create_mapped=true`. Permission definitions remain application-owned. Team-enabled hosts must establish the permission team context before sign-in; multi-tenant hosts can implement `RoleAdapter` for their own context rules.

Publish/review the Cognito config and identity migration as described in the README. Configure `config/cognito.php`:

```php
'user_resolver' => \RSL\LaravelCognito\Auth\EloquentUserResolver::class,
'provisioning' => [
    'model' => \App\Models\User::class,
    'identity_table' => 'cognito_identities',
    'claims' => ['email' => 'email', 'username' => 'cognito:username', 'name' => 'name'],
    'columns' => [
        'email' => 'email', 'username' => null, 'name' => 'name',
        'verified_at' => 'email_verified_at', 'disabled' => null,
    ],
],
'roles' => [
    'enabled' => true,
    'claim' => 'custom:user_role',
    'map' => ['staff' => ['staff'], 'editor' => ['editor']],
    'adapter' => \RSL\LaravelCognito\Auth\SpatieRoleAdapter::class,
    'preserve' => ['admin', 'super_admin'],
],
```

The default `EloquentAccessPolicy` admits persisted active users of the inferred/configured model. Bind a custom `AccessPolicy` for app-specific admission rules; existing bindings always win. Column names are trusted deployment settings, never request input. An existing `disabled` attribute is detected automatically. Set the optional `disabled` column for a different host flag; soft-deleted users are also denied. Set `username` column only if the schema has one. Enabled profile columns require their configured string claims. The standard name claim can be absent: display name falls back to given/family names, Cognito username or email. Custom name claims still require a value. Use a custom `UserResolver` for optional-email models or more complex profile rules. Users and identity links must share the default database connection so creation/role updates roll back together. Keep unique email and `(issuer, subject)` constraints; use the correct key type and case-sensitive identity comparison.

Accounts are matched by durable issuer/subject. An email collision fails safely, even when the email is verified. Existing local password hashes are preserved. New users receive a random hashed password for schema compatibility. Alternate email claims are never treated as verified solely because `email_verified` is true for Cognito's standard email claim. Linking existing accounts requires a separate, freshly proven ownership/admin flow; the existing `AccountLinker` example shows that boundary.

Mapped roles are replaced on each login. Missing/unknown role values remove managed roles. Unmanaged local roles and configured privileged roles remain. Protected roles cannot be newly granted from claims. Set `roles.preserve=[]` only if deliberate remote management of those roles is appropriate. Custom permission systems can implement `RoleAdapter`; installing Spatie remains automatic even when using another adapter.

`COGNITO_BLOCKED_ROLES=student,parent` blocks exact, case-sensitive values from **`custom:user_role`** before any resolver, local writes or login, regardless of the mapping claim. Token values can be comma separated; whitespace is trimmed. `student` matches `student, staff`, but not `Student` or `student-helper`. Malformed non-string role claims fail safely. Existing sessions are not automatically revoked.

## Automatic protection and public pages

By default **every route in Laravel's `web` middleware group requires a Cognito-authenticated session**, including unnamed routes and routes already using Laravel's `auth` middleware. No per-route `cognito` middleware or bootstrap/AppServiceProvider changes are needed. Normal web routes can be declared unchanged:

```php
Route::get('/account', AccountController::class)->name('account');
```

Guest browser GETs preserve their relative path/query and redirect to the package login route. A successful callback returns to that destination. JSON requests on protected web routes receive `401 {"error":"cognito_authentication_required"}`. A local login alone does not satisfy Cognito authentication. Non-web/API routes retain the host's existing authentication.

The package's actual login, callback, logout, signed-out and reauthentication controller actions are exempt automatically, including custom route prefixes/names. This does **not** exempt arbitrary routes named `cognito.*` or URLs under `/cognito/`. The package password routes retain their own recent-authentication, CSRF and rate-limit middleware and support their separately authorized local legacy flow.

Add only needed exceptions to the host's existing `config/cognito.php`:

```php
'public_routes' => ['health', 'public.*'], // Route-name patterns.
'public_paths' => ['/', 'about', 'contact', 'legal/*'], // Paths, without query strings.
```

There are no public pages configured by default. Paths match with or without a leading slash, root is `/`, and `*` is an explicit wildcard. Route-name exceptions are preferable when URLs may change. Exceptions skip Cognito protection only; independent host middleware still applies. No new environment variables are required. After editing exceptions, refresh the normal Laravel config cache.

For an application that deliberately wants manual route selection, set `'protect_web_routes' => false`. Then the existing `->middleware('cognito')` alias protects selected routes as before. This opt-out does not disable an explicitly attached `cognito` middleware. Existing automatic and explicit middleware can coexist.

## Queued Laravel-to-Cognito sync

Choose switches independently:

```dotenv
COGNITO_SYNC_REGISTRATION=false
COGNITO_SYNC_PROFILE=false
COGNITO_SYNC_ROLES=false
COGNITO_QUEUE_CONNECTION=database
COGNITO_ADMIN_ENABLED=false
```

The environment master switch automatically supplies the sync-only authorization policy and minimal feature/attribute allowlists, using the inferred model. For custom host policies or PHP-only configuration, configure the model, admin authorization binding, individual `admin.features.create` / `update` switches and `admin.create_attributes` / `update_attributes` allowlists explicitly. Typical profile attributes are `email` and `name`; role sync additionally requires the explicitly selected `sync.role_attribute`. Roles use the reverse of `roles.map`; multiple matching remote values are comma separated. The role attribute must exist in the pool and belong to this application. No unrelated app's claim should be writable.

The observer queues on local creation/update after transaction commit. Spatie role attach/detach events queue role-only jobs; the package enables Spatie events when role sync is enabled at boot. Inbound Cognito provisioning/role updates are suppressed from outbound sync. Custom resolvers are also suppressed when called by the callback; direct host imports can wrap operations in `app(SyncContext::class)->inbound(fn () => ...)`. For a custom adapter or bulk SQL changes without model/Spatie events, explicitly dispatch `SyncUser($localId, 'roles')` after commit.

Jobs contain only a local ID and operation type, re-read current state and skip disabled/deleted users. Profile-only and role-only sync do not create missing identities. Registration creates an application-key-derived immutable username, never adopts an existing email account, and records the returned subject. A timed-out create can be reconciled against that deterministic username on retry. Don't rotate APP_KEY with unfinished provisioning jobs. Creation suppresses invitations; email verification is never automatically set to true. No password is queued or copied.

Configure an asynchronous connection (`database`, Redis or SQS), its tables/infrastructure and shared queue locks; do not use `sync` for production. Start a worker:

```sh
php artisan queue:work database --queue=cognito --tries=5 --timeout=60
```

Use the selected connection if different. Set `retry_after`/SQS visibility above the worker timeout and configure failed-job storage. Jobs serialize per local user with a 120-second lock; only temporary AWS failures/throttling are retried, with 10/60/180/600-second backoff and at most five attempts. Permanent conflicts/authorization/configuration and successful remote writes with failed auditing are failed for review. Inspect/reconcile AWS state before manually retrying failed jobs; a local transaction cannot roll back AWS. A host audit implementation must be safe and must never record credentials or passwords. Restart workers after deployment. No running worker is started by package installation.

## Signed legacy migration endpoints

Enable `COGNITO_MIGRATION_ENABLED=true`, configure the local model/columns and set `COGNITO_MIGRATION_SECRET` to a dedicated randomly generated secret of at least 32 characters. Use a shared rate-limit cache and correctly configured trusted proxies. Keep the secret only in application/Lambda secret storage.

| Endpoint | JSON body |
| --- | --- |
| `POST /api/cognito-migrate/v1/verify` | `{"username":"email-or-username","password":"existing-local-password"}` |
| `POST /api/cognito-migrate/v1/lookup` | `{"username":"email-or-username"}` |

An optional `migration.username_column` enables username matching; otherwise identify users by email. Ambiguous, disabled and deleted accounts fail. Password verification uses Laravel's configured hasher, without changing the hash. The server never serializes a user model.

Send `Content-Type: application/json` and `Accept: application/json`. Sign the exact JSON bytes **after** serialization, without re-encoding between signature and transmission:

```text
X-Cognito-Migrate-Timestamp: <Unix timestamp in seconds>
X-Cognito-Migrate-Signature: lowercase_hex(HMAC_SHA256(secret, timestamp + "." + raw_body))
```

The timestamp must be within 300 seconds either way. The signature is compared in constant time. Each IP is limited to 30 requests/minute by default, including invalid signatures; request bodies are capped at 16 KiB. The endpoints use no session/CSRF middleware because this is server-to-server authentication. Valid signatures remain replayable inside the five-minute window; use TLS and protect the secret.

A successful response is `{"ok":true,"user":{"id":"123","email":"person@example.com","email_verified":false,"name":"Person"}}`. Configuring a username column adds `username`; disabling the name column omits `name`. The `ok`/`user` envelope follows the WordPress endpoint; names inside `user` follow Laravel conventions rather than WordPress's `user_login`/`display_name`. Adapt the Lambda field mapping accordingly. Invalid credentials return 401, unknown lookup 404, invalid signatures 401, invalid payloads 422 and rate limits 429. No passwords, hashes, roles or tokens are returned. Restrict access at the network edge when practical and disable request-body recording for both endpoints.

## Authenticated Cognito password form

Enable `COGNITO_PASSWORD_ENABLED=true`, configure the local model and admin settings, bind `AdminAuthorization`, and allow `admin.features.set_password`. The IAM role needs `ListUsers`, `AdminGetUser` and `AdminSetUserPassword`. The form is at `/cognito/password` (or the configured route prefix); it uses the host web session, CSRF token, password confirmation, rate limiting and no-store responses.

The action requires authentication within `password.recent_seconds` (300 by default, bounded 30–900), proven either by the callback's signed Cognito `auth_time` for this session/user, or Laravel's successful `auth.password_confirmed_at` password-confirmation flow. Missing/stale proof redirects browsers to `/cognito/reauthenticate`, which sends supported `prompt=login` in broker mode (`prompt=login&max_age=0` in direct Cognito mode); JSON receives 403. A new OAuth login clears old local confirmation proof. Do not expose a route that sets confirmation timestamps without verifying credentials. Successful password changes consume the recent proof.

Only the authenticated user's stored subject selects the account. The service looks up by subject and verifies the immutable remote username/subject before setting a permanent password; request fields cannot select a target. Disabled, ambiguous, missing linked and external-provider accounts fail safely. AWS enforces the pool's current password/history policy; useful local messages do not echo AWS messages. The local password hash is untouched, submitted password fields are not flashed or queued, and email is never marked verified by this flow.

Legacy handling defaults to denied. To deliberately enable it, set `password.legacy=true` and bind a class implementing `LegacyIdentityAuthorizer` in `password.legacy_authorizer`. Its `authorize($localUser, $candidate)` must require fresh remote ownership proof or an explicitly authorized/audited migration; it must throw on denial. An authenticated local session, matching email, or even verified email alone is insufficient. A null candidate authorizes creation only. Username/email lookups reject ambiguity/collisions. Candidate ownership is recorded once without reassigning existing identities. Creation additionally requires admin create/update permissions and allowlists and uses the same deterministic recovery strategy as registration sync. Do not provide a blanket-allow authorizer. AWS changes and local links are not atomic; reconcile partial failures before retries.

## Deployment and references

Use normal tagged Composer releases, reviewed lockfiles, database migrations and deployment pipelines. There is no runtime updater. Publish/review new views, merge configuration changes, refresh config/route/view caches and restart queue workers. Do not overwrite existing app configs or automatically run host migrations from a package provider. Verify a live staging login/logout, fresh reauthentication, migration Lambda and enabled sync with an approved test account before rollout.

Implementation was checked against the installed Laravel 12 and Spatie 6.25 source plus official [Laravel authentication](https://laravel.com/docs/12.x/authentication), [queues](https://laravel.com/docs/12.x/queues), [Spatie installation](https://spatie.be/docs/laravel-permission/v6/installation-laravel), [Cognito `/login`](https://docs.aws.amazon.com/cognito/latest/developerguide/login-endpoint.html), [permanent password API](https://docs.aws.amazon.com/cognito-user-identity-pools/latest/APIReference/API_AdminSetUserPassword.html) and [AWS credential chain](https://docs.aws.amazon.com/sdk-for-php/v3/developer-guide/guide_credentials_default_chain.html). See [verification evidence](VERIFICATION.md) for the actual checks run and remaining live AWS setup.

## Upgrade to 0.2.0-rc.3

Release candidate 1 sent a nonce the RSL broker does not support. Update to `0.2.0-rc.3`, set `COGNITO_BROKER_COMPATIBILITY=true` (the new default), run `php artisan config:clear` and rebuild your usual config cache. Start a **new** sign-in from the Laravel app; an existing copied URL still contains the rejected parameters. Login URLs retain `/login`, plus-encoded scopes and state. Release candidate 3 also removes PKCE parameters from broker login and token requests. Use a configured confidential broker client; direct Cognito mode retains PKCE. Password actions still require recent authentication; absence of `auth_time` does not become a successful confirmation.

### Website-configured sync

The pending setup form also supports a master sync switch, region, pool ID, AWS access/secret keys, registration/profile triggers, and role sync with a `custom:user_role` default destination. See [website sync settings](../README.md#cognito-sync-and-aws-credentials-in-the-website-setup). Credentials are authenticated-encrypted with Laravel's application key; saved settings are runtime overrides rather than edits to `.env` or cached PHP configuration. Empty key fields retain saved credentials; explicit removal restores the default AWS credential chain. The form never displays saved keys, and validation does not flash submitted keys. The website combines permission-file publication, model preparation and reviewed migrations in one button. Select request execution for sync without a worker, or background execution with a hosting-managed worker. Request execution happens after commit, retains local saves on remote failure, and does not automatically retry. The form explicitly asks whether to enable user sync and never bulk uploads existing accounts. No live AWS validation is performed by saving the form.
