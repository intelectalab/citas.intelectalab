<?php

namespace App\Support;

final class Fonts
{
    public const DEFAULT = 'jakarta';

    public const NAMES = [
        'jakarta'  => 'Plus Jakarta Sans',
        'franklin' => 'Libre Franklin',
        'nunito'   => 'Nunito',
        'lora'     => 'Lora',
        'sistema'  => 'La de cada dispositivo',
    ];

    public const INVALID = 'Elige una letra de la lista.';

    public static function clean(mixed $value): ?string
    {
        return is_string($value) && isset(self::NAMES[$value]) ? $value : null;
    }

    public static function platform(): string
    {
        return self::clean(PlatformLook::font()) ?? self::DEFAULT;
    }

    public static function name(?string $font): string
    {
        return self::NAMES[$font] ?? 'La de la plataforma';
    }
}
