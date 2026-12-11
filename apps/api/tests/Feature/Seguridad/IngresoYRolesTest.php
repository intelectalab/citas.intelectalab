<?php

require_once __DIR__ . '/../SeguridadIngreso/Ayudantes.php';

use App\Support\Access;
use App\Support\PlatformMail;
use Illuminate\Support\Facades\DB;

describe('IDN-1 bloqueo por intentos', function () {
    beforeEach(function () {
        $this->co = $this->company();
        $this->email = $this->co->owner->email;
    });

    it('usa la regla security.lock_attempts de la empresa', function () {
        $this->setRules($this->co->tenant, ['security.lock_attempts' => 3]);

        segEntrar($this->email, 'mala')->assertStatus(401);
        segEntrar($this->email, 'mala')->assertStatus(401);
        segEntrar($this->email, 'mala')->assertStatus(423)->assertJsonPath('code', 'ACCOUNT_LOCKED');

        expect(collect(PlatformMail::$outbox)->pluck('body')->implode(' '))->toContain('3 veces seguidas');
    });

    it('sin regla sigue bloqueando al quinto intento', function () {
        foreach (range(1, 4) as $i) {
            segEntrar($this->email, 'mala')->assertStatus(401);
        }

        segEntrar($this->email, 'mala')->assertStatus(423);
    });

    it('un valor fuera de rango se ajusta entre 3 y 10', function () {
        $this->setRules($this->co->tenant, ['security.lock_attempts' => 50]);
        expect(\App\Support\AccountSecurity::maxAttempts($this->co->owner->fresh()))->toBe(10);

        $this->setRules($this->co->tenant, ['security.lock_attempts' => 1]);
        expect(\App\Support\AccountSecurity::maxAttempts($this->co->owner->fresh()))->toBe(3);
    });

    it('el correo inexistente y la contraseña errada dan el mismo mensaje', function () {
        $sinCuenta = segEntrar('nadie.' . uniqid() . '@prueba.test', 'mala')->assertStatus(401)->json('message');
        $errada = segEntrar($this->email, 'mala')->assertStatus(401)->json('message');

        expect($sinCuenta)->toBe($errada);
    });

    it('el bloqueo se alarga si se repite el mismo día', function () {
        $this->setRules($this->co->tenant, ['security.lock_attempts' => 3]);

        foreach (range(1, 3) as $i) {
            segEntrar($this->email, 'mala');
        }
        $this->travel(16)->minutes();

        foreach (range(1, 3) as $i) {
            segEntrar($this->email, 'mala');
        }

        $this->travel(16)->minutes();
        segEntrar($this->email)->assertStatus(423);
        $this->travel(15)->minutes();
        segEntrar($this->email)->assertOk();

        expect(collect(PlatformMail::$outbox)->pluck('subject'))->toContain('Bloqueamos un equipo por 30 minutos');
    });

    it('el administrador lo cambia en Configuración y no acepta valores fuera de rango', function () {
        $this->as($this->co->owner)->putJson('/api/tenant-settings', ['lock_attempts' => 4])->assertOk()->assertJsonPath('lock_attempts', 4);
        expect($this->co->tenant->fresh()->rules()['security.lock_attempts'])->toBe(4);

        $this->as($this->co->owner)->putJson('/api/tenant-settings', ['lock_attempts' => 20])->assertStatus(422);
    });

    it('solo el administrador cambia el bloqueo por intentos', function () {
        $gerente = $this->staff($this->co, 'manager');
        DB::table('user_permissions')->insert(['tenant_id' => $this->co->tenant->id, 'user_id' => $gerente->id, 'permission_id' => Access::permissionIds()['settings.edit'], 'granted' => true, 'created_at' => now()]);

        expect($this->as($gerente)->putJson('/api/tenant-settings', ['lock_attempts' => 4])->status())->toBeIn([403, 422])
            ->and($this->co->tenant->fresh()->rules())->not->toHaveKey('security.lock_attempts');
    });
});

