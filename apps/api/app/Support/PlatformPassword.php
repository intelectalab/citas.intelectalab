<?php

namespace App\Support;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class PlatformPassword
{
    public const SAMPLE_HASH = '$2y$12$asHZEj9ZDLwBioqgkZedseegEV2IcYwqBdkZZpnfEy672NFep.kkq';

    public const ACCOUNTS = ['admin@tusaas.com', 'soporte@tusaas.com'];

    public const MIN_LENGTH = 12;

    public static function pending(): int
    {
        return DB::table('users')
            ->whereNull('tenant_id')
            ->whereIn('email', self::ACCOUNTS)
            ->where('password_hash', self::SAMPLE_HASH)
            ->count();
    }

    public static function problem(string $plain): ?string
    {
        if (mb_strlen($plain) < self::MIN_LENGTH) {
            return 'La contraseña de las cuentas de la plataforma debe tener al menos ' . self::MIN_LENGTH . ' caracteres.';
        }

        if (Hash::check($plain, self::SAMPLE_HASH)) {
            return 'Esa es la contraseña de prueba: elige otra.';
        }

        return null;
    }

    public static function apply(string $plain): int
    {
        if ($problem = self::problem($plain)) {
            throw new RuntimeException($problem);
        }

        return DB::table('users')
            ->whereNull('tenant_id')
            ->whereIn('email', self::ACCOUNTS)
            ->where('password_hash', self::SAMPLE_HASH)
            ->update(['password_hash' => Hash::make($plain), 'updated_at' => now()]);
    }

    public static function ensure(?Command $command, bool $always = false): int
    {
        if (!self::pending()) {
            return 0;
        }

        $plain = (string) config('security.platform_password');

        if ($plain === '' && !$always && !app()->isProduction()) {
            return 0;
        }

        if ($plain === '' && $command && !$command->option('no-interaction')) {
            $plain = (string) $command->secret('Escribe la contraseña nueva de las cuentas de la plataforma (' . implode(' y ', self::ACCOUNTS) . ')');
        }

        if ($plain === '') {
            throw new RuntimeException('Las cuentas de la plataforma siguen con la contraseña de prueba. Pon una propia en PLATFORM_ADMIN_PASSWORD del .env (mínimo ' . self::MIN_LENGTH . ' caracteres) o corre «php artisan plataforma:clave» en una terminal para escribirla.');
        }

        return self::apply($plain);
    }
}
