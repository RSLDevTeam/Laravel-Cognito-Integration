# Verification record — 2 December 2026

## Compatibility checks actually executed

Minimum requirements are Laravel 12 and PHP 8.2. Laravel 13 support is retained; Laravel 13 itself needs PHP 8.3 or later.

| Laravel | PHP | Harness / runner | Complete package + example integration suite |
| --- | --- | --- | --- |
| 12.75.0 | 8.2.36 | Testbench 10.12.0 / PHPUnit 11.5.58 | **138 tests, 360 assertions, passed** |
| 12.75.0 | 8.5.12 | Testbench 10.12.0 / PHPUnit 11.5.58 | **138 tests, 360 assertions, passed** |
| 13.45.0 | 8.5.12 | Testbench 11.3.0 / PHPUnit 13.4.8 | **138 tests, 360 assertions, passed** |
| 13.45.0 | 8.6.0 | Testbench 11.3.0 / PHPUnit 13.4.8 | **138 tests, 360 assertions, passed** |

No tests were skipped. Actual two-process callback-consumption and first-login SQLite races ran successfully. Other PHP/framework combinations were not executed locally. CI is configured for these four combinations; remote CI results are not claimed here.

The committed root and standalone example lockfiles use Laravel 12.75.0 with PHP 8.2-compatible dependencies. Composer's root platform version is set to PHP 8.2.0 for dependency resolution; native execution was tested on the supported PHP 8.2.36 patch release. Laravel 13 dependencies were resolved and tested in a separate temporary copy after removing that development platform setting, leaving the committed Laravel 12 baseline intact.

Both graphs use AWS SDK **3.411.0**, JWT **7.2.2** and PHPStan **2.3.7**. The Laravel 12 baseline uses Pint **1.30.4**; Laravel 13 checks use Pint **1.32.3**. Composer used was **2.11.1**. Compatible development-tool versions are selected by PHP/framework constraints; runtime security verification and optional administration remain intact.

## Other checks executed

| Check | Actual result |
| --- | --- |
| Root and standalone example `composer validate --strict` | Passed |
| Native PHP 8.2 `composer check-platform-reqs` | Passed, including development dependencies |
| PHP 8.2 source/config/migration/test syntax | 47 files passed native `php -l` |
| Formatting | Pint checks passed on the Laravel 12 and Laravel 13 graphs |
| Static analysis | PHPStan level 5, PHP 8.2 language target, core + example app, no errors and no suppressions/baseline |
| Independent example smoke check | Laravel 12 / PHP 8.2 and Laravel 13 / PHP 8.5 + 8.6 passed |
| Example provider auto-discovery | Real Composer package discovery passed on Laravel 12 and 13 |
| Example configuration caching | Passed on Laravel 12 / PHP 8.2 and Laravel 13 / PHP 8.5 |
| Example route caching | Laravel 12 / PHP 8.2 `route:cache` and `route:clear` passed |
| Baseline dependency audit | `composer audit --locked --format=json`: no advisories or abandoned packages |

The PHP 8.2.36 and PHP 8.6.0 runtimes were downloaded as official Homebrew bottles, SHA-256 verified and run from temporary storage. Their supporting libraries were isolated where required; the system PHP installation was not changed. PHPStan runs sequentially with an explicit 512 MB memory budget because its usual worker coordination needs a restricted local listener and its dependency parsing can exceed PHP's default 128 MB budget.

The only compatibility adjustments in application/test code were using the routed controller's route directly (compatible with Laravel 12's type declarations) and performing test-directory cleanup through a standalone filesystem object after Testbench teardown. No authentication checks were removed or replaced with mocked verification success.

Tests use real ephemeral 2048-bit RSA signatures, an injected fake clock, Laravel HTTP fakes that reject unexpected calls, and AWS MockHandler responses/errors with fake credentials. No test contacts the shared pool. The independent example smoke check uses its own Composer installation/bootstrap, views/routes, isolated SQLite migrations, resolver and access policy.

Coverage includes state/nonce/PKCE, public/confidential token exchange, original callback URI preservation, malformed/denied/replayed callbacks, expiry and attempt bounds, multiple tabs, signature/claim/algorithm failures, trusted JWKS routing, rotation/cooldown/cache isolation/outages, pre-login policy checks, configured guards, safe intended redirects, session regeneration, real CSRF rejection on POST logout, optional/custom routes, stable identity ownership, account collisions, password-hash preservation, controlled linking, role allowlists, admin feature/authorization guards, error taxonomy, pagination/filter escaping, explicit writes and partial audit failure.

Lock/cache tests use file storage; database tests use SQLite. Redis, database-backed session/cache locks, MySQL, PostgreSQL and multi-node deployments have not been integration-tested here.

## External setup still required

- An existing user-pool region/ID and trusted hosted/custom domain.
- A dedicated app client for each consuming app, its ID and optional secret, authorization-code grant and required scopes/attribute permissions.
- Exact callback/sign-out URL allowlists for local/staging/production, preserving other apps' entries.
- Host-specific resolver/access policy, schema/key-type and identity backfill/linking review; deploy migrations separately.
- Production HTTPS, independent app key/cookies, server-side sessions, shared lock-capable cache and deployment cache refresh.
- Optional administration only: explicit host permissions/auditing, chosen feature switches/attribute allowlists and scoped IAM credentials/role.
- A Composer version tag when the owner chooses a versioned release; the source repository is already configured.

**Not performed:** a real hosted Cognito login/logout, any shared AWS change, production deployment, host authentication switch, host migration, password migration, remote Composer registry publication. Remote CI results have not been verified. The example's temporary database checks never touched a host application's database.

## Release automation checks — 2 December 2026

- **13 release-validator tests passed**, using actual isolated Git histories. Cases cover stable/numeric semantic versions, duplicate/older tags, manual main-branch restrictions, main ancestry, annotated tag targets, package identity, tag-derived Composer versions and safe GitHub output writing.
- **actionlint 1.7.12 passed** for the reusable compatibility workflow and new release workflow. The validator binary was downloaded from its official release and SHA-256 checked.
- A real Composer integration check in an isolated temporary clone installed the exact local tag `v0.1.0`. After adding local `v0.1.1`, `composer install` preserved the consuming application's locked `0.1.0`; an explicit update to `^0.1` selected `0.1.1`.
- The local release-preparation command validated a candidate `v0.1.0` against `main` without creating a real project tag. Root Composer validation and diff whitespace checks passed. Authentication code/dependencies were unchanged by this workflow-only update, so its previously passing compatibility suite was not repeated locally.

No real release tag or GitHub release was created as part of these checks, and remote release publication has not been exercised. The manual GitHub release workflow remains the maintainer's entry point for selecting and publishing the first version. Its tests are pinned to the exact validated commit, and it uses the built-in GitHub token rather than a separate personal access token.
