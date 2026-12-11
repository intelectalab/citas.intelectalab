<?php

require_once __DIR__ . '/../SeguridadIngreso/Ayudantes.php';

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company();
    $this->rol = fn (string $slug) => DB::table('roles')->where('tenant_id', $this->co->tenant->id)->where('slug', $slug)->value('id');
});

it('usuarios: la lista, el detalle, crear, cambiar, permisos, seguridad y contraseña siguen el contrato', function () {
    $this->as($this->co->owner);
    $creado = $this->postJson('/api/access/users', [
        'first_name' => 'Rosa', 'last_name' => 'Quispe', 'email' => 'rosa.' . Str::lower(Str::random(5)) . '@equipo.test',
        'role_id' => ($this->rol)('reception'), 'branch_id' => $this->co->branch->id,
    ])->assertCreated()->json();
    $this->assertContrato($creado, 'accesos', 'UserCreated');

    $this->assertContrato($this->putJson("/api/access/users/{$creado['id']}", [
        'first_name' => 'Rosa María', 'last_name' => 'Quispe', 'email' => $creado['email'], 'role_id' => ($this->rol)('reception'), 'branch_id' => $this->co->branch->id,
    ])->assertOk()->json(), 'accesos', 'SavedId');

    $lista = $this->getJson('/api/access/users')->assertOk()->json();
    expect($lista['users'])->toHaveCount(2);
    $this->assertContrato($lista, 'accesos', 'AccessUsers');

    $this->assertContrato($this->getJson("/api/access/users/{$creado['id']}")->assertOk()->json(), 'accesos', 'UserAccessDetail');
    $this->assertContrato($this->getJson("/api/access/users/{$this->co->owner->id}")->assertOk()->json(), 'accesos', 'UserAccessDetail');
    $this->assertContrato($this->putJson("/api/access/users/{$creado['id']}/permissions", ['permission' => 'sales.delete', 'on' => true])->assertOk()->json(), 'accesos', 'UserAccessDetail');
    $this->assertContrato($this->deleteJson("/api/access/users/{$creado['id']}/permissions")->assertOk()->json(), 'accesos', 'UserAccessDetail');
    $this->assertContrato($this->postJson("/api/access/users/{$creado['id']}/security", ['action' => 'require_code'])->assertOk()->json(), 'accesos', 'UserAccessDetail');
    $this->assertContrato($this->postJson("/api/access/users/{$creado['id']}/password")->assertOk()->json(), 'accesos', 'TemporaryPassword');
});

it('roles: la lista, el detalle, crear, cambiar, permisos, alcance, restaurar y eliminar siguen el contrato', function () {
    $this->as($this->co->owner);
    $lista = $this->getJson('/api/access/roles')->assertOk()->json();
    expect($lista['roles'])->not->toBeEmpty();
    $this->assertContrato($lista, 'accesos', 'AccessRoles');

    $creado = $this->postJson('/api/access/roles', ['name' => 'Recepción de tarde', 'copy_from' => ($this->rol)('reception')])->assertCreated()->json();
    $this->assertContrato($creado, 'accesos', 'SavedId');
    $this->assertContrato($this->putJson("/api/access/roles/{$creado['id']}", ['name' => 'Recepción tarde', 'description' => 'De 2 a 9'])->assertOk()->json(), 'accesos', 'SavedId');

    $this->staff($this->co, 'cashier');
    foreach (['owner', 'cashier', 'professional'] as $slug) {
        $this->assertContrato($this->getJson('/api/access/roles/' . ($this->rol)($slug))->assertOk()->json(), 'accesos', 'RoleAccessDetail');
    }
    $this->assertContrato($this->putJson("/api/access/roles/{$creado['id']}/permissions", ['permission' => 'sales.delete', 'on' => true])->assertOk()->json(), 'accesos', 'RoleAccessDetail');
    $alcance = $this->putJson("/api/access/roles/{$creado['id']}/scope", ['scope' => 'branch'])->assertOk()->json();
    $this->assertContrato($alcance, 'accesos', 'RoleScopeSaved');

    DB::table('role_permissions')->insert(['role_id' => ($this->rol)('cashier'), 'permission_id' => \App\Support\Access::permissionIds()['sales.approve']]);
    $this->assertContrato($this->postJson('/api/access/roles/' . ($this->rol)('cashier') . '/restore')->assertOk()->json(), 'accesos', 'RoleAccessDetail');

    $this->assertContrato($this->deleteJson("/api/access/roles/{$creado['id']}")->assertOk()->json(), 'accesos', 'RoleDeleted');
});

