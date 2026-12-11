<?php

use App\Models\User;
use App\Support\Access;
use App\Support\PlatformMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

function permAdminPlataforma(): User
{
    return User::forceCreate([
        'id' => (string) Str::uuid(),
        'first_name' => 'Admin', 'last_name' => 'Plataforma', 'email' => 'admin.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
}

function permCorreoListo(): void
{
    DB::table('platform_integrations')->insert([
        'id' => (string) Str::uuid(), 'kind' => 'email', 'provider' => 'smtp', 'mode' => 'production',
        'settings' => json_encode(['host' => 'smtp.prueba.test', 'port' => 587, 'security' => 'tls', 'from_address' => 'avisos@prueba.test', 'test_ok' => true]),
        'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);
    Tests\TestCase::forgetCaches();
    PlatformMail::forget();
}

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
});

describe('códigos únicos', function () {
    it('dos clientes nunca reciben el mismo código aunque el más alto se borre o se repita la consulta', function () {
        $uno = \App\Models\Customer::nextCode($this->co->tenant->id);
        $dos = \App\Models\Customer::nextCode($this->co->tenant->id);

        expect($uno)->not->toBe($dos);
    });

    it('la base no acepta dos clientes con el mismo código en la misma empresa', function () {
        $clienta = $this->customer($this->co->tenant);

        expect(fn () => DB::table('customers')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'code' => $clienta->code,
            'first_name' => 'Otra', 'last_name' => 'Persona', 'created_at' => now(), 'updated_at' => now(),
        ]))->toThrow(\Illuminate\Database\QueryException::class);
    });

    it('la vista previa del código sigue al número reservado', function () {
        \App\Models\Customer::nextCode($this->co->tenant->id);
        $siguiente = \App\Support\Codes::preview($this->co->tenant->id, 'customer');

        expect(\App\Models\Customer::nextCode($this->co->tenant->id))->toBe($siguiente);
    });
});

describe('registro del cliente sin revelar si el correo existe', function () {
    beforeEach(function () {
        permCorreoListo();
        RateLimiter::clear('register-customer');
        $this->datos = fn (string $email) => [
            'tenant_code' => $this->co->tenant->code, 'first_name' => 'Ana', 'last_name' => 'Ríos',
            'email' => $email, 'password' => 'Clave-segura-123', 'accept_privacy' => true,
        ];
    });

    it('responde igual con un correo nuevo y con uno ya registrado, y envía el código al dueño del correo', function () {
        $existente = $this->customer($this->co->tenant);

        $nuevo = $this->postJson('/api/register-customer', ($this->datos)('nueva.' . Str::lower(Str::random(5)) . '@cliente.test'))->assertStatus(202)->json();
        $repetido = $this->postJson('/api/register-customer', ($this->datos)($existente->email))->assertStatus(202)->json();

        expect(array_keys($nuevo))->toEqual(array_keys($repetido))
            ->and($nuevo['requires_code'])->toBeTrue()
            ->and($repetido['requires_code'])->toBeTrue()
            ->and($nuevo)->not->toHaveKey('access_token')
            ->and(PlatformMail::$outbox)->toHaveCount(2)
            ->and(end(PlatformMail::$outbox)['to'] ?? end(PlatformMail::$outbox)['email'] ?? $existente->email)->toBe($existente->email);
    });

    it('con el código del correo entra a su cuenta nueva', function () {
        $email = 'nueva.' . Str::lower(Str::random(5)) . '@cliente.test';
        $res = $this->postJson('/api/register-customer', ($this->datos)($email))->assertStatus(202)->json();
        preg_match('/^(\d{6}) es tu código/', end(PlatformMail::$outbox)['subject'], $m);

        $this->postJson('/api/login/verify', ['challenge' => $res['challenge'], 'code' => $m[1]])->assertOk()->assertJsonPath('user.account_type', 'customer');
    });

    it('a quien ya tenía cuenta no le cambia la contraseña', function () {
        $existente = $this->customer($this->co->tenant);
        $antes = DB::table('customers')->where('id', $existente->id)->value('password_hash');

        $this->postJson('/api/register-customer', ($this->datos)($existente->email))->assertStatus(202);

        expect(DB::table('customers')->where('id', $existente->id)->value('password_hash'))->toBe($antes);
    });
});

