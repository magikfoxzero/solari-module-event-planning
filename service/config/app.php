<?php

return [
    'name' => env('APP_NAME', 'EventPlanningService'),
    'env' => env('APP_ENV', 'production'),
    'debug' => (bool) env('APP_DEBUG', false),
    'url' => env('APP_URL', 'http://localhost'),
    // One knob for every app (core reads the same variable): naive DATETIMEs in the shared
    // database are written by one app and read by another, so all must agree. UTC.
    'timezone' => env('APP_TIMEZONE', 'UTC'),
    'locale' => 'en',
    'key' => env('APP_KEY'),
    'cipher' => 'AES-256-CBC',
    'maintenance' => [
        'driver' => 'file',
    ],
    'allow_test_authentication' => (bool) env('ALLOW_TEST_AUTHENTICATION', false),
];
