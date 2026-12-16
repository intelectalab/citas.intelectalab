<?php

use App\Support\Rls;
use App\Support\TenantSites;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('tenants', 'subdomain')) {
            Schema::table('tenants', function (Blueprint $table) {
                $table->string('subdomain', 63)->nullable();
                $table->timestampTz('subdomain_changed_at')->nullable();
                $table->unique('subdomain');
            });
        }

        Rls::bypass(function () {
            $taken = DB::table('tenants')->whereNotNull('subdomain')->pluck('subdomain')->flip()->all();

            foreach (DB::table('tenants')->whereNull('subdomain')->orderBy('created_at')->get(['id', 'slug', 'name']) as $tenant) {
                $label = TenantSites::suggest((string) ($tenant->slug ?: $tenant->name), fn (string $candidate) => isset($taken[$candidate]));
                $taken[$label] = true;
                DB::table('tenants')->where('id', $tenant->id)->update(['subdomain' => $label]);
            }
        });

        if (!Schema::hasTable('tenant_domains')) {
            Schema::create('tenant_domains', function (Blueprint $table) {
                $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $table->uuid('tenant_id');
                $table->string('host', 253)->unique();
                $table->string('token', 64);
                $table->boolean('is_primary')->default(false);
                $table->timestampTz('verified_at')->nullable();
                $table->timestampTz('checked_at')->nullable();
                $table->jsonb('check_result')->nullable();
                $table->uuid('created_by')->nullable();
                $table->timestampsTz();
                $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
                $table->index(['tenant_id', 'is_primary']);
            });

            Rls::protect('tenant_domains');
        }

        if (Schema::hasTable('saas_modules')) {
            DB::table('saas_modules')->insertOrIgnore([
                'key' => TenantSites::MODULE, 'name' => 'Dominio propio', 'is_core' => false, 'sort_order' => 24,
                'group_key' => 'platform', 'group_title' => 'Plataforma', 'group_sort' => 9,
                'hint' => 'Tu página de reservas con tu propia dirección, por ejemplo reservas.tuempresa.pe',
                'off_effect' => 'Tu dirección propia deja de abrir tu página de reservas; sigue funcionando tu subdominio.',
            ]);
        }

        if (Schema::hasTable('saas_addons')) {
            DB::table('saas_addons')->insertOrIgnore([
                'code' => 'dominio-propio', 'name' => 'Dominio propio',
                'description' => 'Tu página de reservas en tu propia dirección, con certificado de seguridad incluido.',
                'monthly_price' => 0, 'currency' => 'PEN', 'module_key' => TenantSites::MODULE,
                'limit_key' => null, 'limit_amount' => 0, 'max_quantity' => 1, 'status' => 'inactive', 'presentation_order' => 90,
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('saas_addons')) {
            Rls::bypass(function () {
                $ids = DB::table('saas_addons')->where('code', 'dominio-propio')->pluck('id');
                DB::table('tenant_addons')->whereIn('addon_id', $ids)->delete();
                DB::table('saas_addons')->whereIn('id', $ids)->delete();
            });
        }

        if (Schema::hasTable('saas_plans')) {
            foreach (DB::table('saas_plans')->get(['id', 'modules']) as $plan) {
                $modules = is_string($plan->modules) ? (json_decode($plan->modules, true) ?: []) : (array) $plan->modules;

                foreach ($modules as $group => $keys) {
                    $modules[$group] = array_values(array_diff((array) $keys, [TenantSites::MODULE]));

                    if ($modules[$group] === []) {
                        unset($modules[$group]);
                    }
                }

                DB::table('saas_plans')->where('id', $plan->id)->update(['modules' => json_encode($modules)]);
            }
        }

        if (Schema::hasTable('saas_modules')) {
            DB::table('saas_modules')->where('key', TenantSites::MODULE)->delete();
        }

        Schema::dropIfExists('tenant_domains');

        if (Schema::hasColumn('tenants', 'subdomain')) {
            Schema::table('tenants', function (Blueprint $table) {
                $table->dropUnique(['subdomain']);
                $table->dropColumn(['subdomain', 'subdomain_changed_at']);
            });
        }
    }
};
