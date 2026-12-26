<?php

use App\Support\Palette;
use App\Support\RubroPalette;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const BEFORE = ['primary' => '#002D5A', 'accent' => '#01C6BC', 'menu' => '#001F3E'];

    private function setting(string $key): ?array
    {
        $value = DB::table('platform_settings')->where('key', $key)->value('value');
        $value = is_string($value) ? json_decode($value, true) : $value;

        return is_array($value) ? $value : null;
    }

    private function put(string $key, array $value): void
    {
        DB::table('platform_settings')->updateOrInsert(['key' => $key], ['value' => json_encode($value, JSON_UNESCAPED_UNICODE)]);
    }

    public function up(): void
    {
        foreach (RubroPalette::TABLE as $slug => $row) {
            DB::table('business_types')->where('slug', $slug)->whereRaw('upper(color) = ?', [$row['original']])->update(['color' => $row['accent']]);
        }

        DB::statement("ALTER TABLE business_types ALTER COLUMN color SET DEFAULT '" . Palette::FACTORY['accent'] . "'");

        $brand = $this->setting('look.brand') ?? [];
        $own = array_filter(array_intersect_key($brand, self::BEFORE), fn ($color, $key) => Palette::parse($color) !== null && Palette::parse($color) !== self::BEFORE[$key], ARRAY_FILTER_USE_BOTH);

        if ($own && !$this->setting('look.colors')) {
            $colors = $own + self::BEFORE;
            $this->put('look.colors', ['dark' => strtoupper($colors['primary']), 'accent' => strtoupper($colors['accent']), 'menu' => strtoupper($colors['menu'])]);
        }

        Palette::forget();
    }

    public function down(): void
    {
        $colors = $this->setting('look.colors');

        if ($colors) {
            $this->put('look.brand', ['primary' => $colors['dark'], 'accent' => $colors['accent'], 'menu' => $colors['menu'] ?? $colors['dark']] + ($this->setting('look.brand') ?? []));
        }

        DB::table('platform_settings')->whereIn('key', ['look.colors', 'look.rubros'])->delete();
        DB::statement("ALTER TABLE business_types ALTER COLUMN color SET DEFAULT '#3C7DC4'");

        foreach (RubroPalette::TABLE as $slug => $row) {
            DB::table('business_types')->where('slug', $slug)->whereRaw('upper(color) = ?', [$row['accent']])->update(['color' => $row['original']]);
        }

        Palette::forget();
    }
};
