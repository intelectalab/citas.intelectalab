<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const KEY = 'business_app';

    public function up(): void
    {
        DB::table('saas_modules')->insertOrIgnore([
            'key'         => self::KEY,
            'name'        => 'App de tu negocio',
            'is_core'     => false,
            'sort_order'  => 24,
            'group_key'   => 'marketing',
            'group_title' => 'Marketing',
            'group_sort'  => 7,
            'hint'        => 'Tus clientes instalan tu página en su celular, con tu nombre, tu color y tu ícono',
            'off_effect'  => 'Ya no se ofrecerá instalar la app. Tu página de reservas sigue funcionando.',
        ]);

        $this->plans(fn (array $modules) => in_array(self::KEY, collect($modules)->flatten()->all(), true)
            ? $modules
            : array_merge($modules, ['marketing' => array_values([...($modules['marketing'] ?? []), self::KEY])]));
    }

    public function down(): void
    {
        $this->plans(fn (array $modules) => collect($modules)
            ->map(fn ($keys) => is_array($keys) ? array_values(array_diff($keys, [self::KEY])) : $keys)->all());

        DB::table('saas_modules')->where('key', self::KEY)->delete();
    }

    private function plans(callable $change): void
    {
        foreach (DB::table('saas_plans')->get(['id', 'modules']) as $plan) {
            $modules = json_decode((string) $plan->modules, true) ?: [];
            $next = $change($modules);

            if ($next !== $modules) {
                DB::table('saas_plans')->where('id', $plan->id)->update(['modules' => json_encode($next)]);
            }
        }
    }
};
