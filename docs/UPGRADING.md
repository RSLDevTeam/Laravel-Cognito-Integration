# Upgrade an existing Laravel application

## Automatic connection setup and .env persistence

After upgrading, administrators authorized by the `cognito-manage-settings` gate are redirected from normal HTML web pages to `/cognito/settings` until they review and save the connection settings for this package version. Other HTML visitors see a setup notice; host login and JSON responses continue normally. `/cognito/setup` leads authorized settings administrators to connection setup first when confirmation is pending. Define this gate using a trusted local administrator permission. If the application has no usable local administrator login, prepare configuration locally using the explicitly opted-in local setup flow before deploying; production setup is never public.

The form now writes the host `.env` atomically and clears Laravel's configuration cache. Ensure the environment file, cache and `storage/app/cognito` are writable by the application. Restart long-running processes after saving and rebuild the configuration cache if required by your deployment. Host configuration must use the corresponding environment variables; deployment-level environment overrides still take precedence. Existing `storage/app/cognito/settings.enc` values prefill the form and remain active until confirmation; a successful save migrates them into `.env` and removes that old file. The new `setup.json` receipt stores only the confirmed package version. Back up private `.env` securely and persist the receipt across deployments. No database settings table or migration is introduced.

Use this guide when the application already has `rsl/laravel-cognito` installed. New installations and package-not-found troubleshooting are covered in the [installation guide](INSTALLATION.md); maintainers creating a new package version should use the [release guide](RELEASING.md).

Version numbers below are examples. The target version must have an actual release tag in the configured private repository before Composer can install it.

## Role setup access

Define the host's `cognito-manage-role-setup` gate using a locally managed permission. Run `php artisan cognito:setup --roles` for missing Spatie support, review the prepared files, then apply migrations through Artisan. The previously bundled role seeder has been removed. Clear and rebuild cached routes during deployment. Existing role mappings and sync settings are retained. Old installer links and session grants have no effect. `COGNITO_ALLOW_PUBLIC_SETUP=true` enables guest role setup only under `APP_ENV=local`.

Role names are eligible for mapping by default. Before upgrading, review existing mappings that target `admin`, `administrator`, or `super_admin`. A mapping previously ignored by the package can now take effect on sign-in. Add any role your application manages locally to `roles.preserve` or `COGNITO_PRESERVE_ROLES`.

## 1. Check the installed version and release changes

From the consuming application's directory:

```sh
composer show rsl/laravel-cognito
```

Check the application's `composer.json` requirement, the target release notes and the [package changelog](../CHANGELOG.md). Confirm that the target supports the application's PHP and Laravel versions. Perform the upgrade in a development branch or staging environment and retain the previous application revision and lockfile for rollback.

### Full integration features (unreleased)

Sign-in now targets `/login` with `client_id`, `response_type`, plus-encoded scopes and `redirect_uri`, followed by state in broker mode. The RSL broker rejects nonce/resource/max_age; release candidate 2 defaults `COGNITO_BROKER_COMPATIBILITY=true`, omitting those parameters while retaining state. Release candidate 3 additionally omits PKCE challenge/method/verifier in broker mode to match the WordPress requests. Configure the confidential broker client secret; the inspected broker requires it when PKCE is absent. For direct Cognito, set it to false to enable PKCE, send/validate nonce and use max_age on forced reauthentication. Brokers must return state; PKCE verifier enforcement applies in direct Cognito mode. In-flight attempts from the older flow expire/fail; restart sign-in after deployment.

`LoginAttempt` contains state/nullable nonce/nullable verifier/expiry/redirect URI; `LoginAttemptStore::consume($session, $state)` and `IdTokenVerifier::verify($token, $nonce)` now require proof arguments. `AuthorizationClient::authorizationUrl($attempt, bool $reauthenticate = false)` supports forced sign-in. Direct callers must update these signatures.

Composer installs Spatie Laravel Permission when absent. Existing Spatie installations are reused if their version satisfies the package constraint. Publish its configuration/tables if missing, review UUID/team settings, add `HasRoles` to the host model and create any missing roles you intend to map. Do not overwrite a host’s existing permission setup. No migration is run automatically.

