# RSL Laravel Cognito Integration

Reusable Composer package (`rsl/laravel-cognito`, namespace `RSL\LaravelCognito`) for any application on the supported Laravel/PHP versions that needs RSL self-hosted Cognito sign-in. Each application keeps its own users, access policy and Laravel session while authenticating against an **existing** Cognito user pool. Composer release versions are supplied by Git tags. This repository implements authorization-code sign-in, verified ID tokens, application-owned user resolution/access decisions, safe local redirects and POST logout. It never creates a pool. Optional migration endpoints, queued local-to-Cognito sync and a sensitive password form are disabled by default. See [optional features and host setup](docs/FEATURES.md).

## RSL self-hosted sign-in

The RSL sign-in interface may be self-hosted; user-pool identity and token signing remain in Amazon Cognito. Configure the trusted OAuth hostname that serves the authorization, token and logout endpoints required by this package. A standalone sign-in UI must integrate with that authorization-code flow; its webpage URL alone is not an OAuth endpoint. No RSL deployment hostname or credentials are assumed or bundled.

## Supported versions

Minimum requirements are **Laravel 12 and PHP 8.2**. The package supports Laravel `^12.0 || ^13.0` and PHP `^8.2`; Laravel 13 itself requires PHP 8.3 or later. Spatie Laravel Permission is a required Composer dependency and is automatically installed into consuming Laravel applications if missing. No authentication starter kit, Sanctum or API JWT package is required. Use `php artisan cognito:setup` to prepare Spatie’s model trait/migrations, then run migrations; an environment role map enables creation of its approved local roles; see [setup](docs/FEATURES.md).

The committed package and example lockfiles use a PHP 8.2-compatible Laravel 12 dependency set. Development tooling resolves compatible versions: Testbench 10 / PHPUnit 11 for the PHP 8.2 baseline, and Testbench 11 / a compatible PHPUnit release for Laravel 13. Composer's root `config.platform.php=8.2.0` keeps baseline updates installable on PHP 8.2 even when dependencies are resolved using a newer development machine; this root-only setting does not restrict consuming applications to Laravel 12.

The full test suite is run against the lower baseline and Laravel 13 separately. See [verification evidence](docs/VERIFICATION.md) for actual runtime/framework versions and results. CI checks Laravel 12 on PHP 8.2/8.5 and Laravel 13 on PHP 8.5/8.6. Exact tested dependency versions are recorded in the lockfiles and verification report.

## Install from GitHub

