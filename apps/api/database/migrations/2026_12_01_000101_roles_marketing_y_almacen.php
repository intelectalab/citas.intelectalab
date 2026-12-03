<?php

use App\Models\Tenant;
use App\Support\Access;
use App\Support\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (!Access::ready()) {
            return;
        }

        Rls::bypass(function () {
            foreach (Tenant::query()->pluck('id') as $tenantId) {
                Access::ensureRoles(Tenant::find($tenantId));
            }
        });
    }

    public function down(): void
    {
        Rls::bypass(function () {
            $roles = DB::table('roles')->whereIn('slug', ['marketing', 'warehouse'])->where('is_system', true)
                ->whereNotIn('id', DB::table('user_roles')->select('role_id'))
                ->pluck('id');

            DB::table('role_permissions')->whereIn('role_id', $roles)->delete();
            DB::table('roles')->whereIn('id', $roles)->delete();
        });
    }
};