Merge the new configuration keys from [FEATURES.md](FEATURES.md). `attempt_limit` defaults to five. Optional role mapping, migration, sync and password routes remain disabled. Existing `UserResolver` / `AccessPolicy` bindings continue to work; role blocking is enforced before every resolver. The built-in Eloquent resolver and active-user access policy are now defaults when no host binding exists. The user model is inferred from the configured guard; existing custom bindings continue to win. Clear/rebuild config/routes, restart queue workers and test the host adapters before deployment.

### Minimal configuration cleanup

New installations can publish the connection config and copy the example’s connection settings. Callback and sign-out URLs derive from `APP_URL` unless overridden. Advanced defaults now load internally from `config/defaults.php`; existing published configs and advanced environment overrides continue to work. You may remove default-only entries from your host config, retaining intentional overrides and private secret references. Nested groups can specify just changed keys; explicit lists, including empty lists, replace their defaults. Do not overwrite an existing config or delete private credentials. Rebuild the host config cache after the upgrade. Optional features remain disabled. The package now supplies default resolver/access-policy bindings and infers the host Eloquent user model.

### Automatic default bindings and migration registration

Standard Eloquent applications no longer need AppServiceProvider bindings or `provisioning.model`. Existing custom bindings take precedence, and explicit configured class/model overrides are retained. The built-in resolver now requires an existing identity link. If your app relied on automatic creation for first-time sign-ins, set `COGNITO_AUTO_CREATE_USERS=true` before upgrading and rebuild the config cache. Existing links continue to work. Custom resolvers retain control over account creation. Keep a custom AccessPolicy when the app restricts sign-in beyond active-account status. AdminAuthorization and controlled legacy ownership remain explicit, denied-by-default contracts.

The identity migration is registered with the normal `artisan migrate` command. Existing applied migrations with its original filename are not rerun. On first application it uses the configured user model's table, key name and type. If you already published a copy, review that copy because it overrides the package migration. Changing the user key or identity table on an existing installation requires a separate data migration. No database migration runs on provider boot. Refresh config/routes and normal application workers after deployment.

### Automatic web-route protection

Global web-route protection is now opt-in. **If your application relied on the previous default, explicitly enable protection before deploying this upgrade.** Set `COGNITO_PROTECT_WEB_ROUTES=true` or `'protect_web_routes' => true` in the host's Cognito configuration, or apply explicit `cognito` middleware to the routes that need it. If you previously saved this option in the Cognito settings page, the saved value takes precedence. Rebuild the configuration cache and verify that guests are still denied on protected routes.

When you enable global protection, configure `public_routes` or `public_paths` for any web pages that should remain public. Existing Laravel `auth` routes keep their normal behavior when global protection is off. The package's login and callback routes keep their own safeguards, as do password and administrator routes.

### Environment-driven roles and sync

A nonempty `COGNITO_ROLE_MAP` now enables inbound role mapping and approved-role creation; `COGNITO_SYNC_ENABLED=true` enables registration/profile sync and, with a role map, role sync. Independent existing switches override the master. Run `cognito:setup` explicitly to prepare Spatie's model trait/config/migration, then normal migrations and worker restart. The command can modify the host user model; review and commit those changes. It preserves existing custom role implementations instead of replacing them.

When sync is enabled, its audit migration is registered and a built-in authorizer permits only the sync scope's create/update/read operations. Custom authorization bindings still take precedence. Missing host authorization no longer blocks the standard sync job; it still blocks general administration, passwords, verification and deletion. Keep IAM permissions scoped to the pool and only required actions. Merge/remove stale published defaults only when deliberately adopting environment-derived settings; explicit restrictive host configuration remains authoritative.

## 2. Choose the correct update command

### Existing compatible range, such as ^0.1

An existing `^0.1` requirement permits `0.1.1`, `0.1.2`, and later `0.1.x` releases, but does not permit `0.2.0`. Preview the change, then update:

```sh
composer update rsl/laravel-cognito --with-dependencies --dry-run
composer update rsl/laravel-cognito --with-dependencies
```

Composer chooses the newest compatible release allowed by the existing requirement and the application's other dependencies. Review the changes to both `composer.json` and `composer.lock`.

### Exact version pin, such as 0.1.0

An exact `0.1.0` requirement stays at `0.1.0` even when you run `composer update`. To move to an exact `0.1.1` release, change the requirement explicitly:

