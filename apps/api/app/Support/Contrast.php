<?php

namespace App\Support;

class Contrast
{
    public const WHITE = '#FFFFFF';

    public const INK = '#0F172A';

    public static function hex(?string $color, string $fallback = '#022340'): string
    {
        $color = trim((string) $color);

        if (preg_match('/^#?([0-9A-Fa-f]{3})$/', $color, $short)) {
            $color = '#' . implode('', array_map(fn ($c) => $c . $c, str_split($short[1])));
        }

        if (preg_match('/^#?([0-9A-Fa-f]{6})$/', $color, $full)) {
            return '#' . strtoupper($full[1]);
        }

        return strtoupper($fallback);
    }

    public static function luminance(string $color): float
    {
        $hex = substr(self::hex($color), 1);
        $channels = array_map(function (string $pair) {
            $c = hexdec($pair) / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, str_split($hex, 2));

        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }

    public static function ratio(string $a, string $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    public static function on(?string $background): string
    {
        $background = self::hex($background);

        return self::ratio($background, self::WHITE) >= self::ratio($background, self::INK) ? self::WHITE : self::INK;
    }

    public static function readable(?string $color, string $against = self::WHITE, float $min = 4.5): string
    {
        $color = self::hex($color);
        $target = self::luminance($against) > 0.5 ? '#000000' : self::WHITE;

        for ($step = 0; $step < 40 && self::ratio($color, $against) < $min; $step++) {
            $color = self::mix($color, $target, 0.06);
        }

        return $color;
    }

    public static function mix(string $color, string $other, float $amount): string
    {
        $a = array_map('hexdec', str_split(substr(self::hex($color), 1), 2));
        $b = array_map('hexdec', str_split(substr(self::hex($other), 1), 2));

        return '#' . implode('', array_map(
            fn ($i) => str_pad(strtoupper(dechex((int) round(max(0, min(255, $a[$i] + ($b[$i] - $a[$i]) * $amount))))), 2, '0', STR_PAD_LEFT),
            [0, 1, 2],
        ));
    }
}
