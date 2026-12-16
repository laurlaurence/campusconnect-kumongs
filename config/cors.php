<?php

$frontendUrl = env('FRONTEND_URL');

$allowedOrigins = array_values(array_filter(array_map(
    static fn (string $origin): string => rtrim(trim($origin), '/'),
    array_merge(
        $frontendUrl ? explode(',', $frontendUrl) : [],
        explode(',', (string) env('FRONTEND_URLS', ''))
    )
)));

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Production browsers (Vercel Flutter Web) must send FRONTEND_URL so only
    | the deployed frontend origin is allowed. Local development can leave
    | FRONTEND_URL empty and rely on allowed_origins_patterns below.
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => $allowedOrigins,

    'allowed_origins_patterns' => env('APP_ENV') === 'production'
        ? []
        : ['#^http://localhost(:\d+)?$#', '#^http://127\.0\.0\.1(:\d+)?$#'],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,

];