```sh
composer require 'rsl/laravel-cognito:0.1.1'
```

Alternatively, opt into compatible patch releases:

```sh
composer require 'rsl/laravel-cognito:^0.1'
```

### New minor or major release outside the current range

Before 1.0, a minor release may contain incompatible changes. Read that release's upgrade notes and deliberately change the requirement; for example, to adopt the `0.2.x` line:

```sh
composer require 'rsl/laravel-cognito:^0.2'
```

Likewise, adopting a future `1.x` line requires an explicit constraint change. Apply any documented application adapter/API changes and test them before deployment.

If resolution fails, inspect the dependency conflict instead of assuming the newer version is compatible. For example:

```sh
composer prohibits rsl/laravel-cognito 0.1.1
```

Use the actual target version in this diagnostic. Any additional application dependency upgrades should be reviewed with the package update.

## 3. Review application-owned integration files

Composer updates the package in `vendor`; previously published configuration, views and migrations remain application-owned files.

- Compare `config/cognito.php` with the target package's `vendor/rsl/laravel-cognito/config/cognito.php`. Merge new settings deliberately and preserve application-specific values, bindings and feature choices. Do not overwrite the existing configuration with `vendor:publish --force` as a routine update step.
- If the application overrides package views under `resources/views/vendor/cognito`, compare its overrides with the target package's views and merge relevant fixes.
- Review any changes to `UserResolver`, `AccessPolicy`, optional linking/admin contracts, middleware and route registration described in the target release. Preserve unrelated API authentication and local authorization policy.
- Run schema migrations only when the target release actually requires them. Review and apply new additive migrations through the host application's normal deployment process; do not republish or rerun the original identity-table migration for every package update. Keep existing issuer/subject ownership mappings intact.

A package update does not require recreating the Cognito pool, user identities or OAuth app client. Change AWS settings only when a release explicitly requires a separately reviewed configuration change.

## 4. Test and refresh caches

Run the consuming application's own test suite, including its resolver and access-policy tests. For an app using Laravel's test command:

```sh
php artisan test
```

Refresh configuration and route state using the application's normal deployment process:

```sh
php artisan config:clear
php artisan config:cache
php artisan route:clear
php artisan view:clear
```

If the application uses route caching, rebuild it with `php artisan route:cache`. Restart or reload long-running application workers according to the host's deployment process so they load the new code and configuration.

In staging, verify sign-in with an approved test account, denied access, intended redirects, identity ownership preservation and CSRF-protected POST logout. Confirm unrelated authentication routes continue to work. A successful Composer dependency installation alone does not verify a real hosted sign-in.

## 5. Commit and deploy the selected version

Commit the application's integration changes, `composer.json` and `composer.lock` together. In deployment, install from the committed lockfile:

```sh
composer install --no-dev --prefer-dist --optimize-autoloader
```

This reproduces the reviewed dependency versions. Use dependency-update commands in the reviewed upgrade branch; use `composer install` for deployment. Each consuming application has its own lockfile and can adopt a new package release on its own schedule.

## Roll back an application update

Restore the previous application revision together with its `composer.json` and `composer.lock`, run `composer install` and rebuild the application's caches. Keep application adapters and package code from the same reviewed revision.

If the upgrade applied database changes, use the release's documented recovery plan and assess schema compatibility separately; changing the Composer version does not undo a migration. Preserve identity mappings and do not delete shared Cognito identities as part of rollback. Local database rollback also cannot undo an AWS write.

## Earlier development installations

For an application that used the package before the RSL package identity was introduced, replace its previous Composer requirement with `rsl/laravel-cognito` and update imports, manually registered providers and configured class names to the `RSL\LaravelCognito` namespace in the same change. No compatibility aliases are supplied for previous vendor namespaces. Keep the existing identity table and mappings; the branding change does not require a new identity migration.

If the application currently uses a local Composer path repository, its development version override and working copy are not a published release. To move to tagged releases, replace that path-repository entry with the private VCS repository from the README, select the desired requirement, and review the resulting lockfile/source reference.

Composer behavior is documented in [version constraints](https://getcomposer.org/doc/articles/versions.md) and [locked installs and updates](https://getcomposer.org/doc/01-basic-usage.md).