describe('IDN-2 reiniciar el código al entrar', function () {
    it('el administrador reinicia el código de otra persona: sus equipos de confianza dejan de servir y queda en la auditoría', function () {
        segCorreoListo();
        $co = $this->company(['rules' => ['security.mfa_admin' => true]]);
        $admin = $this->staff($co, 'owner', null, 'Otra Admin');

        $challenge = segEntrar($admin->email)->assertJsonPath('requires_code', true)->json('challenge');
        $equipo = $this->postJson('/api/login/verify', ['challenge' => $challenge, 'code' => segCodigo(), 'trust' => true])->assertOk()->json('device_token');
        segEntrar($admin->email, extra: ['device_token' => $equipo])->assertOk()->assertJsonStructure(['access_token']);

        $this->as($co->owner)->getJson("/api/access/users/{$admin->id}")->assertOk()->assertJsonPath('user.security.trusted_devices', 1);
        $this->as($co->owner)->postJson("/api/access/users/{$admin->id}/security", ['action' => 'reset_code'])->assertOk()
            ->assertJsonPath('user.security.trusted_devices', 0);

        segEntrar($admin->email, extra: ['device_token' => $equipo])->assertOk()->assertJsonPath('requires_code', true);

        $evento = DB::table('audit_events')->where('action', 'user.mfa_reset')->where('entity_id', $admin->id)->first();
        expect($evento)->not->toBeNull()->and($evento->actor_user_id)->toBe($co->owner->id);
    });

    it('quien no es administrador no puede reiniciarlo', function () {
        $co = $this->company();
        $gerente = $this->staff($co, 'manager');
        $recepcion = $this->staff($co, 'reception');

        $this->as($gerente)->postJson("/api/access/users/{$recepcion->id}/security", ['action' => 'reset_code'])->assertForbidden();
    });
});

