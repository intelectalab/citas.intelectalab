<?php

namespace App\Support;

class SafeUrl
{
    public const INTERNAL = 'Esa dirección es de una red interna: usa la dirección pública del sistema que recibirá los avisos.';

    public static function publicHost(string $host): bool
    {
        $host = strtolower(trim($host, " \t\n\r\0\x0B[]."));

        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.internal') || str_ends_with($host, '.local')) {
            return false;
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (self::resolve($host));

        if (!$ips) {
            return true;
        }

        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }

            if (str_starts_with($ip, '100.64.') || str_starts_with($ip, '169.254.') || str_starts_with($ip, '0.') || in_array($ip, ['::1', '::'], true) || preg_match('/^(fc|fd|fe80)/i', $ip)) {
                return false;
            }
        }

        return true;
    }

    private static function resolve(string $host): array
    {
        $ips = gethostbynamel($host) ?: [];

        foreach ((@dns_get_record($host, DNS_AAAA) ?: []) as $record) {
            if (!empty($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        return array_values(array_unique($ips));
    }

    public static function pinned(string $url): array
    {
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');

        if ($host === '' || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) || !app()->isProduction() || !defined('CURLOPT_RESOLVE')) {
            return [];
        }

        $ip = (gethostbynamel($host) ?: [])[0] ?? null;
        $port = $parts['port'] ?? (strtolower($parts['scheme'] ?? '') === 'http' ? 80 : 443);

        return $ip ? ['curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$ip}"]]] : [];
    }

    public static function problem(string $url, bool $requireHttps = true): ?string
    {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');

        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return 'Escribe una dirección completa, que empiece con https://';
        }

        if (!app()->isProduction()) {
            return null;
        }

        if ($requireHttps && $scheme !== 'https') {
            return 'La dirección debe empezar con https:// para que los datos viajen protegidos.';
        }

        return self::publicHost($host) ? null : self::INTERNAL;
    }
}
