<?php

namespace App\Support;

use App\Models\Tenant;
use Illuminate\Support\Facades\Schema;

class CustomerSources
{
    public const KEY = 'crm.heard_from_options';

    public const FACTORY = ['Instagram', 'Facebook', 'TikTok', 'Google', 'Referido', 'Pasaba por aquí', 'Otro'];

    public static function ready(): bool
    {
        static $ready = null;

        return $ready ??= Schema::hasColumn('customers', 'heard_from');
    }

    public static function options(?Tenant $tenant): array
    {
        if (!$tenant) {
            return self::FACTORY;
        }

        return array_values((array) RuleCatalog::value($tenant, self::KEY));
    }

    public static function clean(?Tenant $tenant, mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value !== '' && self::ready() && in_array($value, self::options($tenant), true) ? $value : null;
    }
}
