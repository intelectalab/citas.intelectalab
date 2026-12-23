<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

class ChargeLock
{
    public const BUSY = 'Ya hay un cobro en curso. Espera unos segundos y revisa si pasó antes de intentarlo otra vez.';

    private const SECONDS = 120;

    public static function attempt(string $tenantId, string $key, callable $callback): mixed
    {
        $lock = Cache::lock(TenantKeys::for($tenantId, 'cobro', $key), self::SECONDS);

        if (!$lock->get()) {
            return null;
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    public static function run(string $tenantId, string $key, string $field, callable $callback): mixed
    {
        return self::attempt($tenantId, $key, $callback) ?? throw ValidationException::withMessages([$field => self::BUSY]);
    }
}
