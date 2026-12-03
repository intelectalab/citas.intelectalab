<?php

use App\Support\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const OFF = [
        '44444444-4444-4444-4444-444444444444' => ['surveys', 'ai_assistant'],
        '11111111-1111-1111-1111-111111111111' => ['ai_assistant'],
        '22222222-2222-2222-2222-222222222222' => ['ai_assistant'],
    ];

    private const ADDONS = [
        'ai_assistant' => ['code' => 'recepcionista-ia', 'name' => 'Recepcionista con IA por WhatsApp', 'description' => 'Responde por WhatsApp, agenda y reprograma citas sola, con hasta 500 conversaciones al mes. Viene incluida en el plan Empresarial.', 'monthly_price' => 99, 'presentation_order' => 5],
        'surveys'      => ['code' => 'encuestas', 'name' => 'Encuestas y reseñas', 'description' => 'Para el plan Individual: encuesta después de cada cita y reseñas en Google. Desde el plan Esencial ya viene incluida.', 'monthly_price' => 19, 'presentation_order' => 6],
    ];

    public function up(): void
    {
        if (Schema::hasTable('saas_addons')) {
            foreach (self::ADDONS as $module => $addon) {
                DB::table('saas_addons')->insertOrIgnore($addon + ['id' => (string) Str::uuid(), 'module_key' => $module, 'limit_key' => null, 'limit_amount' => 0, 'max_quantity' => 1, 'currency' => 'PEN', 'status' => 'inactive', 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        if (!Schema::hasTable('saas_plans')) {
            return;
        }

        $plans = DB::table('saas_plans')->whereIn('id', array_keys(self::OFF))->get(['id', 'modules'])->keyBy('id');

        if ($plans->isEmpty()) {
            return;
        }

        $this->keepForThoseWhoUseIt($plans);

        foreach ($plans as $plan) {
            $modules = $this->decode($plan->modules);

            foreach ($modules as $group => $keys) {
                $modules[$group] = array_values(array_diff((array) $keys, self::OFF[$plan->id]));

                if ($modules[$group] === []) {
                    unset($modules[$group]);
                }
            }

            DB::table('saas_plans')->where('id', $plan->id)->update(['modules' => json_encode($modules)]);
        }
    }

    private function keepForThoseWhoUseIt($plans): void
    {
        if (!Schema::hasTable('saas_addons') || !Schema::hasTable('tenant_addons') || !Schema::hasTable('subscriptions')) {
            return;
        }

        $addons = DB::table('saas_addons')->whereIn('module_key', array_keys(self::ADDONS))->pluck('id', 'module_key');

        Rls::bypass(function () use ($plans, $addons) {
            $latest = DB::table('subscriptions')->orderByDesc('created_at')->get(['tenant_id', 'plan_id'])->unique('tenant_id');

            foreach ($latest as $subscription) {
                $plan = $plans->get($subscription->plan_id);

                if (!$plan) {
                    continue;
                }

                $had = collect($this->decode($plan->modules))->flatten()->all();

                foreach (self::OFF[$plan->id] as $module) {
                    if (!in_array($module, $had, true) || !isset($addons[$module]) || !$this->uses($subscription->tenant_id, $module)) {
                        continue;
                    }

                    DB::table('tenant_addons')->insertOrIgnore([
                        'id'            => (string) Str::uuid(),
                        'tenant_id'     => $subscription->tenant_id,
                        'addon_id'      => $addons[$module],
                        'quantity'      => 1,
                        'monthly_price' => 0,
                        'status'        => 'active',
                        'since'         => now(),
                        'created_at'    => now(),
                        'updated_at'    => now(),
                    ]);
                }
            }
        });
    }

    private function uses(string $tenantId, string $module): bool
    {
        $rule = $module === 'surveys' ? 'surveys.enabled' : 'assistant.enabled';

        if (Schema::hasTable('tenant_settings') && DB::table('tenant_settings')->where('tenant_id', $tenantId)->whereRaw('(rules->>?) = ?', [$rule, 'true'])->exists()) {
            return true;
        }

        if ($module === 'surveys') {
            return Schema::hasTable('surveys') && DB::table('surveys')->where('tenant_id', $tenantId)->exists();
        }

        return (Schema::hasTable('assistant_logs') && DB::table('assistant_logs')->where('tenant_id', $tenantId)->exists())
            || (Schema::hasTable('tenant_integrations') && DB::table('tenant_integrations')->where('tenant_id', $tenantId)->where('kind', 'ai')->exists());
    }

    private function decode($modules): array
    {
        return is_string($modules) ? (json_decode($modules, true) ?: []) : (array) $modules;
    }

    public function down(): void
    {
        if (Schema::hasTable('saas_plans')) {
            foreach (DB::table('saas_plans')->whereIn('id', array_keys(self::OFF))->get(['id', 'modules']) as $plan) {
                $modules = $this->decode($plan->modules);
                $group = $modules['marketing'] ?? [];
                $all = collect($modules)->flatten()->all();

                foreach (self::OFF[$plan->id] as $key) {
                    if (!in_array($key, $all, true)) {
                        $group[] = $key;
                    }
                }

                $modules['marketing'] = array_values($group);
                DB::table('saas_plans')->where('id', $plan->id)->update(['modules' => json_encode($modules)]);
            }
        }

        if (!Schema::hasTable('saas_addons')) {
            return;
        }

        $ids = DB::table('saas_addons')->whereIn('code', array_column(self::ADDONS, 'code'))->pluck('id');

        if (Schema::hasTable('tenant_addons')) {
            Rls::bypass(fn () => DB::table('tenant_addons')->whereIn('addon_id', $ids)->where('monthly_price', 0)->delete());

            if (Rls::bypass(fn () => DB::table('tenant_addons')->whereIn('addon_id', $ids)->exists())) {
                DB::table('saas_addons')->whereIn('id', $ids)->update(['status' => 'inactive', 'updated_at' => now()]);

                return;
            }
        }

        DB::table('saas_addons')->whereIn('id', $ids)->delete();
    }
};
