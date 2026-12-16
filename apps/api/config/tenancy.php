<?php

$frontendHost = parse_url((string) env('FRONTEND_URL', 'http://localhost:3000'), PHP_URL_HOST) ?: 'localhost';

return [

    'root_domain' => strtolower(trim((string) env('TENANT_ROOT_DOMAIN', $frontendHost), ". \t\n\r\0\x0B")),

    'reserved' => array_values(array_filter(array_map('trim', explode(',', (string) env('TENANT_RESERVED_SUBDOMAINS', ''))))),

    'cname_target' => strtolower(trim((string) env('TENANT_DOMAIN_CNAME', ''), '. ')),

    'scheme' => env('TENANT_SITE_SCHEME', str_starts_with((string) env('FRONTEND_URL', ''), 'https://') ? 'https' : 'http'),

    'port' => env('TENANT_SITE_PORT', parse_url((string) env('FRONTEND_URL', ''), PHP_URL_PORT)),

];
