<?php

return [
    'driver' => env('SESSION_DRIVER', 'file'), 'lifetime' => 120, 'expire_on_close' => false, 'encrypt' => true,
    'files' => storage_path('framework/sessions'), 'connection' => null, 'table' => 'sessions', 'store' => null,
    'lottery' => [2, 100], 'cookie' => 'cognito_example_session', 'path' => '/', 'domain' => null,
    'secure' => (bool) env('SESSION_SECURE_COOKIE', true), 'http_only' => true, 'same_site' => 'lax', 'partitioned' => false,
    // Serialize all session writes, including host routes, to avoid resurrecting consumed attempts.
    'block' => true, 'block_store' => 'file', 'block_lock_seconds' => 120, 'block_wait_seconds' => 10,
];
