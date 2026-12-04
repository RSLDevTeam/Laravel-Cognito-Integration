# Verification record — updated 3 December 2026

## Code cleanup — 3 December 2026

Removed unused controller parameters, an unused view-loop variable, a redundant query alias, duplicate mapping de-duplication, a one-use migration wrapper and repeated seed prerequisites. Privileged-role checks and redirect validation now share their existing policy implementations. Outbound role sync loads local role assignments once per sync rather than once per mapping. Encrypted website settings use a request/job-scoped snapshot to avoid repeated disk reads/decryption and mixed connection values during a concurrent settings update. Public package APIs, contract-required arguments and Laravel route/event/observer hooks were retained; absence of direct calls does not make these unused.

## Security review — 3 December 2026

Reviewed authentication, token verification/JWKS, redirects, session/recent-authentication checks, role provisioning, installer authority, settings/secret storage, outbound administration/sync, password and migration endpoints, and release workflow inputs. The changes address:

- Role setup requires the host administrator gate by default. Guest setup requires both the local environment and an explicit opt-in. Legacy installer links and session grants have no effect.
- Privileged role grants through environment/configuration mappings: all mapping sources now share case-insensitive built-in protection for `admin`, `super_admin`, `administrator` and configured preserved roles, including when the configured preserve list is empty.
- Blocked-role checks using a custom role claim: checks cover both the standard and configured claims.
- Reuse of recent-authentication proof from a different pool: sensitive password access now also checks the issuer.
- Settings validation/credential handling: shared redirect validation rejects encoded external destinations; client secrets are removed from JSON, form and query input before old input can be flashed; corrupt encrypted settings fail closed.

Regression coverage exercises these boundaries, secret retention/removal, CSRF, administrator access and scope refresh. Before the admin-only setup change, verification passed: 286 PHPUnit tests / 1,286 assertions, 26 release/hook checks, formatting, static analysis, Composer validation and the independent example smoke test. Both `composer audit --locked --format=json` and the example application's locked audit returned empty advisory and abandoned-package lists. A tracked/source-file credential-pattern scan found only the deliberately fake AWS access-key fixture in `tests/SyncSetupTest.php`; this scan does not inspect Git history or prove absence of every secret format.

This is a source/dependency review and local verification, not a live deployment penetration test. AWS IAM, pool schema/app-client write permissions, TLS/proxy settings, session/lock infrastructure, logs and production storage permissions still require deployment verification. Broker compatibility deliberately omits PKCE; direct Cognito mode retains it. Migration signatures remain replayable inside the documented five-minute window. Local sessions are not continuously revalidated against Cognito. Broad public-route exceptions remain an administrative security decision. See [security boundaries](../SECURITY.md) for the operational requirements.


## Environment-driven sync and roles — current local checks

Sixteen new tests cover JSON role-map validation, master/independent environment flags, public-page environment lists, automatic allowlisted role creation and privileged-role denial, inferred-model role events, inbound loop suppression, scoped default authorization with forbidden general actions, scope cleanup, real SDK-mocked profile sync with redacted database auditing, and the explicit setup command/model patch. Installer tests verify preserved custom role APIs, idempotent trait insertion, permission publication into an isolated host, and no automatic migration execution. Configuration caching was also exercised with role-map/sync environment values enabled, then cleared.

## Automatic web protection

Ten additional integration cases cover default protection of named/unnamed web routes, JSON errors, priority before existing auth middleware, public route-name/path exceptions, exact package endpoint exclusions, custom prefixes without blanket bypass, independent API routing, local-auth rejection, opt-out with explicit middleware retained, POST intended-destination preservation, and a full signed login/logout cycle. The independent example smoke check now verifies automatic account redirects and an explicitly public home page with config/routes cached. Password-form authentication/CSRF/recent-auth tests continue passing under automatic protection.

## Automatic bindings

New integration tests exercise default contracts and model inference, full signed login without host bindings, name fallback, disabled/soft-deleted denial before profile updates, explicit/custom binding precedence, non-Eloquent provider rejection, denied administration without a host authorizer, automatic migration discovery through `artisan migrate`, and optional sync using the inferred model. Existing custom example bindings continue to work.

