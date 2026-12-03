<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const MODULES = [
        'surveys'      => ['name' => 'Encuestas y reseñas', 'sort_order' => 21],
        'ai_assistant' => ['name' => 'Recepcionista con IA', 'sort_order' => 22],
    ];

    public function up(): void
    {
        if (!Schema::hasTable('saas_modules')) {
            return;
        }

        foreach (self::MODULES as $key => $module) {
            DB::table('saas_modules')->insertOrIgnore(['key' => $key, 'name' => $module['name'], 'is_core' => false, 'sort_order' => $module['sort_order']]);
        }

        if (!Schema::hasTable('saas_plans')) {
            return;
        }

        foreach (DB::table('saas_plans')->get(['id', 'modules']) as $plan) {
            $modules = is_string($plan->modules) ? (json_decode($plan->modules, true) ?: []) : (array) $plan->modules;
            $all = collect($modules)->flatten()->all();
            $group = $modules['marketing'] ?? [];

            foreach (array_keys(self::MODULES) as $key) {
                if (!in_array($key, $all, true)) {
                    $group[] = $key;
                }
            }

            $modules['marketing'] = array_values($group);
            DB::table('saas_plans')->where('id', $plan->id)->update(['modules' => json_encode($modules)]);
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('saas_modules')) {
            return;
        }

        if (Schema::hasTable('saas_plans')) {
            foreach (DB::table('saas_plans')->get(['id', 'modules']) as $plan) {
                $modules = is_string($plan->modules) ? (json_decode($plan->modules, true) ?: []) : (array) $plan->modules;

                foreach ($modules as $group => $keys) {
                    $modules[$group] = array_values(array_diff((array) $keys, array_keys(self::MODULES)));

                    if ($modules[$group] === []) {
                        unset($modules[$group]);
                    }
                }

                DB::table('saas_plans')->where('id', $plan->id)->update(['modules' => json_encode($modules)]);
            }
        }

        DB::table('saas_modules')->whereIn('key', array_keys(self::MODULES))->delete();
    }
};
