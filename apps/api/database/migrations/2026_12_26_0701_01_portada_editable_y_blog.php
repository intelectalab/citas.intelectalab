<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const OLD_LANDING = [
        'tag'              => 'Citas, clientes y cobros para negocios con cita',
        'title'            => 'Tu agenda, tus clientes y tu caja en un solo lugar.',
        'description'      => 'Para consultorios, clínicas, salones, barberías, spas y todo negocio que trabaja con cita. Elige tu plan, registra tu negocio y empieza a agendar hoy mismo.',
        'primary_button'   => 'Ver planes',
        'secondary_button' => 'Ya tengo una cuenta',
    ];

    private const OLD_SITE = [
        'rubros_title'  => 'Hecho para tu rubro',
        'rubros_text'   => 'Cada tipo de negocio empieza con sus servicios, sus palabras y sus reglas listas.',
        'pricing_title' => 'Precios claros, sin sorpresas',
        'pricing_text'  => 'Empieza gratis y elige el plan cuando lo necesites. Paga por mes o ahorra pagando el año.',
    ];

    private const OLD_LOGIN = ['background' => 'brand', 'tag' => 'Para negocios con cita'];

    private function forgetOldTexts(string $key, array $old): void
    {
        $value = json_decode((string) DB::table('platform_settings')->where('key', $key)->value('value'), true);

        if (!is_array($value)) {
            return;
        }

        $kept = array_filter($value, fn ($text, $name) => !isset($old[$name]) || $text !== $old[$name], ARRAY_FILTER_USE_BOTH);

        if (count($kept) !== count($value)) {
            DB::table('platform_settings')->where('key', $key)->update(['value' => json_encode($kept, JSON_UNESCAPED_UNICODE)]);
        }
    }

    public function up(): void
    {
        $this->forgetOldTexts('look.landing', self::OLD_LANDING);
        $this->forgetOldTexts('look.login', self::OLD_LOGIN);
        $this->forgetOldTexts('site', self::OLD_SITE);
        Cache::forget('platform.public');

        DB::statement('ALTER TABLE business_types ADD COLUMN IF NOT EXISTS tagline varchar(60)');
        DB::statement('ALTER TABLE business_types ADD COLUMN IF NOT EXISTS own_name varchar(80)');

        DB::statement('ALTER TABLE web_posts ADD COLUMN IF NOT EXISTS revision jsonb');

        if (!Schema::hasTable('site_home_versions')) {
            DB::unprepared(<<<'SQL'
CREATE TABLE site_home_versions (
    id         uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    content    jsonb        NOT NULL,
    note       varchar(120),
    created_by uuid REFERENCES users(id) ON DELETE SET NULL,
    created_at timestamptz  NOT NULL DEFAULT clock_timestamp()
);
CREATE INDEX site_home_versions_recent ON site_home_versions (created_at DESC)
SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('site_home_versions');
        DB::statement('ALTER TABLE web_posts DROP COLUMN IF EXISTS revision');
        DB::statement('ALTER TABLE business_types DROP COLUMN IF EXISTS own_name');
        DB::statement('ALTER TABLE business_types DROP COLUMN IF EXISTS tagline');
        DB::table('platform_settings')->whereIn('key', ['site.home_draft', 'site.blog_ideas'])->delete();
    }
};