## Minimal configuration cleanup

The published config and base environment template now contain only seven connection settings. Advanced defaults load automatically and existing overrides remain supported. Integration tests verify login from minimal settings and partial nested overrides, including explicitly empty role lists. Example config/route caching and the independent smoke check passed; temporary caches were cleared afterwards.

## Broker compatibility checks

Broker mode now matches WordPress request fields: state is retained, and PKCE challenge/method/verifier are omitted. The inspected RSL broker requires its configured confidential-client secret without PKCE. Direct Cognito mode retains nonce and S256 PKCE. Seven new tests cover rejected-parameter omission, supported forced reauthentication, signed nonce-free callback and exact WordPress token fields/Basic client authentication, wrong/replayed state, strict-mode nonce and configuration changes during an in-flight attempt. Existing strict nonce and PKCE tests remain enabled. Additional tests cover verifier omission/preservation across configuration changes. Local tests do not perform a real broker login.

## Full package integration — local checks

- **225 tests, 757 assertions passed**, no skipped tests, on PHP **8.5.12**, installed Laravel **12.75.0**, PHPUnit **11.5.58**, Spatie Laravel Permission **6.25.0**.
- Real RSA-signed authentication tests cover `/login`, plus-encoded scopes, mandatory state and direct-mode S256 PKCE/nonce, one-time consumption, expiry/replay, signature/issuer/audience/time validation, cached JWKS and rotation, session regeneration and CSRF logout. Missing state fails in both modes; missing nonce fails when requested; token exchange includes `code_verifier` only for PKCE-enabled attempts.
- New integration tests use real SQLite tables, Spatie roles and Laravel hashing: configurable provisioning, stable subject links, email collision rejection, blocked-role case/whitespace/comma semantics, rejection before custom resolver/writes, managed-role removal, privileged-role preservation and transaction rollback.
- Middleware tests distinguish local sessions from Cognito sessions, browser redirects from JSON 401s, and public route exceptions. First-account fallback redirect and a full signed callback are tested.
- Migration tests cover exact raw-body HMAC bytes, stale/future timestamps, uppercase/invalid/missing signatures, tampering, missing secret, rate limiting, password verification, disabled/missing users and allowlisted output without hashes.
- Password tests cover authentication, recent confirmation, forced reauthentication parameters, actual CSRF rejection, confirmation mismatch, rate limiting, stored-subject targeting despite injected browser identity fields, remote policy errors, federated-identity denial, subject changes, explicit legacy ownership denial and authorized linking/creation. Password changes preserve the local hash and never send email verification updates.
- Queue tests cover separate registration/profile/role switches, Spatie role events, inbound loop suppression, after-commit dispatch, no sensitive payload snapshots, subject-based updates, suppressed/unverified account creation, recovery after remote-create/local-link failure, role-only updates, and transient retries versus terminal denials. AWS operations use MockHandler and fake credentials, with no live requests.

| Check | Result |
| --- | --- |
| Full package + example integration PHPUnit suite | Passed: 225 tests / 757 assertions |
| Pint formatting | Passed |
| PHPStan level 5, PHP 8.2 target, package + example | Passed, no baseline/suppressions |
| Root and standalone example Composer validation | Both passed with `--strict` |
| Standalone example smoke test | Passed using its own bootstrap, views, routes, SQLite, resolver and policy |
| Example package discovery / config cache / route cache | Passed; temporary caches cleared afterwards |
| Spatie host installation | Example Composer update installed Spatie 6.25.0 automatically through the package dependency; existing framework lock preserved |
| Composer dependency audit during updates | No known vulnerability advisories |
| Diff whitespace | Passed |

The current feature expansion has not been rerun against the historical PHP 8.2 / Laravel 13 matrix below. CI retains the supported framework/runtime combinations. SQLite and file session/cache locks are exercised locally; MySQL, PostgreSQL, Redis and multi-server deployments need host integration checks. No live Cognito sign-in/logout, IAM change, migration Lambda deployment or production deployment was performed. The neighbouring WordPress plugin source was inspected for migration, provisioning, role blocking, password, sync and update behaviour.

