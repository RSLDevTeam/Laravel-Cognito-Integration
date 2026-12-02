# Guestlist adoption review and additive migration guide

This package targets Laravel 13 / PHP 8.5 as requested. The supplied source app targets Laravel 12 / PHP 8.2. **Upgrade and test Guestlist separately before adopting this package.** No Guestlist files, production authentication, database or AWS resources were changed. Preserve the app's existing API JWT (`tymon/jwt-auth`) guard, endpoints and tokens; the package owns only the configured session guard.

## Mapping of supplied code

| Existing code | Replacement / host responsibility |
| --- | --- |
| `CognitoController::redirectToCognito` | Package `AuthenticationController::login`, state+nonce+PKCE |
| `handleCallback` and decode-only `decodeJwt` | Package callback and real `IdTokenVerifier`; remove all decode-only authentication |
| GET `/logout`, controller `logout` | CSRF-protected package POST logout + public signed-out page |
| `CognitoController::disabled` / organisation-disabled view | Keep app-owned; replace its GET logout anchor with a POST form |
| `CognitoService::getUser` | Optional admin `get`, accepts immutable remote Cognito Username |
| `getUserByEmail`, `selectPreferredUserByEmail` | `byEmail` returns all pages; ambiguity requires deliberate selection, remove provider-name heuristics |
| `getUserByUsernameOrEmail` | `usernameOrEmail` with collision checks; do not silently claim by email |
| `getEmailVerificationStatus`, `listUsersByEmails` | `emailVerificationStatus`, `listByEmails`; preserve null/false distinction, throw on outages |
| `syncUser`, `setPermanentPassword` | Split deliberate `create`, allowlisted `update`, and explicitly authorized `setPermanentPassword`; existing-account linking never changes passwords |
| `updateUserAttributes`, `deleteUserAttributes`, `confirmUser` | Separate admin `update`, `deleteAttributes`, `confirmSignup` behind feature gates and host permissions |
| `deleteUser` | Global `deleteIdentity` is disabled; never call during local app removal/anonymisation |
| `UserController::createUserAndSyncCognito` | Host provisioning coordinator with explicit remote create vs existing ownership/linking, no transaction-atomicity claim |
| `findExistingCognitoUserForCreate` | Admin collision-safe lookup plus separate, authorized identity-selection/linking decision |
| `createOrUpdateLocalUserFromCognito` | Host `UserResolver` keyed by issuer+sub, not email/display username; ordinary login requires a verified identity |
| `getCognitoUserForUser` | Load stored immutable identity / resolved remote Username; do not interchange a mutable local username |
| `resolveChildLearners`, `buildConsolidatedChildLearners`, `syncParentChildEmails`, `removeParentChildEmail` | Keep parent/child semantics in Guestlist. Avoid writing shared pool attributes during login; explicit admin allowlist and authorization are required for deliberate shared edits |
| `verifyEmail` | Explicit `verifyEmail(remoteUsername, expectedSubject, currentEmail)` with host admin authorization + audit hook |
| `updateLearnerParent`, role/franchise checks | Keep local workflows, middleware and policies; no remote role writebacks/backfills during login |
| `buildChildUsername`, quick-learner/name/password helpers | Keep business logic outside the package; never use a local generated username as proof of remote ownership |
| `config/services.php` Cognito values | New `config/cognito.php`, pool issuer, client-specific callback/logout; standard AWS_SECRET_ACCESS_KEY credential chain |
| `User`, billing, permissions, franchise and anonymisation services | Stay application-owned; retain local audit and deletion restrictions |

## Migration patch to review

1. Back up and inspect the **actual** Guestlist schema/key types. The supplied `users.id` is bigint and uses soft deletes. Publish only `cognito-migrations`; the additive migration creates `cognito_identities` with a restrictive user FK and unique issuer+subject. For MySQL choose a case-sensitive/binary collation for these identity columns. Confirm the index sizes and FK against your DB engine. Do not copy the example's `create_users` migration into Guestlist.
2. Review the generated migration as a separate change. Run it in staging first; production application is a separate authorized deployment step. The package never auto-loads/runs migrations.
3. Build an audited mapping report of existing local accounts to **immutable Cognito sub**, issuer and remote Username. Existing email/username matches are candidates for human review, not proof of ownership. Resolve conflicts, deleted users and duplicate emails explicitly. Do not reset remote passwords or update remote attributes while preparing this map.
4. Backfill identities only after an administrative ownership decision or a fresh authenticated linking flow. Insert new mappings transactionally, preserve uniqueness, never update one account's stored subject to another subject. Keep identity tombstones for deleted accounts so a later login cannot recreate/reclaim them. Do not delete shared identities when a local user is removed.
5. Implement a Guestlist-specific `UserResolver` and `AccessPolicy`, using the example as a boundary reference. Source user records require more fields than the ordinary example: provision only those actually required by the host schema. Set `last_login_at` only if the actual host migration/model supports it. Preserve local password hashes for existing accounts.
6. Decide access policy **before** `Auth::login`: apply disabled/deleted-account and franchise access rules locally. Preserve current `learner_parent`, `franchise_access`, `franchise_writable` and role checks for subsequent requests; route exceptions must reference the new logout/signed-out names. Do not infer privileges from `custom:guestlist_role` or `custom:user_role`. Any role adapter needs a documented allowlist and revocation policy.
7. Replace the old authentication route block in a reviewed patch: GET `/login` can redirect to `cognito.login`; use package GET callback and **POST** logout; keep organisation-disabled routing public/authenticated as your host policy requires. Replace **all** logout anchors (including organisation-disabled) with the published CSRF form. Include the package logout route in access-middleware exceptions so blocked users can sign out.
8. Keep the independent API JWT guard and its routes untouched. Configure this package for `web` (or another explicit session guard), never the API JWT guard. Remove legacy callback token parsing and any raw-token session persistence only after staging verification.
9. Disable local password-login/reset paths for Cognito-only users. Keep role seeding/backfills, unconditional `email_verified=true`, remote password changes, preferred-email heuristics, and global Cognito deletion out of login and local removal. Preserve unrelated application business code.
10. Stage cookie/lock settings, config cache, routes, CSRF, approved hosted login and local policy denials. Rollback can restore the previous application release while retaining the additive identity table; do not drop mappings used by a deployed release. Do not restore the unsafe decode-only authentication as a security rollback strategy.

A database rollback does not undo a Cognito write. Use explicit recovery steps and audit every partial operation; any IAM-backed profile editing/password/global deletion remains a separately enabled host feature. No live Guestlist migration, hosted login, or shared-pool change has been performed here.
