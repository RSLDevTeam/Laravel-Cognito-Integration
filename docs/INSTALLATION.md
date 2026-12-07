# Install from the RSL GitHub repository

The Composer package name is **`rsl/laravel-cognito`**. Its repository is [RSLDevTeam/Laravel-Cognito-Integration](https://github.com/RSLDevTeam/Laravel-Cognito-Integration), and the first release is [v0.1.0](https://github.com/RSLDevTeam/Laravel-Cognito-Integration/releases/tag/v0.1.0).

The package is distributed directly through this GitHub repository. It is not registered on Packagist, so running `composer require rsl/laravel-cognito` before configuring the repository can produce **package not found**.

## 1. Configure the repository in the consuming Laravel application

Run these commands from the directory containing **your Laravel application's** `composer.json`:

```sh
composer config repositories.cognito vcs 'git@github.com:RSLDevTeam/Laravel-Cognito-Integration.git'
composer require rsl/laravel-cognito
```

Configure the repository once per consuming application. Composer records the repository entry in that application's `composer.json`; commit it along with the resulting `composer.lock`. The account or SSH/deploy key running Composer must be able to read the GitHub repository, including on CI and deployment machines. Repository declarations inside a dependency are not inherited by the consuming application.

Without an explicit version, Composer chooses the latest stable release compatible with the application's PHP, Laravel and other dependencies, then records a suitable constraint. The package supports Laravel 12 / PHP 8.2 or later and Laravel 13 on its compatible PHP versions (PHP 8.3 or later).

To select a version explicitly, use one of these commands **after configuring the repository**:

```sh
# Exactly the first release.
composer require 'rsl/laravel-cognito:0.1.0'

# Compatible releases in the 0.1.x line.
composer require 'rsl/laravel-cognito:^0.1'
```

Future `composer install` runs use the versions recorded in the application's lockfile. See [upgrading](UPGRADING.md) before moving an existing installation to a newer version.

## 2. Publish configuration and add environment variables

```sh
php artisan vendor:publish --tag=cognito-config
```

Use the package's minimal [.env.example](../.env.example) for the Cognito connection settings used by another Laravel application. After installation, the same file is available at `vendor/rsl/laravel-cognito/.env.example`. For the exact first-release template, see [v0.1.0/.env.example](https://github.com/RSLDevTeam/Laravel-Cognito-Integration/blob/v0.1.0/.env.example).

Add the required placeholder settings to the consuming application's `.env.example`:

```dotenv
COGNITO_REGION=eu-west-2
COGNITO_POOL_ID=eu-west-2_REPLACE
COGNITO_DOMAIN=replace.auth.eu-west-2.amazoncognito.com
COGNITO_CLIENT_ID=REPLACE
COGNITO_CLIENT_SECRET=
```

Put real deployment values in the application's private `.env` or secret configuration. Broker mode uses the confidential client secret, supplied privately. Public clients are supported in direct Cognito mode with PKCE (`broker_compatibility=false`). `COGNITO_DOMAIN` is a hostname only. The callback and sign-out URLs default to `APP_URL` plus the corresponding Cognito route paths. Set `COGNITO_CALLBACK_URI` or `COGNITO_LOGOUT_URI` only for an override. The URLs must exactly match the app client's AWS allowlists. Routes, timeouts, JWKS and disabled optional features have internal defaults. The published config contains only these seven connection settings; add overrides only when needed. Existing advanced environment overrides remain supported, but are not required for installation. Session configuration belongs to the host Laravel application. Keep credentials out of committed `.env.example` files.

The package loads advanced defaults automatically from `vendor/rsl/laravel-cognito/config/defaults.php`. Do not edit that vendor file. To customize an option, add only its key/group to your published `config/cognito.php`; nested defaults are preserved, while explicit lists (including empty lists) replace the default list:

```php
'first_login_redirect' => '/welcome',
'blocked_roles' => ['student', 'parent'],
'roles' => ['preserve' => ['admin']],
```

For local HTTP development only, add `'allow_local_http' => true` and use the host's local session-cookie settings. Default production setup needs no extra Cognito environment flags. Apply `cognito` middleware to the routes you want to protect. To protect the whole `web` group, set `COGNITO_PROTECT_WEB_ROUTES=true` and add any public exceptions through `public_routes` or `public_paths`. No `UserResolver` / `AccessPolicy` bindings are needed for a standard Eloquent user model: the package supplies both and detects the model from Laravel auth configuration. Existing host overrides remain in place.

Run `php artisan migrate` after configuring the Eloquent user model and creating its table. The package registers its identity migration automatically and supports Laravel's standard bigint, UUID and ULID keys, including custom table and primary key names. The built-in resolver requires an existing identity link by default. Set `COGNITO_AUTO_CREATE_USERS=true` if the application should create local accounts on first Cognito sign-in. The default access policy admits active local users. Follow the [application integration guide](APPLICATION-INTEGRATION.md) for custom access rules, UUID/ULID/table schemas, sessions/locks and login/logout UI. Refresh the configuration cache after setting real environment values as described in the README.

## Troubleshoot package not found

First confirm the repository setup command above was run in the **same application** where installation failed. Check that its root `composer.json` contains the `cognito` VCS repository and the correct package name.

Check access to the exact repository:

```sh
git ls-remote git@github.com:RSLDevTeam/Laravel-Cognito-Integration.git
```

If this reports permission denied or repository not found, grant the installing account/deploy key read access and configure its SSH authentication. Composer may also request GitHub API authentication; store those credentials using Composer's authentication facilities or the deployment platform's secrets, rather than putting tokens in repository URLs.

Once repository access works, inspect the releases Composer can see:

```sh
composer show rsl/laravel-cognito --all
```

The output should include `v0.1.0` or a later tagged release. Confirm an old local path repository or another higher-priority repository is not masking the GitHub package. Retry the desired `composer require` command after resolving discovery/access issues. A PHP/Laravel dependency conflict is a separate compatibility issue; review the target version's requirements and the [upgrade guide](UPGRADING.md).

## Spatie permissions and optional integration features

Installing `rsl/laravel-cognito` also installs its required `spatie/laravel-permission` dependency if absent. Existing compatible installations are reused. To list it as a direct application requirement too, run `composer require spatie/laravel-permission` in the main Laravel app. There is no runtime shell command or Composer invocation in an HTTP request.

If Spatie is new to the application, publish its config/migration, review the schema, run the migration through deployment, add `Spatie\Permission\Traits\HasRoles` to the application user model and create the intended roles with the correct guard. Do not republish over an existing setup. Complete instructions, role mapping and all optional features are in [FEATURES.md](FEATURES.md).

## Enable roles and sync without editing PHP configuration

Set `COGNITO_ROLE_MAP` to a JSON allowlist and optionally `COGNITO_SYNC_ENABLED=true`, run `php artisan config:clear`, `php artisan cognito:setup`, and `php artisan migrate`. The setup command prepares Spatie's missing files and model trait explicitly. Start the `cognito` queue worker and supply the deployment's scoped IAM role/credentials. Sync authorization and its audit table are built in; no host AdminAuthorization class is needed for the standard sync flow. See [environment feature setup](FEATURES.md#environment-only-role-mapping-and-sync-020-rc6) for independent switches, custom roles and public pages.

### Automatic configuration prompt

After installation, authorized administrators are prompted on ordinary HTML web pages to review `/cognito/settings`. Define the `cognito-manage-settings` gate using a trusted local administrator permission (see the README). Saving writes the host `.env`, clears cached configuration and confirms this package version. Future upgrades ask for review again. Guest visitors see a configuration notice while host login continues to work. For explicitly opted-in local development only, `COGNITO_ALLOW_PUBLIC_SETUP=true` permits guest settings access under `APP_ENV=local`. Production still requires an authorized administrator. Connection settings are not stored in the database.
