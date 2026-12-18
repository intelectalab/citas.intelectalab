<?php

return [

    'headers' => [
        'enabled' => env('SECURITY_HEADERS', true),
        'hsts'    => env('SECURITY_HSTS', env('APP_ENV') === 'production'),
        'hsts_max_age' => (int) env('SECURITY_HSTS_MAX_AGE', 31536000),
        'frame_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('SECURITY_FRAME_ORIGINS', env('FRONTEND_URL', 'http://localhost:3000')))))),
    ],

    'rate' => [
        'account_per_minute' => (int) env('RATE_ACCOUNT_PER_MINUTE', 600),
        'portal_per_minute'  => (int) env('RATE_PORTAL_PER_MINUTE', 240),
        'public_api_ip_per_minute' => (int) env('RATE_PUBLIC_API_IP_PER_MINUTE', 300),
        'forgot_per_hour_email' => (int) env('RATE_FORGOT_PER_HOUR_EMAIL', 5),
    ],

    'antivirus' => [
        'driver'  => env('ANTIVIRUS_DRIVER', 'off'),
        'host'    => env('ANTIVIRUS_HOST', '127.0.0.1'),
        'port'    => (int) env('ANTIVIRUS_PORT', 3310),
        'timeout' => (int) env('ANTIVIRUS_TIMEOUT', 10),
        'block_when_unavailable' => env('ANTIVIRUS_BLOCK_WHEN_UNAVAILABLE', false),
    ],

    'passwords' => [
        'breach_check' => env('PASSWORD_BREACH_CHECK', true),
    ],

    'platform_password' => env('PLATFORM_ADMIN_PASSWORD'),

];
