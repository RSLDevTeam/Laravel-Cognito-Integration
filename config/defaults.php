<?php

use RSL\LaravelCognito\Auth\SpatieRoleAdapter;
use RSL\LaravelCognito\Exceptions\CognitoException;
use RSL\LaravelCognito\Support\EnvironmentOptions;

$roleMap = EnvironmentOptions::roleMap(env('COGNITO_ROLE_MAP', '{}'));
$rolesEnabled = (bool) env('COGNITO_ROLES_ENABLED', $roleMap !== []);
$syncEnabled = (bool) env('COGNITO_SYNC_ENABLED', false);
$registration = (bool) env('COGNITO_SYNC_REGISTRATION', $syncEnabled);
$profile = (bool) env('COGNITO_SYNC_PROFILE', $syncEnabled);
$roleSync = (bool) env('COGNITO_SYNC_ROLES', $syncEnabled && $rolesEnabled);
$roleAttribute = env('COGNITO_SYNC_ROLE_ATTRIBUTE', 'custom:user_role');
if ($roleSync && (! is_string($roleAttribute) || ! preg_match('/^custom:[A-Za-z0-9_]+$/D', $roleAttribute))) {
    throw new CognitoException('invalid_sync_role_attribute');
}

// Internal defaults; applications publish only config/cognito.php.
// Existing advanced environment overrides remain supported for upgraded applications.
return [
    // WordPress-compatible broker flow: state, no PKCE/nonce/resource/max_age.
    // Set false for direct Cognito/OIDC with nonce and S256 PKCE.
    'broker_compatibility' => (bool) env('COGNITO_BROKER_COMPATIBILITY', true),
    'allow_local_http' => (bool) env('COGNITO_ALLOW_LOCAL_HTTP', false), // localhost/127.0.0.1 only.
    'guard' => env('COGNITO_GUARD', config('auth.defaults.guard', 'web')), // Must be a session guard.
    'routes' => [
        'enabled' => (bool) env('COGNITO_ROUTES_ENABLED', true),
        'prefix' => env('COGNITO_ROUTE_PREFIX', 'cognito'),
        'name_prefix' => env('COGNITO_ROUTE_NAME_PREFIX', 'cognito.'),
    ],
    'setup' => ['public_access' => (bool) env('COGNITO_ALLOW_PUBLIC_SETUP', false)], // Only honored in Laravel's local environment.
    'fallback' => env('COGNITO_FALLBACK', '/'), // Relative local path only.
    'attempt_limit' => (int) env('COGNITO_ATTEMPT_LIMIT', 5),
    'attempt_lifetime' => (int) env('COGNITO_ATTEMPT_LIFETIME', 300),
    'clock_skew' => (int) env('COGNITO_CLOCK_SKEW', 30), // Bounded to 0..120 seconds.
    'connect_timeout' => (int) env('COGNITO_CONNECT_TIMEOUT', 3),
    'request_timeout' => (int) env('COGNITO_REQUEST_TIMEOUT', 10),
    'cache_store' => env('COGNITO_CACHE_STORE', 'file'), // Shared store on multiple servers.
    'cache_prefix' => env('COGNITO_CACHE_PREFIX', 'cognito:jwks:'),
    'jwks_ttl' => (int) env('COGNITO_JWKS_TTL', 3600),
    'jwks_refresh_interval' => (int) env('COGNITO_JWKS_REFRESH_INTERVAL', 30),
    // Optional overrides: defaults are EloquentUserResolver and EloquentAccessPolicy.
    'user_resolver' => null,
    'first_login_redirect' => env('COGNITO_FIRST_LOGIN_REDIRECT'),
    'protect_web_routes' => (bool) env('COGNITO_PROTECT_WEB_ROUTES', false), // Opt in to protecting the entire web group.
    'public_paths' => EnvironmentOptions::strings(env('COGNITO_PUBLIC_PATHS', '')), // URL paths/patterns, e.g. '/', 'about', 'legal/*'.
    'public_routes' => EnvironmentOptions::strings(env('COGNITO_PUBLIC_ROUTES', '')), // Route-name patterns, e.g. health or public.*
    'blocked_roles' => array_values(array_filter(array_map('trim', explode(',', env('COGNITO_BLOCKED_ROLES', ''))), fn ($v) => $v !== '')),
    'provisioning' => [
        'create_users' => (bool) env('COGNITO_AUTO_CREATE_USERS', false),
        'model' => null, // Infer from the configured guard's Eloquent user provider.
        'user_key_type' => null, // Infer from the model, or set bigint, uuid or ulid.
        'load_migrations' => true, // Register with normal artisan migrate; never execute on boot.
        'identity_table' => 'cognito_identities',
        'claims' => ['email' => 'email', 'username' => 'cognito:username', 'name' => 'name'],
        'columns' => ['email' => 'email', 'username' => null, 'name' => 'name', 'verified_at' => 'email_verified_at', 'disabled' => null],
    ],
    'roles' => [
        'enabled' => $rolesEnabled, 'claim' => env('COGNITO_ROLE_CLAIM', 'custom:user_role'), 'map' => $roleMap,
        'create_mapped' => (bool) env('COGNITO_CREATE_MAPPED_ROLES', $roleMap !== []),
        'adapter' => SpatieRoleAdapter::class, // RoleAdapter for the host permissions system.
        'preserve' => EnvironmentOptions::strings(env('COGNITO_PRESERVE_ROLES', 'admin,super_admin')),
    ],
    'migration' => [
        'enabled' => (bool) env('COGNITO_MIGRATION_ENABLED', false),
        'secret' => env('COGNITO_MIGRATION_SECRET'), // Independent random secret, at least 32 characters.
        'username_column' => null, // Optional local username column; email is always supported.
        'requests_per_minute' => 30,
    ],
    'sync' => [
        'registration' => $registration,
        'profile' => $profile,
        'roles' => $roleSync,
        'role_attribute' => $roleAttribute,
        'connection' => env('COGNITO_QUEUE_CONNECTION', 'database'), 'queue' => 'cognito',
    ],
    'password' => [
        'enabled' => (bool) env('COGNITO_PASSWORD_ENABLED', false),
        'recent_seconds' => 300, 'requests_per_minute' => 5,
        'legacy' => false,
        'legacy_authorizer' => null, // LegacyIdentityAuthorizer: audited, fresh ownership proof.
    ],
    'access_policy' => null,
    'admin' => [
        'enabled' => (bool) env('COGNITO_ADMIN_ENABLED', $registration || $profile || $roleSync),
        'authorization' => null, // Host AdminAuthorization implementation; deny if missing.
        'features' => [
            'create' => $registration, 'update' => $registration || $profile || $roleSync, 'delete_attributes' => false,
            'confirm_signup' => false, 'set_password' => false, 'delete_identity' => false,
            'verify_email' => false,
        ],
        // Empty allowlists deliberately deny attribute changes by default.
        'create_attributes' => $registration ? ['email', 'name'] : [],
        'update_attributes' => array_merge(($registration || $profile) ? ['email', 'name'] : [], $roleSync ? [$roleAttribute] : []),
        'delete_attributes' => [],
    ],
];
