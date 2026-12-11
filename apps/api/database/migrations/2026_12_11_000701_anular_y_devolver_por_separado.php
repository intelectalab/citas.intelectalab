<?php

use App\Support\Access;
use App\Support\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const SPLITS = [
        'sales.delete'      => 'sales.refund',
        'commissions.rules' => 'commissions.calculate',
    ];

    private const CASHIER_BEFORE = 'Cobra, devuelve y lleva la caja. Ve la agenda y el stock, y registra clientes nuevos.';

    public function up(): void
    {
        if (!Access::ready()) {
            return;
        }

        Rls::bypass(function () {
            $ids = Access::permissionIds();

            foreach (self::SPLITS as $from => $to) {
                if (!isset($ids[$from], $ids[$to])) {
                    continue;
                }

                $roles = DB::table('role_permissions')->where('permission_id', $ids[$from])->pluck('role_id');
                DB::table('role_permissions')->insertOrIgnore($roles->map(fn ($roleId) => ['role_id' => $roleId, 'permission_id' => $ids[$to]])->all());

                $overrides = DB::table('user_permissions')->where('permission_id', $ids[$from])->get();

                foreach ($overrides as $row) {
                    $exists = DB::table('user_permissions')->where('user_id', $row->user_id)->where('permission_id', $ids[$to])->exists();

                    if (!$exists) {
                        DB::table('user_permissions')->insert([
                            'tenant_id' => $row->tenant_id, 'user_id' => $row->user_id, 'permission_id' => $ids[$to],
                            'granted' => $row->granted, 'created_by' => $row->created_by, 'created_at' => now(),
                        ]);
                    }
                }
            }

            $factory = fn (string $slug) => DB::table('roles')->where('slug', $slug)->where('is_system', true)->whereNotNull('permissions_seeded_at')->pluck('id');

            $managers = $factory('manager');
            DB::table('role_permissions')->insertOrIgnore($managers->flatMap(fn ($roleId) => [
                ['role_id' => $roleId, 'permission_id' => $ids['sales.refund']],
                ['role_id' => $roleId, 'permission_id' => $ids['commissions.calculate']],
            ])->all());

            $cashiers = $factory('cashier');
            DB::table('role_permissions')->whereIn('role_id', $cashiers)->where('permission_id', $ids['sales.delete'])->delete();
            DB::table('roles')->whereIn('id', $cashiers)->update(['description' => Access::FACTORY['cashier']['description']]);
        });
    }

    public function down(): void
    {
        if (!Access::ready()) {
            return;
        }

        Rls::bypass(function () {
            $ids = DB::table('permissions')->whereIn('name', [...array_keys(self::SPLITS), ...array_values(self::SPLITS)])->pluck('id', 'name')->all();

            if (isset($ids['sales.delete'])) {
                $cashiers = DB::table('roles')->where('slug', 'cashier')->where('is_system', true)->whereNotNull('permissions_seeded_at')->pluck('id');
                DB::table('role_permissions')->insertOrIgnore($cashiers->map(fn ($roleId) => ['role_id' => $roleId, 'permission_id' => $ids['sales.delete']])->all());
                DB::table('roles')->whereIn('id', $cashiers)->update(['description' => self::CASHIER_BEFORE]);
            }

            foreach (self::SPLITS as $to) {
                if (isset($ids[$to])) {
                    DB::table('role_permissions')->where('permission_id', $ids[$to])->delete();
                    DB::table('user_permissions')->where('permission_id', $ids[$to])->delete();
                    DB::table('permissions')->where('id', $ids[$to])->delete();
                }
            }
        });
    }
};
