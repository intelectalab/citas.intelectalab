<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DemoDataSeeder extends Seeder
{
    public const DEMO_TENANT = 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11';

    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('Los datos de muestra no se cargan en producción.');

            return;
        }

        if (DB::table('tenants')->where('id', self::DEMO_TENANT)->exists()) {
            $this->command?->info('Los datos de muestra base ya estaban: solo se suman los ejemplos nuevos.');
        } else {
            DB::select("select set_config('demo.holidays', ?, false)", [json_encode(\App\Support\Holidays::NATIONAL, JSON_UNESCAPED_UNICODE)]);
            $this->loadDemo();
        }

        $this->call(DemoExtrasSeeder::class);

        foreach (\App\Models\Tenant::all() as $tenant) {
            \App\Support\CustomerStages::refresh($tenant);
        }
    }

    public const CATALOG_MARK = '-- @catalogo-del-rubro';

    private function loadDemo(): void
    {
        $sql = file_get_contents(database_path('seeders/sql/demo.sql'));
        $sql = preg_replace(['/^\s*BEGIN;/', '/COMMIT;\s*$/'], '', $sql);
        $parts = explode(self::CATALOG_MARK, $sql, 2);

        DB::transaction(function () use ($parts) {
            DB::unprepared($parts[0]);

            if (count($parts) === 2) {
                foreach (\App\Models\Tenant::with('businessType')->get() as $tenant) {
                    \App\Support\BusinessTemplates::mergeCatalog($tenant, $tenant->id === self::DEMO_TENANT ? ['CON-01'] : []);
                }

                DB::unprepared($parts[1]);
            }
        });
    }
}
