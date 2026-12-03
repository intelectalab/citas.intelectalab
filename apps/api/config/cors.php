<?php

$origins = array_values(array_filter(array_map('trim', explode(',', (string) env('CORS_ALLOWED_ORIGINS', env('FRONTEND_URL', 'http://localhost:3000'))))));

if (env('APP_ENV') === 'production') {
    $origins = array_values(array_filter($origins, fn ($origin) => $origin !== '*' && str_starts_with($origin, 'https://')));
}

return [

    'paths' => ['api/*', 'user', 'sanctum/csrf-cookie', 'login', 'logout'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => $origins ?: ['http://localhost:3000'],

    'allowed_origins_patterns' => array_values(array_filter(array_map('trim', explode(',', (string) env('CORS_ALLOWED_PATTERNS', ''))))),

    'allowed_headers' => ['*'],

    'exposed_headers' => ['Content-Disposition', 'X-Rows-Cut', 'X-Request-Id', 'Retry-After'],

    'max_age' => 0,

    'supports_credentials' => true,

];
