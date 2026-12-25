<?php

/*
|--------------------------------------------------------------------------
| Cross-Origin Resource Sharing
|--------------------------------------------------------------------------
|
| Browsers may call the API only from exact origins listed in
| CORS_ALLOWED_ORIGINS (comma-separated). The framework default of "*" is
| replaced on purpose. Empty means no browser origin is allowed.
|
*/
return [

    'paths' => ['api/*'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('CORS_ALLOWED_ORIGINS', '')),
    ))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['Accept', 'Authorization', 'Content-Type', 'X-Requested-With', 'X-PayFlow-Panel'],

    'exposed_headers' => [],

    'max_age' => 600,

    'supports_credentials' => true,

];
