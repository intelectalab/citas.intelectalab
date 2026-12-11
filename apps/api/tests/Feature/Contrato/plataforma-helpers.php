<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;

if (!function_exists('ctAdminPlataforma')) {
    function ctAdminPlataforma(string $rol = 'admin'): User
    {
        $usuario = User::forceCreate([
            'id' => (string) Str::uuid(),
            'first_name' => 'Admin', 'last_name' => 'Contrato', 'email' => 'contrato.' . Str::lower(Str::random(6)) . '@plataforma.test',
            'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
        ]);

        if ($rol === 'soporte') {
            DB::table('user_roles')->insert(['tenant_id' => null, 'user_id' => $usuario->id, 'role_id' => DB::table('roles')->where('slug', 'saas_support')->value('id')]);
        }

        return $usuario;
    }

    function ctRutasDelContrato(string $modulo): void
    {
        $doc = Yaml::parseFile(base_path("../../packages/contracts/openapi/panel/{$modulo}.yaml"));
        $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

        foreach (array_keys($doc['paths']) as $ruta) {
            expect($rutas)->toContain($ruta);
        }
    }
}
