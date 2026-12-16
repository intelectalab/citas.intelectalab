<?php

use App\Support\Access;
use App\Support\MarketplaceReader;
use Database\Seeders\EssentialDataSeeder;
use Illuminate\Support\Facades\DB;

it('deja en una instalación nueva los datos que antes traían las migraciones', function () {
    expect(DB::table('permissions')->whereIn('name', Access::all())->count())->toBe(count(Access::all()))
        ->and(DB::table('saas_modules')->where('key', 'blog')->exists())->toBeTrue()
        ->and(DB::table('business_types')->where('slug', 'dog_training')->exists())->toBeTrue()
        ->and(json_decode(DB::table('platform_settings')->where('key', 'support_desk')->value('value'), true))->toBe(['consent_required' => true]);

    foreach (DB::table('saas_plans')->pluck('limits') as $limits) {
        expect(json_decode($limits, true))->toHaveKeys(['sms_month', 'marketplace_photos', 'marketplace_featured']);
    }
});

it('da al rol de solo lectura del marketplace permiso para leer sus tablas', function () {
    $granted = DB::table('information_schema.role_table_grants')
        ->where('grantee', MarketplaceReader::ROLE)->where('privilege_type', 'SELECT')
        ->pluck('table_name')->sort()->values()->all();

    expect($granted)->toBe(collect(MarketplaceReader::TABLES)->sort()->values()->all());
});

it('no duplica nada si los datos esenciales se cargan otra vez', function () {
    $count = fn () => collect(['permissions', 'saas_modules', 'saas_plans', 'saas_addons', 'business_types', 'platform_settings'])
        ->mapWithKeys(fn ($table) => [$table => DB::table($table)->count()])->all();
    $before = $count();

    $this->seed(EssentialDataSeeder::class);

    expect($count())->toBe($before);
});