describe('IDN-4 roles de fábrica', function () {
    beforeEach(function () {
        $this->co = $this->company();
        $this->rol = fn (string $slug) => DB::table('roles')->where('tenant_id', $this->co->tenant->id)->where('slug', $slug)->first();
    });

    it('la empresa nace con los siete roles de docs/07', function () {
        $slugs = DB::table('roles')->where('tenant_id', $this->co->tenant->id)->where('is_system', true)->pluck('scope', 'slug')->all();

        expect($slugs)->toMatchArray([
            'owner' => 'tenant', 'manager' => 'branch', 'reception' => 'branch', 'professional' => 'own',
            'cashier' => 'branch', 'marketing' => 'tenant', 'warehouse' => 'tenant',
        ]);
    });

    it('Marketing y Almacén tienen los permisos de la matriz', function () {
        $marketing = Access::rolePermissions(($this->rol)('marketing')->id);
        $almacen = Access::rolePermissions(($this->rol)('warehouse')->id);

        expect($marketing)->toContain('campaigns.create', 'automations.edit', 'coupons.create', 'customers.export', 'reports.view')
            ->not->toContain('sales.create', 'cash.edit', 'agenda.view', 'reports.money')
            ->and($almacen)->toContain('inventory.create', 'inventory.edit', 'products.edit', 'reports.view')
            ->not->toContain('agenda.view', 'customers.view', 'sales.create');
    });

    it('un rol de fábrica no se cambia ni se borra', function () {
        $recepcion = ($this->rol)('reception');

        $this->as($this->co->owner)->putJson("/api/access/roles/{$recepcion->id}", ['name' => 'Otra'])->assertStatus(422)->assertJsonPath('code', 'SYSTEM_ROLE');
        $this->as($this->co->owner)->putJson("/api/access/roles/{$recepcion->id}/permissions", ['permission' => 'sales.delete', 'on' => true])->assertStatus(422)->assertJsonPath('code', 'SYSTEM_ROLE');
        $this->as($this->co->owner)->putJson("/api/access/roles/{$recepcion->id}/scope", ['scope' => 'tenant'])->assertStatus(422)->assertJsonPath('code', 'SYSTEM_ROLE');
        $this->as($this->co->owner)->deleteJson("/api/access/roles/{$recepcion->id}")->assertStatus(422)->assertJsonPath('code', 'SYSTEM_ROLE');

        expect(DB::table('roles')->where('id', $recepcion->id)->value('name'))->toBe('Recepción')
            ->and(Access::rolePermissions($recepcion->id))->not->toContain('sales.delete');

        $this->as($this->co->owner)->getJson("/api/access/roles/{$recepcion->id}")->assertOk()
            ->assertJsonPath('can_edit', false)->assertJsonPath('can_copy', true)->assertJsonPath('can_restore', false);
    });

    it('se copia para crear uno propio, y la copia sí se cambia', function () {
        $recepcion = ($this->rol)('reception');
        $id = $this->as($this->co->owner)->postJson('/api/access/roles', ['name' => 'Recepción fines de semana', 'copy_from' => $recepcion->id])->assertCreated()->json('id');

        expect(Access::rolePermissions($id))->toEqualCanonicalizing(Access::rolePermissions($recepcion->id));
        $this->as($this->co->owner)->putJson("/api/access/roles/{$id}/permissions", ['permission' => 'sales.delete', 'on' => true])->assertOk();
        expect(Access::rolePermissions($id))->toContain('sales.delete');
    });

    it('un rol de fábrica cambiado antes conserva sus cambios y se puede volver a como nació', function () {
        $caja = ($this->rol)('cashier');
        DB::table('role_permissions')->insert(['role_id' => $caja->id, 'permission_id' => Access::permissionIds()['sales.approve']]);

        $this->as($this->co->owner)->getJson("/api/access/roles/{$caja->id}")->assertOk()
            ->assertJsonPath('modified', true)->assertJsonPath('can_restore', true);
        expect(Access::rolePermissions($caja->id))->toContain('sales.approve');

        $this->as($this->co->owner)->postJson("/api/access/roles/{$caja->id}/restore")->assertOk();
        expect(Access::rolePermissions($caja->id))->not->toContain('sales.approve');
    });

    it('la migración agrega Marketing y Almacén a empresas que no los tienen', function () {
        DB::table('roles')->where('tenant_id', $this->co->tenant->id)->whereIn('slug', ['marketing', 'warehouse'])->delete();
        DB::table('roles')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'name' => 'Marketing', 'slug' => 'custom-mkt', 'is_system' => false, 'permissions_seeded_at' => now()]);

        $migracion = require database_path('migrations/2026_12_01_000101_roles_marketing_y_almacen.php');
        $migracion->up();

        expect(($this->rol)('marketing')->name)->toBe('Marketing (de fábrica)')
            ->and(($this->rol)('warehouse')->name)->toBe('Almacén')
            ->and(Access::rolePermissions(($this->rol)('warehouse')->id))->toContain('inventory.create');
    });


    it('la cuenta del dueño no se desactiva ni cambia de rol', function () {
        $admin = $this->staff($this->co, 'owner', null, 'Segunda Admin');
        $owner = $this->co->owner;

        $this->as($admin)->putJson("/api/access/users/{$owner->id}", [
            'first_name' => $owner->first_name, 'last_name' => $owner->last_name, 'email' => $owner->email,
            'role_id' => ($this->rol)('owner')->id, 'status' => 'inactive',
        ])->assertStatus(422);

        expect($owner->fresh()->status)->toBe('active');
    });

    it('no deja quitar el rol ni desactivar a la última persona activa con el rol Administrador', function () {
        $admin = $this->staff($this->co, 'owner', null, 'Única Admin');
        DB::table('users')->where('id', $this->co->owner->id)->update(['status' => 'inactive']);
        $guardia = new ReflectionMethod(\App\Http\Controllers\Api\AccessController::class, 'assertNotLastAdmin');

        try {
            $guardia->invoke(app(\App\Http\Controllers\Api\AccessController::class), $this->co->tenant, $admin);
            $this->fail('Debió negarse');
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            expect($e->getResponse()->getStatusCode())->toBe(422)
                ->and($e->getResponse()->getData(true)['code'])->toBe('LAST_ADMIN');
        }

        $otra = $this->staff($this->co, 'owner', null, 'Otra Admin');
        $guardia->invoke(app(\App\Http\Controllers\Api\AccessController::class), $this->co->tenant, $admin);

        $datos = ['first_name' => $admin->first_name, 'last_name' => $admin->last_name, 'email' => $admin->email, 'branch_id' => $this->co->branch->id, 'role_id' => ($this->rol)('reception')->id];
        $this->as($otra)->putJson("/api/access/users/{$admin->id}", $datos)->assertOk();
    });
});

