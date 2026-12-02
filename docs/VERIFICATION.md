# Verification record — 1 December 2026

## Executed checks

| Check | Actual result |
| --- | --- |
| Package Composer validation | `composer validate --strict` passed |
| Standalone example Composer validation | `composer validate --strict --working-dir=examples/laravel-app` passed |
| Formatting | Laravel Pint 1.32.3, `composer check`, passed |
| Static analysis | PHPStan 2.3.7, level 5, core + example app, `composer analyse`, no errors; no baseline/suppressions |
| Package and example integration suite, PHP 8.5.12 | **138 tests, 360 assertions, passed**, no skipped tests |
| Same complete suite, PHP 8.6.0 | **138 tests, 360 assertions, passed**, no skipped tests |
| Example's independent smoke script, both runtimes | Own Composer installation, bootstrap, routes/views, isolated SQLite migrations, resolver and policy passed |
| Provider auto-discovery | Real example `composer install` / `artisan package:discover` passed |
| Configuration cache | Example `artisan config:cache` and `config:clear` passed |
| Route registration/cache | Four expected Cognito routes; `artisan route:cache` and `route:clear` passed |
| PHP syntax | All project PHP source/config/migration/test files passed `php -l` |
| Dependency security audit | `composer audit --locked --format=json`: no advisories or abandoned packages |

Installed graph: Laravel **13.44.1**, AWS SDK **3.410.0**, JWT **7.2.2**, Orchestra Testbench **11.3.0**, PHPUnit **13.4.8**, Pint **1.32.3**, PHPStan **2.3.7**. Exact transitive versions are recorded in the two Composer lockfiles. Composer used was 2.11.1.

PHP 8.6.0 was downloaded as the official Homebrew bottle, verified against its published SHA-256, and run from temporary storage; the system PHP installation was not replaced. The same locked graph passed on PHP 8.5.12 and 8.6.0. The temporary-runtime suite command was `/private/tmp/cognito-php86/php/8.6.0/bin/php -n vendor/bin/phpunit --no-progress`. CI repeats the declared PHP 8.5/8.6 + Laravel 13 combinations, but the GitHub workflow itself has not been run remotely.

Tests use real ephemeral 2048-bit RSA keys and signatures, an injected fake clock, Laravel HTTP fakes with unexpected requests blocked, and AWS SDK MockHandler results/errors with fake credentials. No test contacts a Cognito pool. The two-process callback-consumption race and two-process first-login SQLite race both ran successfully; they are skipped only on systems without pcntl. SQLite uniqueness/transaction rollback and tombstone/disabled-account tests ran. Lock/cache tests use file storage. Redis, database-backed sessions/cache locks, MySQL, PostgreSQL and a multi-node deployment have not been integration-tested here.

Coverage includes state/nonce/PKCE, public/confidential token exchange, original callback URI preservation, malformed/denied/replayed callbacks, expiry and attempt bounds, multiple tabs, signature/claim/algorithm failures, trusted JWKS routing, rotation/cooldown/cache isolation/outages, pre-login policy checks, guard selection, safe intended redirects, session regeneration, real CSRF rejection on POST logout, remote-logout configuration failure, optional/custom routes, identity ownership and collisions, preservation of existing password hashes, explicit linking, role allowlists, admin gates/authorization, AWS error taxonomy, pagination/filter escaping, explicit writes and partial audit failure.

PHPStan is run in sequential debug mode because its usual worker coordination opens a local listener that is restricted in this environment. Analysis still runs fully and reports no suppressed findings.

## External setup still required

- An existing user-pool region/ID and trusted hosted/custom domain.
- A dedicated app client for each consuming app, its ID and optional secret, authorization-code grant and required scopes/attribute permissions.
- Exact callback/sign-out URL allowlists for local/staging/production, preserving other apps' entries.
- Host-specific resolver/access policy, schema/key-type and identity backfill/linking review; deploy migrations separately.
- Production HTTPS, independent app key/cookies, server-side sessions, shared lock-capable cache and deployment cache refresh.
- Optional administration only: explicit host permissions/auditing, chosen feature switches/attribute allowlists and scoped IAM credentials/role.
- A private Git repository and version tag only when the owner chooses to distribute the package remotely.

**Not performed:** a real hosted Cognito login/logout, any shared AWS change, production deployment, host authentication switch, host migration, password migration, remote package publication or remote CI execution. The example's temporary database checks never touched a host application's database.

## RSL rename verification — 2 December 2026

The package identity is now `rsl/laravel-cognito`, with the `RSL\LaravelCognito` namespace. The root and standalone example Composer lockfiles/autoloaders were regenerated. The complete suite passed again on PHP 8.5.12 and 8.6.0 (138 tests, 360 assertions on each), along with the independent example smoke check, Composer validation, formatting, static analysis, provider discovery and configuration/route caching. Dependency versions were preserved. The application-specific adoption guide was replaced with general Laravel application integration guidance. No hosted authentication or shared AWS resource changes were performed.