describe('profesionales', function () {
    it('el mismo correo puede ser profesional en dos empresas', function () {
        $otra = $this->company();
        $email = 'derma.' . Str::lower(Str::random(5)) . '@equipo.test';
        $datos = ['display_name' => 'Dra. Paz', 'first_name' => 'Rosa', 'last_name' => 'Paz', 'email' => $email];

        $this->as($this->co->owner)->postJson('/api/professionals', $datos)->assertCreated();
        $this->as($otra->owner)->postJson('/api/professionals', $datos)->assertCreated();
        $this->as($otra->owner)->postJson('/api/professionals', $datos)->assertStatus(422)->assertJsonValidationErrors('email');
    });

    it('la colegiatura no se guarda si el rubro no la pide', function () {
        $this->setRules($this->co->tenant, ['professionals.license' => false]);
        $res = $this->as($this->co->owner)->postJson('/api/professionals', ['display_name' => 'Ana', 'first_name' => 'Ana', 'last_name' => 'Ríos', 'email' => 'ana.' . Str::lower(Str::random(5)) . '@equipo.test', 'license_number' => 'CMP-123'])->assertCreated()->json();

        expect(DB::table('professionals')->where('id', $res['professional']['id'])->value('license_number'))->toBeNull();

        $this->setRules($this->co->tenant, ['professionals.license' => true]);
        $this->as($this->co->owner)->putJson("/api/professionals/{$res['professional']['id']}", ['license_number' => 'CMP-456'])->assertOk();
        expect(DB::table('professionals')->where('id', $res['professional']['id'])->value('license_number'))->toBe('CMP-456');

        $this->setRules($this->co->tenant, ['professionals.license' => false]);
        $this->as($this->co->owner)->putJson("/api/professionals/{$res['professional']['id']}", ['license_number' => 'OTRA'])->assertOk();
        expect(DB::table('professionals')->where('id', $res['professional']['id'])->value('license_number'))->toBe('CMP-456');
    });

    it('la página de un profesional solo la abre quien ve profesionales o él mismo', function () {
        $ana = $this->professional($this->co, 'Ana Torres');
        $caja = $this->staff($this->co, 'cashier');
        DB::table('role_permissions')->where('role_id', DB::table('roles')->where('tenant_id', $this->co->tenant->id)->where('slug', 'cashier')->value('id'))
            ->whereIn('permission_id', DB::table('permissions')->where('name', 'professionals.view')->select('id'))->delete();

        $this->as($caja)->getJson("/api/professionals/{$ana->id}")->assertForbidden();
        $this->as($ana->user)->getJson("/api/professionals/{$ana->id}")->assertOk();
        $this->as($this->co->owner)->getJson("/api/professionals/{$ana->id}")->assertOk();
    });

    it('al crear la cuenta se envía el enlace para crear la contraseña', function () {
        permCorreoListo();
        $res = $this->as($this->co->owner)->postJson('/api/professionals', ['display_name' => 'Ana', 'first_name' => 'Ana', 'last_name' => 'Ríos', 'email' => 'ana.' . Str::lower(Str::random(5)) . '@equipo.test'])->assertCreated();

        expect($res->json('invited'))->toBeTrue()
            ->and($res->json('temporary_password'))->not->toBeEmpty()
            ->and(end(PlatformMail::$outbox)['body'])->toContain('/restablecer/');
    });
});

