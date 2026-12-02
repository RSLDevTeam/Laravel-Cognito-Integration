<?php

use RSL\LaravelCognito\Auth\SpatieRoleAdapter;

return [
    // Trust configuration, never token-supplied URLs. Commercial and China partitions only.
    'region' => env('COGNITO_REGION'),
    'pool_id' => env('COGNITO_POOL_ID'),
    'domain' => env('COGNITO_DOMAIN'), // Host only; HTTPS is enforced.
    // RSL broker supports state/PKCE/prompt, but rejects nonce/resource/max_age.
    // Set false for a direct Cognito/OIDC endpoint with nonce support.
    'broker_compatibility' => (bool) env('COGNITO_BROKER_COMPATIBILITY', true),
    'client_id' => env('COGNITO_CLIENT_ID'),
    'client_secret' => env('COGNITO_CLIENT_SECRET'), // Null/empty means a public client.
    'callback_uri' => env('COGNITO_CALLBACK_URI'),
    'logout_uri' => env('COGNITO_LOGOUT_URI'), // Must also appear in AWS's allowed sign-out URLs.
    'allow_local_http' => (bool) env('COGNITO_ALLOW_LOCAL_HTTP', false), // localhost/127.0.0.1 only.
    'guard' => env('COGNITO_GUARD', 'web'), // Must be a session guard.
    'routes' => [
        'enabled' => (bool) env('COGNITO_ROUTES_ENABLED', true),
        'prefix' => env('COGNITO_ROUTE_PREFIX', 'cognito'),
        'name_prefix' => env('COGNITO_ROUTE_NAME_PREFIX', 'cognito.'),
    ],
    'fallback' => env('COGNITO_FALLBACK', '/'), // Relative local path only.
    'attempt_limit' => 5,
    'attempt_lifetime' => (int) env('COGNITO_ATTEMPT_LIFETIME', 300),
    'clock_skew' => (int) env('COGNITO_CLOCK_SKEW', 30), // Bounded to 0..120 seconds.
    'connect_timeout' => (int) env('COGNITO_CONNECT_TIMEOUT', 3),
    'request_timeout' => (int) env('COGNITO_REQUEST_TIMEOUT', 10),
    'cache_store' => env('COGNITO_CACHE_STORE', 'file'), // Shared store on multiple servers.
    'cache_prefix' => env('COGNITO_CACHE_PREFIX', 'cognito:jwks:'),
    'jwks_ttl' => (int) env('COGNITO_JWKS_TTL', 3600),
    'jwks_refresh_interval' => (int) env('COGNITO_JWKS_REFRESH_INTERVAL', 30),
    // Bind these contracts in the application's provider, or set implementation class names.
    'user_resolver' => null,
    'first_login_redirect' => env('COGNITO_FIRST_LOGIN_REDIRECT'),
    'public_routes' => [], // Route-name patterns, e.g. health or public.*
    'blocked_roles' => array_values(array_filter(array_map('trim', explode(',', env('COGNITO_BLOCKED_ROLES', ''))), fn ($v) => $v !== '')),
    'provisioning' => [
        'model' => null, // Authenticatable Eloquent model; opt in to EloquentUserResolver.
        'identity_table' => 'cognito_identities',
        'claims' => ['email' => 'email', 'username' => 'cognito:username', 'name' => 'name'],
        'columns' => ['email' => 'email', 'username' => null, 'name' => 'name', 'verified_at' => 'email_verified_at', 'disabled' => null],
    ],
    'roles' => [
        'enabled' => false, 'claim' => 'custom:user_role', 'map' => [],
        'adapter' => SpatieRoleAdapter::class, // RoleAdapter for the host permissions system.
        'preserve' => ['admin', 'super_admin'],
    ],
    'migration' => [
        'enabled' => (bool) env('COGNITO_MIGRATION_ENABLED', false),
        'secret' => env('COGNITO_MIGRATION_SECRET'), // Independent random secret, at least 32 characters.
        'username_column' => null, // Optional local username column; email is always supported.
        'requests_per_minute' => 30,
    ],
    'sync' => [
        'registration' => (bool) env('COGNITO_SYNC_REGISTRATION', false),
        'profile' => (bool) env('COGNITO_SYNC_PROFILE', false),
        'roles' => (bool) env('COGNITO_SYNC_ROLES', false),
        'role_attribute' => 'custom:user_role',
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
        'enabled' => (bool) env('COGNITO_ADMIN_ENABLED', false),
        'authorization' => null, // Host AdminAuthorization implementation; deny if missing.
        'features' => [
            'create' => false, 'update' => false, 'delete_attributes' => false,
            'confirm_signup' => false, 'set_password' => false, 'delete_identity' => false,
            'verify_email' => false,
        ],
        // Empty allowlists deliberately deny attribute changes by default.
        'create_attributes' => [],
        'update_attributes' => [],
        'delete_attributes' => [],
    ],
];
