<?php

namespace App\Support;

final class TenantKeys
{
    public static function for(string $tenantId, string $name, string|int ...$parts): string
    {
        return implode(':', ['tenant', $tenantId, $name, ...array_map('strval', $parts)]);
    }
}