describe('IDN-5 fuera de su alcance', function () {
    beforeEach(function () {
        $this->co = $this->company();
        $this->sedeB = $this->branch($this->co, 'Sede Surco');
        $this->servicio = $this->servicePriced($this->co->tenant, 50, 'Corte');
        $this->anaA = $this->professional($this->co, 'Ana Torres', 10);
        $this->betoB = $this->professional($this->co, 'Beto Ruiz', 10, $this->sedeB);
        $this->citaA = $this->book($this->co, $this->customer($this->co->tenant), $this->servicio, $this->anaA, $this->at($this->co->tenant, '10:00'))->assertCreated()->json();
        $this->citaB = $this->book($this->co, $this->customer($this->co->tenant, 'Marta'), $this->servicio, $this->betoB, $this->at($this->co->tenant, '10:00'), ['branch_id' => $this->sedeB->id])->assertCreated()->json();
    });

    it('recepción de la sede A no modifica citas de la sede B: 403 OUT_OF_SCOPE', function () {
        $recepcion = $this->staff($this->co, 'reception', $this->co->branch);

        $res = $this->as($recepcion)->postJson("/api/appointments/{$this->citaB['id']}/status", ['status' => 'confirmed'])
            ->assertForbidden()->assertJsonPath('code', 'OUT_OF_SCOPE');

        expect($res->json('message'))->toContain('otra sede');
        expect(DB::table('appointments')->where('id', $this->citaB['id'])->value('status'))->toBe('pending');
        $this->as($recepcion)->postJson("/api/appointments/{$this->citaA['id']}/status", ['status' => 'confirmed'])->assertOk();
    });

    it('un profesional no gestiona la cita de otro: 403 OUT_OF_SCOPE', function () {
        $this->as($this->anaA->user)->postJson("/api/appointments/{$this->citaB['id']}/status", ['status' => 'confirmed'])
            ->assertForbidden()->assertJsonPath('code', 'OUT_OF_SCOPE');
    });

    it('el gerente de una sede no cambia a alguien de otra sede: 403 OUT_OF_SCOPE', function () {
        $gerente = $this->staff($this->co, 'manager', $this->co->branch);
        $otra = $this->staff($this->co, 'reception', $this->sedeB);
        DB::table('user_permissions')->insert(['tenant_id' => $this->co->tenant->id, 'user_id' => $gerente->id, 'permission_id' => Access::permissionIds()['users.view'], 'granted' => true, 'created_at' => now()]);

        $this->as($gerente)->getJson("/api/access/users/{$otra->id}")->assertForbidden()->assertJsonPath('code', 'OUT_OF_SCOPE');
    });

    it('sin permiso responde 403 con otro código, no OUT_OF_SCOPE', function () {
        $caja = $this->staff($this->co, 'cashier', $this->co->branch);

        $this->as($caja)->postJson("/api/appointments/{$this->citaA['id']}/status", ['status' => 'confirmed'])
            ->assertForbidden()->assertJsonPath('code', 'PERMISSION_DENIED');
    });
});

describe('IDN-6 límite de usuarios del plan', function () {
    it('superar el límite responde 402 PLAN_LIMIT con el mensaje en palabras', function () {
        $co = $this->company();
        DB::table('saas_plans')->where('id', self::PLAN_EMPRESARIAL)->update(['limits' => json_encode(['users' => 1, 'branches' => 5, 'professionals' => 20])]);
        $this->staff($co, 'reception');
        self::forgetCaches();

        $res = $this->as($co->owner)->postJson('/api/access/users', [
            'first_name' => 'Nueva', 'last_name' => 'Persona', 'email' => 'nueva.' . uniqid() . '@prueba.test',
            'role_id' => DB::table('roles')->where('tenant_id', $co->tenant->id)->where('slug', 'reception')->value('id'), 'branch_id' => $co->branch->id,
        ])->assertStatus(402)->assertJsonPath('code', 'PLAN_LIMIT');

        expect($res->json('message'))->toContain('Tu plan permite hasta 1');
    });
});
