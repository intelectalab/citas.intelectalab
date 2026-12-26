<?php

namespace App\Support;

use App\Models\BusinessType;
use App\Models\PlatformSetting;
use Illuminate\Support\Facades\DB;

class RubroPalette
{
    public const TABLE = [
        'dental'       => ['dark' => '#30266D', 'accent' => '#F9669D', 'soft' => '#FFF3F8', 'original' => '#2A6FB0'],
        'psychology'   => ['dark' => '#30266D', 'accent' => '#96B5D6', 'soft' => '#F3F4FC', 'original' => '#3E7F4F'],
        'aesthetics'   => ['dark' => '#0A3365', 'accent' => '#F46700', 'soft' => '#FDF5E8', 'original' => '#C05785'],
        'barber'       => ['dark' => '#0A3365', 'accent' => '#FFCD37', 'soft' => '#FDF5E8', 'original' => '#7A4B1F'],
        'dog_training' => ['dark' => '#0A3365', 'accent' => '#D99A45', 'soft' => '#FDF5E8', 'original' => '#8A5A2B'],
        'medical'      => ['dark' => '#0A5CF4', 'accent' => '#18D3DB', 'soft' => '#EEF1FE', 'original' => '#2E6E8E'],
        'fitness'      => ['dark' => '#0A5CF4', 'accent' => '#F5E739', 'soft' => '#EEF1FE', 'original' => '#3C7DC4'],
        'podiatry'     => ['dark' => '#11516A', 'accent' => '#1DA8A3', 'soft' => '#EDF6F6', 'original' => '#2F6F8F'],
        'grooming'     => ['dark' => '#11516A', 'accent' => '#2BD4BD', 'soft' => '#EDF6F6', 'original' => '#2E8B74'],
        'vet'          => ['dark' => '#11516A', 'accent' => '#8BC34A', 'soft' => '#EDF6F6', 'original' => '#C27C0E'],
        'physio'       => ['dark' => '#0B3B81', 'accent' => '#2062C5', 'soft' => '#F3F7FF', 'original' => '#5B3FA0'],
        'salon'        => ['dark' => '#3D203F', 'accent' => '#DB479D', 'soft' => '#FBF3F9', 'original' => '#1F7A63'],
        'kids_therapy' => ['dark' => '#3D203F', 'accent' => '#B9A7E0', 'soft' => '#FAF7F8', 'original' => '#C2571A'],
        'nails'        => ['dark' => '#183B70', 'accent' => '#F05C89', 'soft' => '#FFF7F4', 'original' => '#B03A6F'],
        'nutrition'    => ['dark' => '#183B70', 'accent' => '#FC9078', 'soft' => '#FFF7F4', 'original' => '#4E8A2E'],
        'tattoo'       => ['dark' => '#2A2D3A', 'accent' => '#E8645A', 'soft' => '#FAF7F8', 'original' => '#3A3F4B'],
        'generic'      => ['dark' => '#031B4E', 'accent' => '#00BDE0', 'soft' => '#E3F7FC', 'original' => '#3C7DC4'],
    ];

    public const NEUTRAL = 'generic';

    private static function stored(): array
    {
        try {
            return Palette::stored()['rubros'];
        } catch (\Throwable) {
            return [];
        }
    }

    public static function row(?string $slug, ?string $color): ?array
    {
        $color = Palette::parse($color);

        if (!$color) {
            return null;
        }

        if (isset(self::TABLE[$slug]) && self::TABLE[$slug]['accent'] === $color) {
            return self::TABLE[$slug];
        }

        foreach (self::TABLE as $row) {
            if ($row['accent'] === $color) {
                return $row;
            }
        }

        return null;
    }

    public static function of(?string $slug, ?string $color): ?array
    {
        $chosen = $slug ? Palette::pair(self::stored()[$slug] ?? null) : null;

        if ($chosen) {
            return Palette::tones($chosen['dark'], $chosen['accent']) + ['custom' => true];
        }

        if ($slug === self::NEUTRAL && Palette::parse($color) === self::TABLE[self::NEUTRAL]['accent']) {
            return array_diff_key(Palette::platform(), ['menu' => true, 'legacy' => true]) + ['custom' => false];
        }

        if ($row = self::row($slug, $color)) {
            return Palette::tones($row['dark'], $row['accent'], $row['soft']) + ['custom' => $row['accent'] !== (self::TABLE[$slug]['accent'] ?? null)];
        }

        $color = Palette::parse($color);

        return $color ? Palette::tones(Palette::dark($color), $color) + ['custom' => true] : null;
    }

    public static function forType(?BusinessType $type): ?array
    {
        return $type ? self::of($type->slug, $type->color) : null;
    }

    public static function store(string $slug, ?array $pair): void
    {
        $all = self::stored();

        if ($pair === null) {
            unset($all[$slug]);
        } else {
            $all[$slug] = ['dark' => $pair['dark'], 'accent' => $pair['accent']];
        }

        if ($all) {
            PlatformSetting::updateOrCreate(['key' => 'look.rubros'], ['value' => $all]);
        } else {
            PlatformSetting::query()->where('key', 'look.rubros')->delete();
        }

        Palette::forget();
        $color = $pair['accent'] ?? self::TABLE[$slug]['accent'] ?? null;

        if ($color) {
            DB::table('business_types')->where('slug', $slug)->update(['color' => $color, 'updated_at' => now()]);
        }
    }

    public static function colorEdited(BusinessType $type): void
    {
        $all = self::stored();
        $chosen = Palette::pair($all[$type->slug] ?? null);
        $color = Palette::parse($type->color);

        if ($chosen && $color !== $chosen['accent']) {
            if ($color) {
                self::store($type->slug, ['dark' => $chosen['dark'], 'accent' => $color]);
            } else {
                self::store($type->slug, null);
            }
        }
    }
}