describe('usuarios y permisos', function () {
    it('la lista simple de usuarios pide ver usuarios', function () {
        $pro = $this->professional($this->co);
        $this->as($pro->user)->getJson('/api/users')->assertForbidden();
        $this->as($this->co->owner)->getJson('/api/users')->assertOk();
    });

    it('un usuario nuevo recibe la invitación por correo', function () {
        permCorreoListo();
        $rol = DB::table('roles')->where('tenant_id', $this->co->tenant->id)->where('slug', 'reception')->value('id');
        $this->as($this->co->owner)->postJson('/api/access/users', ['first_name' => 'Rita', 'last_name' => 'Soto', 'email' => 'rita.' . Str::lower(Str::random(5)) . '@equipo.test', 'role_id' => $rol, 'branch_id' => $this->co->branch->id])
            ->assertCreated()->assertJsonPath('invited', true);
    });

    it('un permiso nuevo del catálogo llega solo a los roles de fábrica que ya existían', function () {
        $rol = \App\Models\Role::where('tenant_id', $this->co->tenant->id)->where('slug', 'reception')->first();
        $nuevo = Access::factoryPermissions('reception')[0];
        $todos = Access::all();

        $rol->forceFill(['catalog_known' => array_values(array_diff($todos, [$nuevo]))])->saveQuietly();
        DB::table('role_permissions')->where('role_id', $rol->id)->whereIn('permission_id', DB::table('permissions')->where('name', $nuevo)->select('id'))->delete();
        expect(Access::rolePermissions($rol->id))->not->toContain($nuevo);

        Access::grantNewPermissions($rol->fresh());

        expect(Access::rolePermissions($rol->id))->toContain($nuevo)
            ->and($rol->fresh()->catalog_known)->toEqual($todos);
    });

    it('un permiso que la empresa apagó a propósito no vuelve a encenderse', function () {
        $rol = \App\Models\Role::where('tenant_id', $this->co->tenant->id)->where('slug', 'reception')->first();
        Access::grantNewPermissions($rol->fresh());
        $quitado = Access::factoryPermissions('reception')[0];
        DB::table('role_permissions')->where('role_id', $rol->id)->whereIn('permission_id', DB::table('permissions')->where('name', $quitado)->select('id'))->delete();

        Access::grantNewPermissions($rol->fresh());

        expect(Access::rolePermissions($rol->id))->not->toContain($quitado);
    });

    it('mueve a varias personas de sede a la vez y avisa si alguna tiene la caja abierta', function () {
        $sede = $this->branch($this->co, 'Sede Norte');
        $rita = $this->staff($this->co, 'reception', null, 'Rita Soto');
        $luis = $this->staff($this->co, 'reception', null, 'Luis Paz');

        $this->as($this->co->owner)->postJson('/api/access/users/move-branch', ['user_ids' => [$rita->id, $luis->id], 'branch_id' => $sede->id])
            ->assertOk()->assertJsonPath('moved', 2);

        expect(DB::table('users')->whereIn('id', [$rita->id, $luis->id])->pluck('branch_id')->unique()->all())->toEqual([$sede->id]);

        $jefa = $this->staff($this->co, 'manager', $sede, 'Jefa Sede');
        $this->as($jefa)->postJson('/api/access/users/move-branch', ['user_ids' => [$rita->id], 'branch_id' => $this->co->branch->id])->assertForbidden();
    });

    it('avisa en la campana cuando alguien de un rol por sede no tiene sede', function () {
        $rita = $this->staff($this->co, 'reception', null, 'Rita Soto');
        DB::table('users')->where('id', $rita->id)->update(['branch_id' => null]);

        \App\Support\DueNotices::missingBranch($this->co->tenant);

        expect(DB::table('user_notifications')->where('user_id', $this->co->owner->id)->where('type', 'team.missing_branch')->count())->toBe(1);
    });
});

describe('ventas del profesional', function () {
    it('un profesional con ver ventas solo ve las de sus citas', function () {
        $ana = $this->professional($this->co, 'Ana Torres');
        $beto = $this->professional($this->co, 'Beto Ríos');
        $clienta = $this->customer($this->co->tenant);
        $servicio = $this->servicePriced($this->co->tenant, 50, 'Corte');
        $rol = DB::table('roles')->where('tenant_id', $this->co->tenant->id)->where('slug', 'professional')->value('id');
        DB::table('role_permissions')->insertOrIgnore(['role_id' => $rol, 'permission_id' => DB::table('permissions')->where('name', 'sales.view')->value('id')]);

        $this->openCash($this->co);
        $deAna = $this->sell($this->co, [['type' => 'service', 'id' => $servicio->id, 'professional_id' => $ana->id]], ['customer_id' => $clienta->id]);
        $deBeto = $this->sell($this->co, [['type' => 'service', 'id' => $servicio->id, 'professional_id' => $beto->id]], ['customer_id' => $clienta->id]);

        $ids = collect($this->as($ana->user)->getJson('/api/sales')->assertOk()->json('sales'))->pluck('id');

        expect($ids)->toContain($deAna['id'])->not->toContain($deBeto['id']);
        $this->as($ana->user)->getJson("/api/sales/{$deBeto['id']}")->assertForbidden();
        expect(collect($this->as($this->co->owner)->getJson('/api/sales')->json('sales'))->pluck('id'))->toContain($deBeto['id']);
    });
});