## Remaining deployment setup

Standard Eloquent applications use automatic resolver/policy/model discovery and the identity migration registered with artisan migrate. Review schema/key compatibility before applying it. Custom admission rules can override AccessPolicy. Spatie HasRoles and permission tables are needed only when role mapping is enabled; the explicit cognito:setup command prepares standard models/migrations. Environment-mapped approved roles can be created automatically. Sync needs the audit migration, queue worker and scoped IAM credentials; its built-in authorization policy needs no host binding for standard sync. Merge new configuration instead of overwriting an existing permission setup. Optional features remain off by default.

AWS needs the exact callback/logout URL allowlists, code grant/scopes, a `/login` broker that returns state and authenticates its confidential client, and a signed `auth_time`/fresh prompt flow for sensitive actions. Optional admin/sync/password features need an explicit host AdminAuthorization policy, individual feature/attribute allowlists and a pool-scoped IAM execution role. Migration needs a dedicated secret and separately deployed Lambda using the documented request/response mapping. Enabled sync needs queue tables/infrastructure, shared locks and a running worker. Run live staging checks before rollout. See [FEATURES.md](FEATURES.md) and [AWS-SETUP.md](AWS-SETUP.md).

## Historical compatibility checks (before this feature expansion)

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

Those earlier runs predate this feature expansion and are not evidence for the new optional features on every runtime. The intervening four-parameter broker experiment has now been superseded by mandatory state in broker mode, and nonce/PKCE in direct Cognito mode.

Tests use real ephemeral 2048-bit RSA signatures, an injected fake clock, Laravel HTTP fakes that reject unexpected calls, and AWS MockHandler responses/errors with fake credentials. No test contacts the shared pool. The independent example smoke check uses its own Composer installation/bootstrap, views/routes, isolated SQLite migrations, resolver and access policy.

Earlier coverage included broker URL construction, public/confidential token exchange, original callback URI preservation, malformed/denied/replayed callbacks, pending-attempt expiry, replacement and one-time consumption, signature/claim/algorithm failures, trusted JWKS routing, rotation/cooldown/cache isolation/outages, pre-login policy checks, configured guards, safe intended redirects, session regeneration, real CSRF rejection on POST logout, optional/custom routes, stable identity ownership, account collisions, password-hash preservation, controlled linking, role allowlists, admin feature/authorization guards, error taxonomy, pagination/filter escaping, explicit writes and partial audit failure.

Lock/cache tests use file storage; database tests use SQLite. Redis, database-backed session/cache locks, MySQL, PostgreSQL and multi-node deployments have not been integration-tested here.

## Release automation checks — 2 December 2026

- **13 release-validator tests passed**, using actual isolated Git histories. Cases cover stable/numeric semantic versions, duplicate/older tags, manual main-branch restrictions, main ancestry, annotated tag targets, package identity, tag-derived Composer versions and safe GitHub output writing.
- **actionlint 1.7.12 passed** for the reusable compatibility workflow and new release workflow. The validator binary was downloaded from its official release and SHA-256 checked.
- A real Composer integration check in an isolated temporary clone installed the exact local tag `v0.1.0`. After adding local `v0.1.1`, `composer install` preserved the consuming application's locked `0.1.0`; an explicit update to `^0.1` selected `0.1.1`.
- The local release-preparation command validated a candidate `v0.1.0` against `main` without creating a real project tag. Root Composer validation and diff whitespace checks passed. Authentication code/dependencies were unchanged by this workflow-only update, so its previously passing compatibility suite was not repeated locally.

No real release tag or GitHub release was created as part of these checks, and remote release publication has not been exercised. The manual GitHub release workflow remains the maintainer's entry point for selecting and publishing the first version. Its tests are pinned to the exact validated commit, and it uses the built-in GitHub token rather than a separate personal access token.
