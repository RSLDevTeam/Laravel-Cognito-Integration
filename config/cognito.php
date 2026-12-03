<?php

// Publish this file into the consuming Laravel app. Advanced options are optional
// overrides; package defaults are loaded automatically from config/defaults.php.
return [
    'region' => env('COGNITO_REGION'),
    'pool_id' => env('COGNITO_POOL_ID'),
    'domain' => env('COGNITO_DOMAIN'), // Hostname only, without https://.
    'client_id' => env('COGNITO_CLIENT_ID'),
    'client_secret' => env('COGNITO_CLIENT_SECRET'),
    'callback_uri' => env('COGNITO_CALLBACK_URI'),
    'logout_uri' => env('COGNITO_LOGOUT_URI'),
];