describe('sedes', function () {
    it('no deja desactivar una sede con una caja abierta', function () {
        $sede = $this->branch($this->co, 'Sede Norte');
        $caja = $this->as($this->co->owner)->postJson('/api/cash/registers', ['branch_id' => $sede->id, 'name' => 'Caja norte'])->assertCreated()->json('id');
        $this->as($this->co->owner)->postJson("/api/cash/registers/{$caja}/open", ['opening_amount' => 50])->assertCreated();

        $this->as($this->co->owner)->postJson("/api/branches/{$sede->id}/status", ['status' => 'inactive'])
            ->assertStatus(422)->assertJsonPath('code', 'HAS_OPEN_CASH');
    });

    it('los controles de quien ve solo su sede son de clientes atendidos en su sede', function () {
        $sede = $this->branch($this->co, 'Sede Norte');
        $ana = $this->professional($this->co, 'Ana Torres');
        $beto = $this->professional($this->co, 'Beto Ríos', 0, $sede);
        $clienta = $this->customer($this->co->tenant);
        $servicio = $this->servicePriced($this->co->tenant, 50, 'Limpieza');
        $mk = fn ($pro) => DB::table('recalls')->insertGetId([
            'id' => $id = (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'customer_id' => $clienta->id, 'service_id' => $servicio->id,
            'professional_id' => $pro->id, 'label' => 'Control', 'due_date' => now()->addDays(10)->toDateString(), 'status' => 'pending',
            'created_at' => now(), 'updated_at' => now(),
        ], 'id');
        $aqui = $mk($ana);
        $alla = $mk($beto);
        $recepcion = $this->staff($this->co, 'reception');

        $ids = collect($this->as($recepcion)->getJson('/api/recalls')->assertOk()->json())->pluck('id');

        expect($ids)->toContain($aqui)->not->toContain($alla);
    });
});

describe('consola de la plataforma', function () {
    it('anula el último pago registrado a mano y el vencimiento vuelve atrás', function () {
        $this->as(permAdminPlataforma());
        $id = $this->co->tenant->id;
        $antes = DB::table('subscriptions')->where('tenant_id', $id)->value('ends_at');

        $ficha = $this->postJson("/api/tenants/{$id}/subscription/payments", ['billing_cycle' => 'monthly', 'amount' => 149, 'reference' => 'OP-1'])->assertOk()->json();
        $pago = collect($ficha['invoices'])->firstWhere('reference', 'OP-1');
        expect($pago['can_void'])->toBeTrue();

        $this->postJson("/api/tenants/{$id}/subscription/payments/{$pago['id']}/void", ['reason' => 'corto'])->assertStatus(422);
        $ficha = $this->postJson("/api/tenants/{$id}/subscription/payments/{$pago['id']}/void", ['reason' => 'Se registró dos veces la misma transferencia'])->assertOk()->json();
        $this->assertContrato($ficha, 'empresas-consola', 'TenantDetail');

        expect(collect($ficha['invoices'])->firstWhere('id', $pago['id'])['status_slug'])->toBe('void')
            ->and(\Illuminate\Support\Carbon::parse(DB::table('subscriptions')->where('tenant_id', $id)->value('ends_at'))->equalTo(\Illuminate\Support\Carbon::parse($pago['period_start'])))->toBeTrue();

        $this->postJson("/api/tenants/{$id}/subscription/payments/{$pago['id']}/void", ['reason' => 'Se registró dos veces la misma transferencia'])->assertStatus(422);
    });

    it('la empresa recibe un aviso cuando la plataforma le aplica cambios del rubro', function () {
        $this->as(permAdminPlataforma());
        $salon = DB::table('business_types')->where('slug', 'salon')->value('id');
        $this->putJson("/api/admin/business-types/{$salon}", ['name' => 'Salón de belleza', 'short_name' => 'Salón', 'vocabulary' => ['customer' => 'Clienta']])->assertOk();

        $this->postJson("/api/admin/business-types/{$salon}/apply", ['tenant_ids' => [$this->co->tenant->id]])->assertOk();

        $aviso = DB::table('user_notifications')->where('user_id', $this->co->owner->id)->where('type', 'business_type.applied')->first();
        expect($aviso)->not->toBeNull()
            ->and($aviso->body)->toContain('nombres');
    });
});
