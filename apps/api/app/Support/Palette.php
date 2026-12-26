<?php

namespace App\Support;

use App\Models\PlatformSetting;
use Illuminate\Support\Facades\Cache;

class Palette
{
    public const CACHE_KEY = 'platform.palette';

    public const FACTORY = ['dark' => '#031B4E', 'accent' => '#00BDE0'];

    public const FACTORY_SOFT = '#E3F7FC';

    public const BLACK = '#000000';

    public const MIN_TEXT = 4.5;

    public const MIN_APART = 1.6;

    public const COMBOS = [
        ['name' => 'Marino y celeste', 'dark' => '#031B4E', 'accent' => '#00BDE0'],
        ['name' => 'Bosque y lima', 'dark' => '#17402F', 'accent' => '#A8D45A'],
        ['name' => 'Vino y rosa', 'dark' => '#4A1530', 'accent' => '#F27BA5'],
        ['name' => 'Grafito y ámbar', 'dark' => '#26292F', 'accent' => '#FFB627'],
        ['name' => 'Petróleo y coral', 'dark' => '#0F4552', 'accent' => '#FF8A73'],
        ['name' => 'Violeta y lavanda', 'dark' => '#33256B', 'accent' => '#B7A6F2'],
        ['name' => 'Café y arena', 'dark' => '#40291C', 'accent' => '#E0B27A'],
        ['name' => 'Azul rey y blanco hielo', 'dark' => '#173EA5', 'accent' => '#A9DDF7'],
    ];

    public const PATTERN = '/^#(?:[0-9A-Fa-f]{3}|[0-9A-Fa-f]{6})$/';

    public const INVALID = 'Escribe el color como # y seis letras o números, por ejemplo #00BDE0.';

    public static function parse(mixed $color): ?string
    {
        return is_string($color) && preg_match(self::PATTERN, trim($color)) ? Contrast::hex($color) : null;
    }

    public static function pair(mixed $value): ?array
    {
        $dark = is_array($value) ? self::parse($value['dark'] ?? null) : null;
        $accent = is_array($value) ? self::parse($value['accent'] ?? null) : null;

        return $dark && $accent ? ['dark' => $dark, 'accent' => $accent] : null;
    }

    public static function dark(string $color): string
    {
        return Contrast::readable($color, Contrast::WHITE, self::MIN_TEXT);
    }

    public static function adjust(array $pair): array
    {
        $dark = self::dark($pair['dark']);

        return [
            'dark'     => $dark,
            'accent'   => Contrast::hex($pair['accent']),
            'adjusted' => $dark !== Contrast::hex($pair['dark']),
            'similar'  => Contrast::ratio($dark, $pair['accent']) < self::MIN_APART,
        ];
    }

    public static function soft(string $accent): string
    {
        return Contrast::mix($accent, Contrast::WHITE, 0.92);
    }

    public static function on(string $background, ?string $dark = null): string
    {
        foreach (array_filter([$dark, Contrast::WHITE, Contrast::INK]) as $ink) {
            if (Contrast::ratio($background, $ink) >= self::MIN_TEXT) {
                return Contrast::hex($ink);
            }
        }

        return self::BLACK;
    }

    public static function tones(string $dark, string $accent, ?string $soft = null): array
    {
        return [
            'dark'      => $dark,
            'accent'    => $accent,
            'soft'      => $soft ?? self::soft($accent),
            'on_dark'   => self::on($dark),
            'on_accent' => self::on($accent, $dark),
        ];
    }

    public static function stored(): array
    {
        return Cache::rememberForever(self::CACHE_KEY, function () {
            $rows = PlatformSetting::query()->whereIn('key', ['look.colors', 'look.rubros'])->pluck('value', 'key');
            $read = fn (string $key) => is_array($rows[$key] ?? null) ? $rows[$key] : [];

            return ['colors' => $read('look.colors'), 'rubros' => $read('look.rubros')];
        });
    }

    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
        PlatformLook::forget();
    }

    public static function platform(): array
    {
        try {
            $stored = self::stored()['colors'];
        } catch (\Throwable) {
            $stored = [];
        }

        $pair = self::pair($stored);
        $menu = $pair ? self::parse($stored['menu'] ?? null) : null;
        $colors = $pair ?? self::FACTORY;

        return self::tones($colors['dark'], $colors['accent'], $colors === self::FACTORY ? self::FACTORY_SOFT : null)
            + ['menu' => $menu ?? $colors['dark'], 'custom' => $pair !== null, 'legacy' => $menu !== null];
    }

    public static function storePlatform(?array $pair): void
    {
        if ($pair === null) {
            PlatformSetting::query()->where('key', 'look.colors')->delete();
        } else {
            PlatformSetting::updateOrCreate(['key' => 'look.colors'], ['value' => ['dark' => $pair['dark'], 'accent' => $pair['accent']]]);
        }

        self::forget();
    }
}
