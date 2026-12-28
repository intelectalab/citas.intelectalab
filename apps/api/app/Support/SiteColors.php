<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SiteColors
{
    public static function present(): array
    {
        $counts = self::inheriting();

        return [
            'platform' => Palette::platform() + ['original' => Palette::FACTORY],
            'rubros'   => DB::table('business_types')->where('status', 'active')->orderBy('sort_order')->get(['id', 'slug', 'name', 'short_name', 'color'])
                ->mapWithKeys(fn ($type) => [$type->slug => RubroPalette::of($type->slug, $type->color) + [
                    'name'     => $type->short_name ?: $type->name,
                    'original' => self::original($type->slug),
                    'tenants'  => (int) ($counts[$type->id] ?? 0),
                ]])->all(),
            'combos'   => Palette::COMBOS,
        ];
    }

    private static function original(string $slug): ?array
    {
        $row = RubroPalette::TABLE[$slug] ?? null;

        return $row ? ['dark' => $row['dark'], 'accent' => $row['accent']] : null;
    }

    private static function inheriting(): array
    {
        return DB::table('tenants')->where('tenants.is_demo', false)->leftJoin('tenant_settings', 'tenant_settings.tenant_id', '=', 'tenants.id')
            ->whereNotNull('tenants.business_type_id')
            ->whereNull('tenant_settings.brand_color')
            ->whereRaw("(tenant_settings.branding->>'accent') IS NULL")
            ->whereRaw("(tenant_settings.branding->>'menu') IS NULL")
            ->groupBy('tenants.business_type_id')
            ->selectRaw('tenants.business_type_id, count(*) AS total')
            ->pluck('total', 'business_type_id')->all();
    }

    public static function save(Request $request, array $values): array
    {
        $adjusted = [];
        $similar = [];
        $prepare = function (string $key, ?array $pair) use (&$adjusted, &$similar): ?array {
            if ($pair === null) {
                return null;
            }

            $ready = Palette::adjust($pair);
            $ready['adjusted'] && $adjusted[] = $key;
            $ready['similar'] && $similar[] = $key;

            return ['dark' => $ready['dark'], 'accent' => $ready['accent']];
        };
        $short = fn (?array $tones) => $tones ? ['principal' => $tones['dark'], 'botones' => $tones['accent']] : null;

        DB::transaction(function () use ($request, $values, $prepare, $short) {
            if (array_key_exists('platform', $values)) {
                $before = Palette::platform();
                Palette::storePlatform($prepare('platform', $values['platform']));
                self::log($request, 'platform.colors_changed', null, $short($before), $short(Palette::platform()));
            }

            foreach ($values['rubros'] ?? [] as $slug => $pair) {
                $type = DB::table('business_types')->where('slug', $slug)->first(['id', 'slug', 'name', 'color']);
                $before = RubroPalette::of($type->slug, $type->color);
                RubroPalette::store($type->slug, $prepare($type->slug, $pair));
                $after = RubroPalette::of($type->slug, DB::table('business_types')->where('id', $type->id)->value('color'));
                self::log($request, 'business_type.colors_changed', $type, $short($before), $short($after));
            }
        });

        Palette::forget();

        return self::present() + ['adjusted' => $adjusted, 'similar' => $similar];
    }

    private static function log(Request $request, string $action, ?object $type, ?array $before, ?array $after): void
    {
        if ($before !== $after) {
            Audit::log($request, $action, ($type ? ['entity_type' => 'business_type', 'entity_id' => $type->id, 'entity_label' => $type->name] : ['entity_type' => 'platform_setting', 'entity_label' => 'Colores de la plataforma']) + ['before' => $before, 'after' => $after]);
        }
    }
}