it('entrar, elegir empresa, pedir y comprobar el código siguen el contrato', function () {
    $otra = $this->company(['email' => $this->co->owner->email]);
    $varias = segEntrar($this->co->owner->email)->assertOk()->json();
    expect($varias['requires_tenant_selection'])->toBeTrue();
    $this->assertContrato($varias, 'accesos', 'LoginResult');
    foreach ($varias['accounts'] as $cuenta) {
        $this->assertContrato($cuenta, 'accesos', 'LoginAccount');
    }

    $sesion = segEntrar($this->co->owner->email, extra: ['account_id' => $otra->owner->id])->assertOk()->json();
    expect($sesion['access_token'])->toBeString();
    $this->assertContrato($sesion, 'accesos', 'LoginResult');
    $this->assertContrato($sesion['user'], 'accesos', 'SessionUser');

    segCorreoListo();
    $co = $this->company(['rules' => ['security.mfa_admin' => true]]);
    $reto = segEntrar($co->owner->email)->assertOk()->json();
    expect($reto['requires_code'])->toBeTrue();
    $this->assertContrato($reto, 'accesos', 'LoginResult');

    $this->travel(2)->minutes();
    $this->assertContrato($this->postJson('/api/login/resend', ['challenge' => $reto['challenge']])->assertOk()->json(), 'accesos', 'Message');
    $dentro = $this->postJson('/api/login/verify', ['challenge' => $reto['challenge'], 'code' => segCodigo(), 'trust' => true])->assertOk()->json();
    expect($dentro['device_token'])->toBeString();
    $this->assertContrato($dentro, 'accesos', 'LoginResult');
    $this->assertContrato($dentro['user'], 'accesos', 'SessionUser');

    $equipos = segCon($dentro['access_token'], 'GET', '/api/account/devices')->assertOk()->json();
    expect($equipos['devices'])->toHaveCount(1);
    $this->assertContrato($equipos, 'accesos', 'AccountDevices');
    $this->assertContrato(segCon($dentro['access_token'], 'DELETE', "/api/account/devices/{$equipos['devices'][0]['id']}")->assertOk()->json(), 'accesos', 'Message');
});

it('mi cuenta, cambiar mi contraseña y los avisos siguen el contrato', function () {
    $recepcion = $this->staff($this->co, 'reception');
    $this->as($recepcion);
    $this->assertContrato($this->getJson('/api/account/profile')->assertOk()->json(), 'accesos', 'AccountProfile');
    $this->as($this->co->owner);
    $this->assertContrato($this->getJson('/api/account/profile')->assertOk()->json(), 'accesos', 'AccountProfile');
    $this->assertContrato($this->getJson('/api/account/devices')->assertOk()->json(), 'accesos', 'AccountDevices');
    $this->assertContrato($this->putJson('/api/account/password', ['current_password' => 'clave-de-prueba-123', 'password' => 'Otra-Clave-Segura-2026', 'password_confirmation' => 'Otra-Clave-Segura-2026'])->assertOk()->json(), 'accesos', 'Message');

    $aviso = (string) Str::uuid();
    DB::table('user_notifications')->insert(['id' => $aviso, 'tenant_id' => $this->co->tenant->id, 'user_id' => $this->co->owner->id, 'type' => 'appointment.booked', 'title' => 'Nueva cita', 'body' => 'Lucía reservó un corte', 'link' => '/appointments', 'created_at' => now()]);
    DB::table('user_notifications')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'user_id' => $this->co->owner->id, 'type' => 'test', 'title' => 'Otro aviso', 'created_at' => now()]);

    $avisos = $this->getJson('/api/notifications?limit=10')->assertOk()->json();
    expect($avisos['items'])->toHaveCount(2);
    $this->assertContrato($avisos, 'accesos', 'NotificationList');
    $this->assertContrato($this->postJson("/api/notifications/{$aviso}/read")->assertOk()->json(), 'accesos', 'Ok');
    $this->assertContrato($this->postJson('/api/notifications/read-all')->assertOk()->json(), 'accesos', 'Ok');
});

it('la auditoría de la empresa y la de la plataforma siguen el contrato', function () {
    $this->as($this->co->owner);
    $this->putJson('/api/company', ['name' => 'Salón Rosa'])->assertOk();
    $this->postJson('/api/branches', ['name' => 'Sede Surco'])->assertCreated();

    $empresa = $this->getJson('/api/audit?from=2020-01-01')->assertOk()->json();
    expect($empresa['events'])->not->toBeEmpty();
    $this->assertContrato($empresa, 'accesos', 'TenantAudit');

    $admin = User::forceCreate([
        'id' => (string) Str::uuid(), 'first_name' => 'Ana', 'last_name' => 'Plataforma', 'email' => 'ct.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
    $this->as($admin)->postJson("/api/tenants/{$this->co->tenant->id}/suspend", ['reason' => 'Pedido de prueba de la empresa'])->assertOk();
    $plataforma = $this->getJson('/api/admin/audit?from=2020-01-01')->assertOk()->json();
    expect($plataforma['events'])->not->toBeEmpty();
    $this->assertContrato($plataforma, 'accesos', 'PlatformAudit');
});

it('el contrato de accesos está completo y sus rutas existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/accesos.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});
