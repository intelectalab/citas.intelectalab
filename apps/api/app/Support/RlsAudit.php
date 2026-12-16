<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

final class RlsAudit
{
    public const ACTION = 'platform.rls_bypass';

    public const REQUEST_MINUTES = 60;

    private const SKIP = ['Rls.php', 'RlsAudit.php', 'AllTenants.php'];

    private static array $units = [];

    private static bool $writing = false;

    private static array $leaks = [];

    public static function begin(string $kind, string $place, ?string $tenantId = null): void
    {
        self::$units[] = ['kind' => $kind, 'place' => $place, 'tenant' => $tenantId, 'reason' => null, 'sites' => [], 'count' => 0];
    }

    public static function job(object $job): void
    {
        $payload = method_exists($job, 'payload') ? (array) $job->payload() : [];
        ['tenant' => $tenant, 'bypass' => $bypass] = Rls::current();
        self::begin('job', (string) ($payload['displayName'] ?? class_basename($job)), $bypass ? null : $tenant);

        if ($bypass) {
            self::whole('trabajo en cola sin empresa');
        }
    }

    public static function activated(): void
    {
        if (self::$writing || !self::$units) {
            return;
        }

        $site = self::site();
        $last = array_key_last(self::$units);
        self::$units[$last]['sites'][$site] = (self::$units[$last]['sites'][$site] ?? 0) + 1;
        self::$units[$last]['count']++;
    }

    public static function whole(string $reason): void
    {
        if (self::$units) {
            self::$units[array_key_last(self::$units)]['reason'] = $reason;
        }
    }

    public static function forget(?string $tenantId = null): void
    {
        if (self::$units) {
            $last = array_key_last(self::$units);
            self::$units[$last]['sites'] = [];
            self::$units[$last]['count'] = 0;
            self::$units[$last]['reason'] = null;
            self::$units[$last]['tenant'] = $tenantId;
        }
    }

    public static function finish(mixed $user = null, ?string $ip = null, ?string $agent = null): ?string
    {
        $unit = array_pop(self::$units);

        if (!$unit || ($unit['count'] === 0 && $unit['reason'] === null)) {
            return null;
        }

        ksort($unit['sites']);
        $userId = $user->id ?? null;
        $key = 'rls-audit:' . sha1(implode('|', [$unit['kind'], $unit['place'], $userId, $unit['reason'], implode(',', array_keys($unit['sites']))]));
        $until = $unit['kind'] === 'request' ? now()->addMinutes(self::REQUEST_MINUTES) : Carbon::now('America/Lima')->endOfDay();

        try {
            if (!Cache::add($key, 1, $until)) {
                return null;
            }
        } catch (\Throwable) {
        }

        $platformUser = $user !== null && empty($user->tenant_id);
        self::$writing = true;

        try {
            return PlatformLog::record([
                'tenant_id'     => $unit['tenant'],
                'actor_user_id' => $platformUser ? $userId : null,
                'actor_type'    => $platformUser ? Audit::actorType($user) : 'system',
                'actor_name'    => $platformUser ? Audit::nameOf($user) : null,
                'action'        => self::ACTION,
                'entity_label'  => Str::limit($unit['place'], 190),
                'ip_address'    => $ip,
                'user_agent'    => $agent,
                'after_data'    => array_filter([
                    'tipo'          => ['request' => 'petición', 'command' => 'tarea', 'job' => 'trabajo en cola'][$unit['kind']] ?? $unit['kind'],
                    'lugar'         => $unit['place'],
                    'motivo'        => $unit['reason'],
                    'usuario'       => $user && !$platformUser ? trim(Audit::nameOf($user) . ' (' . $userId . ')') : null,
                    'activaciones'  => $unit['count'] ?: null,
                    'desde'         => array_slice($unit['sites'], 0, 20, true) ?: null,
                ]),
            ]);
        } finally {
            self::$writing = false;
        }
    }

    public static function leak(string $place): void
    {
        self::$leaks[] = $place;
        report(new \RuntimeException("Una ruta de empresa terminó con el acceso a todas las empresas encendido: {$place}"));
    }

    public static function leaks(): array
    {
        return self::$leaks;
    }

    public static function reset(): void
    {
        self::$units = [];
        self::$leaks = [];
        self::$writing = false;
    }

    private static function site(): string
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 16) as $frame) {
            $file = $frame['file'] ?? null;

            if ($file === null || in_array(basename($file), self::SKIP, true) || str_contains($file, DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR)) {
                continue;
            }

            return str_replace('\\', '/', Str::after($file, base_path() . DIRECTORY_SEPARATOR)) . ':' . ($frame['line'] ?? 0);
        }

        return 'desconocido';
    }
}