The Composer package is **`rsl/laravel-cognito`**, distributed directly from [RSLDevTeam/Laravel-Cognito-Integration](https://github.com/RSLDevTeam/Laravel-Cognito-Integration). [v0.1.0](https://github.com/RSLDevTeam/Laravel-Cognito-Integration/releases/tag/v0.1.0) is available. It is not registered on Packagist: configure the repository **before** requiring the package, from your consuming Laravel application's directory:

```sh
composer config repositories.cognito vcs 'git@github.com:RSLDevTeam/Laravel-Cognito-Integration.git'
composer require rsl/laravel-cognito
```

Repository setup is needed once per consuming application, and the installing account or SSH/deploy key must have repository access. Commit the application's repository configuration and lockfile. Without an explicit version, Composer selects the latest compatible stable release. For **package not found**, repository access checks and matching `.env.example` variables, see the [complete installation guide](docs/INSTALLATION.md).

To pin an exact release, use `composer require 'rsl/laravel-cognito:0.1.0'`. The `^0.1` constraint allows releases from `0.1.0` up to, but not including, `0.2.0`. Commit the consuming application's `composer.lock`; deployment `composer install` installs the version recorded there. To deliberately adopt a newer allowed release, run `composer update rsl/laravel-cognito --with-dependencies`, test it, and commit the updated lockfile.

For an existing installation, follow [upgrading an application](docs/UPGRADING.md), including exact pins, compatible updates, breaking releases, configuration review and rollback. See [versioning and releases](docs/RELEASING.md) for main-branch protection setup, automatic releases after merged pull requests, explicit minor/major versions and retry behavior. Composer reads versions from Git tags; the package intentionally has no hardcoded `version` field and does not need Packagist publication.

Use Composer's own authentication storage for repository credentials, not committed URLs. For local development:

```sh
composer config repositories.cognito path '/absolute/path/to/Laravel Cognito'
```

Before requiring the untagged local package, set the path repository's version explicitly in the **host** `composer.json`:

```json
{"repositories":[{"type":"path","url":"/absolute/path/to/Laravel Cognito","options":{"symlink":true,"versions":{"rsl/laravel-cognito":"0.1.0"}}}]}
```

Then run `composer require 'rsl/laravel-cognito:^0.1'`. The complete example already includes this path/version setup. Laravel discovers `CognitoServiceProvider` automatically. Manual registration is also supported if discovery is disabled.

```sh
php artisan vendor:publish --tag=cognito-config
php artisan vendor:publish --tag=cognito-views
php artisan vendor:publish --tag=cognito-migrations
```

The package registers its identity migration automatically with normal `php artisan migrate`. Laravel's standard bigint, UUID and ULID keys work with custom user table and primary key names. Publish the migration only if you need to adapt it for a different schema. Package boot never runs migrations. Review its user table/key type and database collation before `php artisan migrate`. Never apply the example's users-table migration to an existing application. Use the host's own application key; generate one for a **new** app with `php artisan key:generate`. Do not rotate an existing app's key as part of installation.

## Application contracts

The package binds `UserResolver` to `EloquentUserResolver` and `AccessPolicy` to `EloquentAccessPolicy` automatically. It uses the Eloquent model from the configured Laravel session guard (normally `App\Models\User`), so a standard app needs no `AppServiceProvider` changes or extra model setting. The default policy permits persisted active users, rejecting soft-deleted accounts and an existing `disabled` flag. Existing email collisions require explicit linking. Optional role mapping remains disabled.

For application-specific provisioning or admission rules, override either contract in your service provider's `register()` method:

```php
$this->app->bind(\RSL\LaravelCognito\Contracts\UserResolver::class, \App\Auth\CognitoUserResolver::class);
$this->app->bind(\RSL\LaravelCognito\Contracts\AccessPolicy::class, \App\Auth\CognitoAccessPolicy::class);
```

The `examples/laravel-app/app/Auth` directory contains executable Eloquent implementations; adapt their namespace and model to your host. Alternatively set serializable implementation class names in `cognito.user_resolver` / `cognito.access_policy`. Explicit invalid overrides fail rather than silently falling back. Optional administration still requires its own host authorization binding; browser responses deliberately reveal only a generic failure. Resolution and policy evaluation run only after verification. Policy rejection prevents session authentication.

`UserResolver::resolve(VerifiedIdentity): Authenticatable` owns provisioning and identity linking. `AccessPolicy::allows(Authenticatable, VerifiedIdentity): bool` owns application access. `VerifiedIdentity` is readonly: `issuer`, `subject`, optional Cognito `username`, `email`, nullable boolean `emailVerified`, `name`, `givenName`, `familyName`, and `hasClaim()` / `claim()`. `false` is distinct from an absent verification claim. Other verified claims are available by value; nonce and OAuth token fields are excluded. Do not construct this object from unverified browser data.

The package does not own your local model, table, roles, password policy, business relationships or API authentication. It emits no token-bearing login events and retains no OAuth token after verification.

## Configuration and routes

Copy the Cognito connection settings from `.env.example` into your app’s `.env` and set Laravel’s `APP_URL`. The callback and sign-out URLs are derived from `APP_URL` by default. Set `COGNITO_CALLBACK_URI` or `COGNITO_LOGOUT_URI` only if you need to override one of them. The published `config/cognito.php` exposes the connection settings and both optional URL overrides. Internal `config/defaults.php` supplies advanced defaults automatically; add only needed overrides to the host’s `config/cognito.php`. Partial option groups inherit their missing defaults, and explicit lists replace their defaults. Existing advanced environment overrides still work, but none are required for basic installation. Standard host user-model bindings are automatic; existing custom bindings and normal Laravel session setup still apply. `domain` is a hostname only, never a URL, path or query. Endpoints use HTTPS. Issuer/JWKS are derived from configured region and pool, never from a JWT header or payload. Commercial AWS and the China DNS suffix are implemented; GovCloud and isolated partitions are rejected. Availability and hosted domain configuration in a partition remain AWS prerequisites.

Default routes all use Laravel's `web` middleware:

| Method | Path | Name | Behavior |
| --- | --- | --- | --- |
| GET | `/cognito/login` | `cognito.login` | Create a bounded login attempt and redirect |
| GET | `/cognito/callback` | `cognito.callback` | Consume, redeem, verify, resolve, authorize, authenticate |
| POST | `/cognito/logout` | `cognito.logout` | CSRF-protected local and hosted logout |
| GET | `/cognito/signed-out` | `cognito.signed-out` | Public landing page, no automatic login |

Set `cognito.routes.enabled=false` to register `AuthenticationController` actions yourself. Include `web`, the same configured names (or customize the published views), and `->block(120, 10)` on login, callback and logout. Prefix and name prefix are configurable. Login query parameters are not forwarded. Sign-in URLs use **`https://<configured-domain>/login`**, starting with `client_id`, `response_type=code`, `scope=openid+email+profile` and the configured `redirect_uri`, followed by random `state`. Broker mode sends no PKCE parameters. Direct Cognito mode adds `code_challenge`, `code_challenge_method=S256` and nonce. There is no `/oauth2/authorize` redirect. Browser query parameters cannot override these values. The token exchange still uses Cognito’s `/oauth2/token` endpoint.

If your app expects a route named `login`, register a local alias redirect to `cognito.login`, or use Laravel's guest redirect configuration. The example uses `redirectGuestsTo(fn () => route('cognito.login'))`; another app can use its existing auth middleware's redirect hook. If the callback or sign-out URL is unset, it defaults to Laravel’s `APP_URL` plus the corresponding route path. Keep the actual URLs exactly equal to the Cognito app client’s allowlists.

```blade
<a href="{{ route(config('cognito.routes.name_prefix').'login') }}">Sign in</a>
@include('cognito::logout-form')
```

Views can be published or overridden under `resources/views/vendor/cognito`. Do not turn logout into a GET link. There are no general administration routes. Optional password routes require authentication, recent authentication, CSRF and rate limiting.

## Automatic web-route protection

By default, installing the package leaves existing web routes and Laravel login unchanged. Attach `->middleware('cognito')` to the routes that need Cognito. To protect the entire Laravel `web` middleware group, set `COGNITO_PROTECT_WEB_ROUTES=true` or set `protect_web_routes` to `true` in the host's Cognito configuration. Guests redirect to sign-in and return to the original relative URL after login; JSON requests receive 401. The package's real Cognito endpoints are exempt, while password endpoints keep their own recent-authentication protection. Non-web/API routes retain their existing authentication.

If you enable global protection, add public-page exceptions to your host `config/cognito.php`:

```php
'public_routes' => ['health', 'public.*'],
'public_paths' => ['/', 'about', 'legal/*'],
```

A URL merely starting with `/cognito/` is not automatically public. See [public-page setup](docs/FEATURES.md#automatic-protection-and-public-pages).

## Session, locks, cookies and cache

The package permits **server-side** `file`, `database` and `redis` session drivers. It requires a `file`, `database` or `redis` lock store and holds the Laravel session lock before session read, through one-time consumption, code redemption and response save. `cookie` and process-local `array` sessions/locks are rejected for login. The package's own routes block for 120 seconds, waiting up to 10 seconds.

Configure **all host session-writing routes** to block too, preferably globally in the host `config/session.php`:

```php
'block' => true,
'block_store' => 'file',
'block_lock_seconds' => 120,
'block_wait_seconds' => 10,
```

Use Redis or database storage shared by every server in a multi-server deployment; a file store is supported only where every participating process uses the same filesystem. The host resolver/policy must finish within the lock lease (120 seconds by default); increase the lease on every participating route if it performs slow work. Otherwise a lease expiry or unlocked host writer can undermine session serialization. Database cache/lock/session tables must already exist if those drivers are selected. Do not share cookies, session stores or APP_KEY between independent apps as SSO.

Every sign-in uses session-bound random state. Broker compatibility mode matches the WordPress request fields and omits `code_challenge`, `code_challenge_method` and token-request `code_verifier`. By default `COGNITO_BROKER_COMPATIBILITY=true` matches the RSL broker, which rejects `nonce`, `resource` and `max_age`: none are sent, and nonce is not required in its signed token. For direct Cognito/OIDC, set this flag to `false` to enable S256 PKCE and nonce validation. Nonce/verifier requirements are stored with each attempt so changing configuration cannot downgrade an in-flight strict login. Up to five unexpired tab attempts are tracked independently (configurable `attempt_limit`); each expires after 300 seconds by default and can be consumed once. Session locks serialize consumption, which is persisted before remote calls, including denied callbacks. A callback with absent, invalid, expired or replayed state fails. The broker must return state. The inspected RSL broker requires a confidential client with its configured secret when PKCE is omitted; set `COGNITO_CLIENT_SECRET` for this flow. Removing PKCE means the broker flow no longer has its code-injection protection; session-bound state and token validation remain. Reauthentication uses the supported `prompt=login`; direct Cognito mode also sends `max_age=0`. Signed token signature/issuer/audience/time checks apply in both modes.

Use Secure + HttpOnly + SameSite=Lax cookies for top-level GET OAuth callbacks, independent cookie names per application, HTTPS and `APP_DEBUG=false`. SameSite=Strict may lose the session on the cross-site callback. Restrict cookie domain to this app. `COGNITO_ALLOW_LOCAL_HTTP=true` permits only `http://localhost` / `http://127.0.0.1` callback and logout URLs; set Secure=false **only** for such local development.

JWKS cache keys include a hash of the trusted issuer. Cache entries expire in 60–86400 seconds (3600 default). RSA / RS256 signing metadata and `kid` are checked. An unknown key triggers at most one fetch per issuer per cooldown (10–300 seconds, 30 default), serialized by a cache lock. Rotation within the cooldown can fail safely until the cooldown ends. Compatible known keys in an unexpired cache entry remain usable without a fetch. Expired keys are **not** used on an outage; there is no stale fallback. Unknown keys, malformed responses and unverifiable signatures always fail. Network calls have bounded timeouts, disable redirects and do not blindly retry one-use code redemption. Use a shared lock-capable JWKS cache on multiple servers.

Only relative local intended paths are accepted, including values from `url.intended`; absolute URLs (even same-origin), scheme-relative, encoded slash/backslash and control-character bypasses are discarded. Set `cognito.fallback` to a local relative path. Hosts that need intended navigation should store a relative path explicitly.

After changing environment/configuration:

```sh
php artisan config:clear
php artisan config:cache
php artisan route:clear
```

Rebuild your normal deployment route cache if used. Environment reads occur only inside configuration files.

## Local identity and controlled linking

The built-in resolver signs in users with an existing Cognito identity link. To let it create local accounts on first sign-in, set `COGNITO_AUTO_CREATE_USERS=true` or add `'provisioning' => ['create_users' => true]` to the host's Cognito config. Rebuild the configuration cache after changing the setting. A host-supplied resolver controls its own provisioning rules.


The optional migration stores a unique `(issuer, subject)` and a foreign key to a local user. It supports multiple identities per user and one owner per identity. The migration reads the table and primary key name from the configured guard's Eloquent user model (or `provisioning.model`). It supports Laravel's standard bigint keys, UUIDs and ULIDs. If your app generates ULIDs without Laravel's `HasUlids` trait, set `provisioning.user_key_type` to `'ulid'`. Set any custom `provisioning.identity_table` before migrating and keep it stable for rollback. The referenced user table must already exist when this migration runs. Use case-sensitive/binary comparison for issuer/subject; the example uses canonical Cognito issuer and UUID subject. Keep the FK restrictive, retain identity tombstones for deleted accounts and do not recycle identities to another user.

The example explicitly binds a custom resolver that provisions accounts. It requires email because its ordinary users table does. It normalizes stored email to lowercase, uses unique email plus identity constraints, wraps creation in a transaction and reconciles a concurrent uniqueness winner. Existing profile changes preserve the password hash and reset `email_verified_at` unless the current validated boolean is true. Disabled or soft-deleted users fail. It has no `last_login_at` column or write. Hosts with optional-email schemas can replace this resolver.

An existing email collision fails with an account-linking error; a verified email is never sufficient to claim an account. `AccountLinker` is a separate opt-in API. The example's `AuthenticatedAccountLinker` requires the local owner to be authenticated, accepts an identity only from a fresh verified ownership flow, inserts without overwriting a prior subject, and refuses reassignment. It is **never** called by login. A host may instead implement a separately authorized and audited administrative linking workflow. Do not accept an identity or owner ID directly from browser JSON. Supply fresh Cognito ownership proof from a dedicated, session-bound reauthentication/linking flow before calling the linker; no linking endpoint is exposed here.

The example contains no password login, registration or reset routes. Its random unusable local password is created once solely for schema compatibility. In a mixed-auth host, explicitly deny password authentication and password reset for identities linked to Cognito so resets cannot create an unintended second path.

The built-in and example Eloquent resolvers use `RoleRules` and `SpatieRoleAdapter` to persist configured role mappings during sign-in. Missing or unknown claim values remove mapped roles, and separately managed local roles stay under host control. If your app supplies a custom resolver, call `RoleRules::apply($user, $identity)` inside the provisioning transaction. Use a claim that the OAuth app client cannot write. See [optional features](docs/FEATURES.md).

## Optional roles and user sync through .env

### Administrator configuration page and Laravel settings integration

Visit `/cognito/settings` to update the seven connection values, broker mode, localhost HTTP, automatic web protection, public paths/routes, blocked roles, redirects, login-attempt limits and HTTP timeouts. The page links to the existing role mapping, user-sync and AWS credential screen, so administrators can reach these configuration areas from one place. Application bindings, guard selection, route registration, database/queue/cache infrastructure and other advanced options remain in `config/cognito.php` / deployment configuration.

With Spatie's permission tables and Laravel Gate integration enabled, run the package seeder from the host app. It creates the `administrator` role and the `cognito-manage-settings` and `cognito-manage-role-setup` permissions. Enter the intended administrator's existing local account email to assign the role and both permissions to that user. The permissions are assigned directly so that users mapped to `administrator` from a shared Cognito pool do not gain setup access automatically.

```bash
php artisan db:seed --class='RSL\LaravelCognito\Database\Seeders\CognitoSettingsPermissionSeeder'
```

#### First administrator on a fresh install

Use Laravel Cognito v1.0.3 or later. For MusicTeacher or another Docker Compose app with an `app` service, run these commands from the host application's directory. Keep the existing `.env` with its database and Cognito connection settings. If the host uses the package's built-in user resolver, set `COGNITO_AUTO_CREATE_USERS=true` in that file so first sign-in can create a local account. MusicTeacher's custom resolver already handles this.

1. Prepare the application and its database.

   ```bash
   docker compose up -d
   docker compose exec app composer install
   docker compose exec app php artisan config:clear
   docker compose exec app php artisan cognito:setup --roles
   docker compose exec app php artisan migrate
   ```

2. Open `/cognito/login` and sign in with the account that should become the first administrator. This creates its local user record.
3. Run the seeder interactively and enter the **same email you signed in with**.

   ```bash
   docker compose exec app php artisan db:seed \
     --class='RSL\LaravelCognito\Database\Seeders\CognitoSettingsPermissionSeeder'
   ```

4. Open `/cognito/settings`. The selected account now has access to both connection settings and `/cognito/role-setup`.

If you run the seeder before the first sign-in, leaving the prompt blank or passing `--no-interaction` creates only the role and permission records. Run it again interactively after sign-in to grant access and resolve the `403 Forbidden` for that account. The seeder preserves `.env` and makes no Cognito requests. For an installation without Docker, run `composer install` and the same Artisan commands directly. Keep `administrator` in `roles.preserve` if that role should only be managed within this application.

#### Authorization in the host application

This page requires the `cognito-manage-settings` gate by default. In local development, `COGNITO_ALLOW_PUBLIC_SETUP=true` under `APP_ENV=local` allows guests to configure settings before a highest setup role is selected. Signed-in users need the settings gate, or the configured highest setup role when local guest setup is enabled. Define the gate using a **trusted, locally managed administrator flag or permission**. For example, if your application maintains an `is_admin` boolean, add this source to `app/Providers/AppServiceProvider.php` (merge into your existing `boot` method):

```php
use App\Models\User;
use Illuminate\Support\Facades\Gate;

public function boot(): void
{
    Gate::define('cognito-manage-settings', fn (User $user) => (bool) $user->is_admin);
    Gate::define('cognito-manage-role-setup', fn (User $user) => (bool) $user->is_admin);
}
```

Add this source to any Laravel settings menu or Blade page:

```blade
@can('cognito-manage-settings')
    <a href="{{ route(config('cognito.routes.name_prefix').'settings') }}">
        Cognito settings
    </a>
@endcan
```

To serve the same form inside your application's settings URL, register these routes in the host application's `routes/web.php`. The controller enforces the same administrator gate; Laravel's `web` middleware supplies sessions and CSRF protection:

```php
use Illuminate\Support\Facades\Route;
use RSL\LaravelCognito\Http\Controllers\SettingsController;

Route::get('/settings/cognito', [SettingsController::class, 'show'])
    ->name('settings.cognito');
Route::post('/settings/cognito', [SettingsController::class, 'update'])
    ->name('settings.cognito.update');
```

The packaged form submits and redirects to the canonical package routes. Keep `cognito.routes.enabled` enabled. Route names and URLs honor the configured package prefixes. To adapt the form to your application's layout, publish the package views with `php artisan vendor:publish --tag=cognito-views` and edit `resources/views/vendor/cognito/settings.blade.php`. Keep `@csrf`, the secret's blank value, and the administrator gate.

Settings are validated and saved atomically to the consuming application's `.env` (or its configured environment filename), preserving unrelated variables and comments. The file is written with owner-only permissions. Saving clears Laravel's configuration cache; rebuild it through your normal deployment process if needed, and restart long-running application/queue processes. Published PHP configuration must read these environment values rather than hard-code competing values. Hosting-level environment variables can take precedence over `.env` and must be updated separately.

After installation or a package upgrade, successful HTML pages show a configuration notice, and an authorized settings administrator visiting a normal web page is automatically redirected to `/cognito/settings`. Existing connection values prefill the form; saving confirms the installed package version. The notice does not interrupt guest access to the host application's login or alter JSON/API responses. A version-only receipt in `storage/app/cognito/setup.json` tracks confirmation; no connection settings are saved in the database. Keep this receipt on persistent shared storage across application nodes. Existing encrypted `settings.enc` values remain usable until reviewed and saved; saving transfers them to `.env` and removes that legacy file. Role mapping, user-sync settings and AWS keys retain their existing separate storage.

Leave the client secret blank to keep it, enter a new value to replace it, or select removal for a public client. Secrets are never prefilled or flashed after validation errors. The save action does not contact AWS or update its callback/logout allowlists; keep those aligned with the values entered here. Changes affect future requests/sign-ins, and existing authenticated sessions are not revoked. The separate role/sync screen requires its own administrator gate.

### Administrator role setup screen

Run first-time role preparation from the application directory:

```sh
php artisan cognito:setup --roles
php artisan migrate
```

Review the prepared model, configuration and pending migrations before applying them. Existing Spatie role support and published files are preserved. UUID/ULID and custom schemas may need their own migrations. Configure the Cognito connection through the application's environment before signing in to configure role mapping in the browser.

Before a highest role is configured, `/cognito/setup` and `/cognito/role-setup` use the `cognito-manage-role-setup` gate for signed-in users. Define the gate in the host application's `AppServiceProvider::boot` using a trusted local flag or permission, for example:

```php
Gate::define('cognito-manage-role-setup', fn (User $user) => (bool) $user->is_admin);
```

Import `Illuminate\Support\Facades\Gate` and your application's `User` model. Authorized administrators can create local roles, save role mappings and configure sync.

For local development, set `APP_ENV=local` and `COGNITO_ALLOW_PUBLIC_SETUP=true` in the host application's `.env`, then run `php artisan config:clear`. Guests can then use `/cognito/setup` to open connection, role and sync configuration before a highest setup role is selected. Enable this only on a development instance where everyone who can reach it is trusted to change those settings. In this local mode, the **Prepare database** button explains the setup work and lists the pending Cognito and permission migrations before applying them. Have the application user table in place first. Run unrelated migrations through Artisan. Create local roles explicitly in the role setup page or through your application. Package discovery does not create browser credentials. A package update can show a review notice to authorized administrators while preserving saved settings.

The role mapping area starts empty and shows only mappings already saved. Enter a Cognito role value, click **Add role mapping**, and choose one or more existing local roles. Remove any row you no longer need. **Manage roles** lists existing names from the application’s roles table once, including roles for other guards. Roles belonging only to another guard are displayed for reference and can be managed in the host application. You can create local roles such as `administrator` here. Roles available for mapping can also be renamed or deleted from setup. Remove a saved mapping before renaming or deleting its role. Roles with users or permissions are managed in the host application. Enter the exact Cognito role value independently of your local role names. No unused mapping rows are shown. Roles for `cognito.guard` are selectable unless the host application lists them in `roles.preserve` or `COGNITO_PRESERVE_ROLES`. The preservation check is case insensitive. Custom role adapters and Spatie teams require the host application's own role management.

Set **Cognito role attribute at sign-in** to the custom attribute in the verified ID token that contains the role values. Leave the field blank to use the application's configured claim, which defaults to `custom:user_role`. For example, map `instructor` to `teacher` and `administrator` to `administrator`. The built-in resolver saves the resulting Spatie roles in the local database on first sign-in when local account creation is enabled, and refreshes them on later sign-ins. This works with outbound sync disabled.

Choose an existing **Default local role** to assign when the application creates a user through Eloquent without a role, or when Cognito sign-in yields no usable mapping, including when the role claim is missing. An explicit mapping takes priority at Cognito sign-in. If the role you want is missing, create it under **Manage roles** before selecting it. Choose a role with only the permissions appropriate for all unmapped users.

Keep **Highest role for setup access** set to **Use setup permissions** when access is granted by the seeder or your application. To add a role requirement, choose a dedicated local Spatie role that you already hold. Once saved, the selected role is required to view or change setup, including when local guest setup is enabled. In production, the separate `cognito-manage-settings` gate still controls access to connection settings. The highest role is unavailable as a Cognito mapping target or default role. For example, you can use `super admin` as the highest role while keeping `administrator` in your mappings.

Saved mappings take precedence over the environment/config role map. To disable role mapping, clear the mappings and select **No default role**. Changes apply on future sign-ins. Configuration is saved atomically to `storage/app/cognito/role-mapping.json`, including when Laravel configuration is cached. Keep `storage/app/cognito` in shared persistent storage across application nodes and deployments, writable by the web server, with shared file locking. Keep sessions shared across nodes as well. Remove `role-mapping.json` to return to environment/config mappings. Reviewing an update retains the existing mapping until an authorized administrator explicitly saves changes. Web setup uses Laravel's session and CSRF protection; grant the setup gate only to administrators trusted to manage role mapping and AWS sync.

### Cognito sync and AWS credentials in the website setup

The setup screen includes:

- **Cognito sync:** enable/disable outbound sync, AWS region and user pool ID.
- **AWS credentials:** access key and secret key, or the server's existing AWS identity when no keys are saved.
- **Cognito sign-in URLs:** in opted-in local guest setup, edit the callback and sign-out URLs using `localhost` or `127.0.0.1` and the app's actual route paths. HTTP also requires `COGNITO_ALLOW_LOCAL_HTTP=true`. Blank fields restore the configured URLs or, when unset, the URLs derived from `APP_URL`. Saved overrides apply only while local guest setup is enabled. Add the exact URLs to the Cognito app client's allowlists separately.
- **Sync triggers:** send new Laravel registrations and/or profile updates to Cognito.
- **Role sync:** enable outbound role updates and choose a destination custom attribute, defaulting to `custom:user_role`.

Each mapping has a **Sync this role to Cognito** checkbox, checked by default. Clear it to exclude that Cognito role value from outbound sync while keeping the sign-in mapping. Sync leaves existing values outside the checked mappings in place. For roles that must be unique to one application, use a locally managed role or a dedicated application attribute.

Choose the options and click **Save setup and role mapping**. These settings take precedence over the corresponding environment values at runtime, including with Laravel configuration caching enabled. No `.env` edits are needed for these settings. The form explicitly asks **Do you want to sync users with Cognito?** Yes enables your selected future-change triggers; No disables all outbound triggers while retaining their preferences. Existing accounts are not bulk uploaded. The region and pool also determine the issuer used for sign-in, so they must match the application's existing Cognito client/domain. The custom destination attribute must already exist in that pool.

Both AWS keys are encrypted together using Laravel's authenticated application encryption before they are written to the owner-only `storage/app/cognito/role-mapping.json` file. The keys are never prefilled in forms or flashed after validation errors, copied into configuration caches, or included in queued jobs. Keep `APP_KEY` stable and backed up; use Laravel's supported key-rotation process when changing it. Back up the shared settings file securely as well. Failure to decrypt saved keys stops credential loading instead of silently using a different AWS identity.

Leave both key fields blank to retain saved keys. Enter both to replace them. Select **Remove saved keys** to return to the AWS SDK's default credential chain (for example an IAM role); removal does not delete unrelated server AWS configuration. The credentials need permission for the selected Cognito operations. Saving does not contact AWS or verify the keys against a live pool.

Choose **During website requests** for sync without a queue worker or server commands. This mode runs after the local database transaction commits; rolled-back changes are not sent. Requests can take longer. Remote failures retain the local save and produce a redacted warning, without automatic retries. Only IDs and event names are logged; exception details and credentials are omitted. New setups offer request mode by default; existing saved/environment setups retain their background behavior unless you change the mode. Choose **In the background** to use the existing `cognito` queue with a hosting-managed worker and the existing retry policy. The website does not start permanent operating-system processes. Apply the sync audit migration through the normal Artisan migration workflow. Long-running workers/application processes may need a hosting restart after settings/model changes so observers and role-event configuration refresh. The built-in sync authorizer remains scoped to outbound user synchronization; host-provided authorization bindings and explicitly configured administration permissions are retained.

Add these to the connection settings to enable the standard integration without PHP config/provider edits:

```dotenv
COGNITO_ROLE_MAP='{"teacher":"teacher","student":"student"}'
COGNITO_SYNC_ENABLED=true
```

Run `php artisan config:clear`, `php artisan cognito:setup`, then `php artisan migrate` and start the `cognito` queue worker. The explicit setup command adds Spatie's trait to the host model and publishes missing permission files; it does not run migrations by itself. Source changes occur only through explicit Artisan preparation. Only configured mapped roles can be created/assigned. Sync automatically receives scoped create/update authorization and durable redacted audit records; general administration/password/verification/deletion remain denied. AWS IAM credentials/permissions and queue infrastructure are still required for outbound sync. See [environment setup](docs/FEATURES.md#environment-only-role-mapping-and-sync-020-rc6).

Public-page exceptions can also be set with `COGNITO_PUBLIC_PATHS=/,about,legal/*` and `COGNITO_PUBLIC_ROUTES=health,public.*`. Advanced PHP overrides remain supported; no additional environment setting is required for basic login.

## Administration API

Administration is opt-in and lazily constructed. OAuth login never needs IAM credentials. Enable `cognito.admin.enabled`, bind `AdminAuthorization` or set its class in `cognito.admin.authorization`, then resolve `CognitoAdminService`. The default AWS chain supports execution roles, profiles and temporary credentials (`AWS_ACCESS_KEY_ID`, **`AWS_SECRET_ACCESS_KEY`**, `AWS_SESSION_TOKEN`). IAM credentials differ from an OAuth app-client secret. No empty credential array is built.

| API | Semantics |
| --- | --- |
| `get($immutableUsername)` | RemoteUser or null only for AWS UserNotFound; aliases that resolve to a different Username are rejected |
| `byEmail($email)` | Every matching account, across pages; never selects a preferred provider |
| `usernameOrEmail($username, $email)` | Reject ambiguity, username/email collision and different owners |
| `listByEmails($emails)` | Email-keyed lists of all matches |
| `emailVerificationStatus($username)` | true, false or null (missing attribute or no account); outages throw |
| `create($username, $attributes)` | Explicit creation, no existing-account synchronization, messages suppressed |
| `update($username, $attributes)` | Allowed attributes only, resolve immutable remote Username before write |
| `deleteAttributes($username, $names)` | Explicit attribute deletion with a separate allowlist |
| `confirmSignup($username)` | Explicit confirmation, not email verification |
| `setPermanentPassword($username, $password)` | Separate disabled-by-default action; failure propagates |
| `deleteIdentity($username)` | Global shared identity deletion, disabled by default |
| `verifyEmail($username, $expectedSub, $expectedEmail)` | Separate authorized action with fresh identity/email checks and host audit |

All reads and writes call `AdminAuthorization::authorize()`. Environment-enabled sync supplies a scope-limited built-in policy; general administration still requires an explicitly authorized host implementation. Each write additionally requires the matching `admin.features` switch; attribute writes/deletions require their configured allowlists. No attributes are writable by default. Never put another app's authorization claim in the allowlist. Verification flags cannot be set through ordinary create/update APIs. Changed email/phone values are explicitly marked unverified. Manual email verification rechecks immutable subject and current email and calls the host audit hook. A remote change between the read and write is not conditional/atomic in Cognito: hosts must serialize controlled edits and account for external writers.

`RemoteUser` contains immutable username, attribute strings, enabled state and status. `CognitoException::reason` distinguishes `not_found`, `ambiguous_identity`, `identity_collision`, `permission_denied`, `throttled`, `temporary_failure`, `validation_conflict`, disabled features and invalid configuration. Only genuine not-found maps to null. Host authorization failures propagate. No outage is treated as permission to provision. No API infers identity providers from underscores or resets a password during account lookup/linking.

AWS writes and local DB transactions are not atomic. After a remote success/local failure, inspect the remote immutable identity, reconcile the local record/audit and retry only a deliberately chosen idempotent action. `remote_success_audit_failed` means the remote change **already happened**; repair the audit rather than assuming rollback. A timed-out AWS write can also have succeeded: inspect remote state before retrying. Remote email uniqueness across concurrent differently named creates depends on pool alias settings; serialize host provisioning when that business invariant matters.

See `docs/iam-read-only.json` and `docs/iam-write-additions.json`. Substitute the exact partition, region, account ID and pool ID in the resource ARN. Attach only actions needed by enabled features; the write file lists separate statements, not a recommended blanket policy. Removing one app's access must disable the **local account**, never call global identity deletion.

## Example and adoption

See [the standalone example](examples/laravel-app/README.md), [AWS setup](docs/AWS-SETUP.md), [application integration](docs/APPLICATION-INTEGRATION.md), [security scope](SECURITY.md) and [verification evidence](docs/VERIFICATION.md). New optional features, migration request/response formats, Spatie setup and queue workers are documented in [FEATURES.md](docs/FEATURES.md). Run `composer test`, `composer check` and `composer analyse` from the package root. No test contacts the shared pool. CI covers the PHP 8.2 / Laravel 12 minimum and the Laravel 12/13 combinations listed above.

Each developer should [install the local pre-push hook](docs/RELEASING.md#local-protection-for-every-developer) in each clone to prevent accidental direct pushes to `main`. From the repository root, run `chmod +x .githooks/pre-push` and `git config --local core.hooksPath .githooks`, then push changes through feature branches and pull requests.

## Documentation used

Implementation follows the [Laravel 12 release requirements](https://laravel.com/docs/12.x/releases) and [Laravel 13 release requirements](https://laravel.com/docs/13.x/releases), [Laravel session blocking](https://laravel.com/docs/13.x/session#session-blocking), [AWS authorization endpoint](https://docs.aws.amazon.com/cognito/latest/developerguide/authorization-endpoint.html), [AWS token endpoint](https://docs.aws.amazon.com/cognito/latest/developerguide/token-endpoint.html), [AWS SDK credential chain](https://docs.aws.amazon.com/sdk-for-php/v3/developer-guide/guide_credentials_default_chain.html), and [JWT library verification API](https://github.com/googleapis/php-jwt). Exact APIs were also checked against installed dependency source.
