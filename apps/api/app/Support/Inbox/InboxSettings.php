<?php

namespace App\Support\Inbox;

use Illuminate\Support\Facades\DB;

class InboxSettings
{
    public const SHARES = ['turns' => 'Repartir por turnos', 'least' => 'A quien tenga menos abiertas', 'none' => 'Dejar sin responsable'];

    public static function get(string $tenantId, string $key, mixed $default = null): mixed
    {
        $rules = json_decode((string) DB::table('tenant_settings')->where('tenant_id', $tenantId)->value('rules'), true) ?: [];

        return $rules[$key] ?? $default;
    }

    public static function put(string $tenantId, array $values): void
    {
        DB::update("UPDATE tenant_settings SET rules = coalesce(rules, '{}'::jsonb) || ?::jsonb WHERE tenant_id = ?", [json_encode($values), $tenantId]);
    }

    public static function share(string $tenantId): string
    {
        $value = self::get($tenantId, 'inbox.share', 'none');

        return isset(self::SHARES[$value]) ? $value : 'none';
    }

    public static function lock(string $name): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', [$name]);
    }
}
