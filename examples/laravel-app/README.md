# Standalone Laravel example

This is an independent minimal Laravel application demonstrating the RSL Cognito integration. Its committed lockfile uses Laravel 12 and PHP 8.2-compatible dependencies; the package also supports Laravel 13 on PHP 8.3 or later. It uses the local package through Composer's path repository and has no frontend build or starter kit. Requires PHP 8.2 or later with OpenSSL, PDO SQLite, mbstring and the standard Laravel extensions, plus Composer.

This bundled example already configures a local path repository. To install a tagged GitHub release into a different Laravel application, follow the [installation guide](../../docs/INSTALLATION.md), including its repository setup and environment-variable steps.

From this directory:

```sh
composer install
cp .env.example .env
php artisan key:generate
```

Set real values for the existing pool/domain and this example's app client in `.env`. The callback and sign-out URLs are derived from `APP_URL`. With the example default, allowlist `http://localhost:8000/cognito/callback` and `http://localhost:8000/cognito/signed-out` in your Cognito app client. Never put real credentials in `.env.example`. Then prepare **only this disposable example's** database:

```sh
touch database/database.sqlite
php artisan migrate
php artisan config:cache
php artisan serve --host=localhost --port=8000
```

Open `http://localhost:8000`. The public home page links to sign-in and `/account`. The example applies `cognito` middleware to the account route and leaves the home page public by default. the account view includes the CSRF logout form. There are no password-login or password-reset routes. The public signed-out page requires an explicit click to sign back in.

For production, use real HTTPS callback/logout URLs, `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`, `COGNITO_ALLOW_LOCAL_HTTP=false`, independent APP_KEY/cookie names and shared sessions/locks across nodes. The sample uses file sessions and cache for a single-node installation; review the main README before scaling.

`AppServiceProvider` binds the Eloquent resolver, local access policy and optional authenticated account linker. Model fields and migrations match each other. The example requires email, blocks disabled/deleted accounts, supports multiple identities per local user and rejects email-based account claiming. Its password hash is generated only on initial creation. The resolver applies configured role mappings during sign-in and stores assignments in Spatie’s `model_has_roles` table.

Integration tests for these exact example adapters/migrations live at the repository root in `tests/ExampleIntegrationTest.php`, alongside package feature tests. Run `composer test` from the root. They use fake HTTP, real RSA signatures and isolated SQLite databases; real hosted login is a separate staging check requiring external configuration. No AWS change is needed to run tests. Run `php tests/smoke.php` from this directory for a separate check using the example’s own Composer installation, bootstrap, views, migrations and adapters.

The example includes Spatie’s `HasRoles` trait and permission migrations. Create local roles and save a mapping in the role setup screen, or configure `COGNITO_ROLE_MAP`. Mappings use the `custom:user_role` ID token claim by default and take effect at the next Cognito sign-in. For role setup in another consuming app, follow [optional feature setup](../../docs/FEATURES.md). Sign-in uses the Cognito domain's `/login` path with state (plus S256 PKCE and nonce in direct Cognito mode).

For environment-enabled roles/sync, use `COGNITO_ROLE_MAP` and `COGNITO_SYNC_ENABLED` with `php artisan cognito:setup` and normal migrations. This explicit command can add Spatie HasRoles to the example user model; review the source change. Standard sync uses the built-in scoped authorizer and audit table; AWS credentials/IAM and a queue worker remain deployment setup. See the environment quickstart in FEATURES.md.
