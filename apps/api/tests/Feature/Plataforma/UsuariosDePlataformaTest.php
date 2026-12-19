<?php

use App\Models\User;
use App\Support\PlatformMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

function updAdmin(string $rol = 'saas_admin'): User
{
    $usuario = User::forceCreate([
        'id' => (string) Str::uuid(),
        'first_name' => 'Ana', 'last_name' => 'Consola', 'email' => 'upd.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
    DB::table('user_roles')->insert(['tenant_id' => null, 'user_id' => $usuario->id, 'role_id' => DB::table('roles')->whereNull('tenant_id')->where('slug', $rol)->value('id')]);

    return $usuario;
}

function updCorreoListo(): void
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
    $this->admin = updAdmin();
    $this->as($this->admin);
});

it('el administrador crea una cuenta de soporte con contraseña temporal', function () {
    $res = $this->postJson('/api/admin/platform-users', ['first_name' => 'Luis', 'last_name' => 'Soporte', 'email' => ' Luis@Plataforma.test ', 'role' => 'saas_support'])
        ->assertCreated()
        ->assertJsonPath('user.email', 'luis@plataforma.test')
        ->assertJsonPath('user.role', 'saas_support')
        ->assertJsonPath('user.must_change_password', true);

    $clave = $res->json('temporary_password');
    expect($clave)->toBeString();

    $nuevo = User::whereNull('tenant_id')->where('email', 'luis@plataforma.test')->firstOrFail();
    expect(Hash::check($clave, $nuevo->password_hash))->toBeTrue()
        ->and($nuevo->isSaasSupport())->toBeTrue()
        ->and($nuevo->isSaasAdmin())->toBeFalse()
        ->and(DB::table('audit_events')->where('action', 'platform.user_created')->exists())->toBeTrue();

    $this->getJson('/api/admin/platform-users')->assertOk()->assertJsonFragment(['email' => 'luis@plataforma.test', 'role_label' => 'Soporte']);
});

it('crea un administrador con el rol de la plataforma', function () {
    $this->postJson('/api/admin/platform-users', ['first_name' => 'Eva', 'last_name' => 'Admin', 'email' => 'eva@plataforma.test', 'role' => 'saas_admin'])->assertCreated();
    $eva = User::whereNull('tenant_id')->where('email', 'eva@plataforma.test')->firstOrFail();

    expect($eva->isSaasAdmin())->toBeTrue()
        ->and($eva->roles()->pluck('slug')->all())->toBe(['saas_admin']);
});

it('con el correo de la plataforma listo envía la invitación y no muestra contraseña', function () {
    updCorreoListo();

    $this->postJson('/api/admin/platform-users', ['first_name' => 'Rosa', 'last_name' => 'Soporte', 'email' => 'rosa@plataforma.test', 'role' => 'saas_support', 'send_invite' => true])
        ->assertCreated()
        ->assertJsonPath('temporary_password', null);

    expect(collect(PlatformMail::$outbox)->pluck('to')->all())->toContain('rosa@plataforma.test')
        ->and(DB::table('account_tokens')->where('kind', 'invite')->where('account_type', 'user')->count())->toBe(1);
});

it('no repite el correo de otra cuenta de la plataforma, pero sí el de una empresa', function () {
    $co = $this->company();
    $this->as($this->admin);

    $this->postJson('/api/admin/platform-users', ['first_name' => 'X', 'last_name' => 'Y', 'email' => strtoupper($this->admin->email), 'role' => 'saas_support'])
        ->assertStatus(422)->assertJsonValidationErrors('email');

    $this->postJson('/api/admin/platform-users', ['first_name' => 'X', 'last_name' => 'Y', 'email' => $co->owner->email, 'role' => 'saas_support'])
        ->assertCreated();
});

it('cambia el rol y al desactivar la cuenta le cierra las sesiones', function () {
    $soporte = updAdmin('saas_support');
    $soporte->createToken('prueba');

    $this->putJson("/api/admin/platform-users/{$soporte->id}", ['first_name' => 'Ana', 'last_name' => 'Consola', 'email' => $soporte->email, 'role' => 'saas_admin', 'status' => 'inactive'])
        ->assertOk()
        ->assertJsonPath('user.role', 'saas_admin')
        ->assertJsonPath('user.status', 'inactive');

    expect($soporte->fresh()->isSaasAdmin())->toBeTrue()
        ->and($soporte->tokens()->count())->toBe(0);
});

it('no deja quitarse el rol ni desactivarse a sí mismo', function () {
    $this->putJson("/api/admin/platform-users/{$this->admin->id}", ['first_name' => 'Ana', 'last_name' => 'Consola', 'email' => $this->admin->email, 'role' => 'saas_support'])
        ->assertStatus(422)->assertJsonValidationErrors('role');
    $this->putJson("/api/admin/platform-users/{$this->admin->id}", ['first_name' => 'Ana', 'last_name' => 'Consola', 'email' => $this->admin->email, 'role' => 'saas_admin', 'status' => 'inactive'])
        ->assertStatus(422);

    $this->putJson("/api/admin/platform-users/{$this->admin->id}", ['first_name' => 'Ana María', 'last_name' => 'Consola', 'email' => $this->admin->email, 'role' => 'saas_admin'])
        ->assertOk()->assertJsonPath('user.name', 'Ana María Consola')->assertJsonPath('user.is_me', true);

    expect($this->admin->fresh()->status)->toBe('active')->and($this->admin->fresh()->isSaasAdmin())->toBeTrue();
});

it('le da una contraseña temporal a otra cuenta y le cierra las sesiones', function () {
    $soporte = updAdmin('saas_support');
    $soporte->createToken('prueba');

    $clave = $this->postJson("/api/admin/platform-users/{$soporte->id}/password")->assertOk()->json('temporary_password');

    expect(Hash::check($clave, $soporte->fresh()->password_hash))->toBeTrue()
        ->and((bool) $soporte->fresh()->must_change_password)->toBeTrue()
        ->and($soporte->tokens()->count())->toBe(0);

    $this->postJson("/api/admin/platform-users/{$this->admin->id}/password")->assertStatus(422);
});

it('reenvía la invitación solo si el correo de la plataforma funciona', function () {
    $soporte = updAdmin('saas_support');
    $this->postJson("/api/admin/platform-users/{$soporte->id}/invite")->assertStatus(422);

    updCorreoListo();
    $this->postJson("/api/admin/platform-users/{$soporte->id}/invite")->assertOk();
    expect(collect(PlatformMail::$outbox)->pluck('to')->all())->toContain($soporte->email);
});

it('no toca cuentas de empresas y soporte o el personal de una empresa no entran', function () {
    $co = $this->company();

    $this->as($this->admin);
    $this->putJson("/api/admin/platform-users/{$co->owner->id}", ['first_name' => 'A', 'last_name' => 'B', 'email' => 'a@b.test', 'role' => 'saas_admin'])->assertNotFound();
    $this->postJson("/api/admin/platform-users/{$co->owner->id}/password")->assertNotFound();

    $this->as(updAdmin('saas_support'));
    $this->getJson('/api/admin/platform-users')->assertForbidden();
    $this->postJson('/api/admin/platform-users', ['first_name' => 'A', 'last_name' => 'B', 'email' => 'a@b.test', 'role' => 'saas_admin'])->assertForbidden();

    $this->as($co->owner);
    $this->getJson('/api/admin/platform-users')->assertForbidden();
});

it('lista las invitaciones con su estado, quién la envió y deja anularlas', function () {
    updCorreoListo();
    $this->postJson('/api/admin/platform-users', ['first_name' => 'Rosa', 'last_name' => 'Soporte', 'email' => 'rosa@plataforma.test', 'role' => 'saas_support', 'send_invite' => true])->assertCreated()
        ->assertJsonPath('user.invite_state', 'pending');
    $rosa = User::whereNull('tenant_id')->where('email', 'rosa@plataforma.test')->firstOrFail();

    $lista = $this->getJson('/api/admin/platform-users')->assertOk()->json();
    $this->assertContrato($lista, 'usuarios-plataforma', 'PlatformUserList');
    $inv = collect($lista['invitations'])->firstWhere('email', 'rosa@plataforma.test');
    expect($inv['state'])->toBe('pending')
        ->and($inv['sent_by'])->toBe('Ana Consola')
        ->and(collect($lista['users'])->firstWhere('email', 'rosa@plataforma.test')['invite_state'])->toBe('pending');

    $this->deleteJson("/api/admin/platform-users/{$rosa->id}/invite")->assertOk();
    $this->deleteJson("/api/admin/platform-users/{$rosa->id}/invite")->assertStatus(422);
    $lista = $this->getJson('/api/admin/platform-users')->json();
    expect(collect($lista['invitations'])->firstWhere('email', 'rosa@plataforma.test')['state'])->toBe('cancelled')
        ->and(collect($lista['users'])->firstWhere('email', 'rosa@plataforma.test')['invite_state'])->toBeNull()
        ->and(DB::table('audit_events')->where('action', 'platform.invite_cancelled')->exists())->toBeTrue();

    $this->postJson("/api/admin/platform-users/{$rosa->id}/invite")->assertOk();
    DB::table('account_tokens')->where('kind', 'invite')->where('account_id', $rosa->id)->whereNull('used_at')->update(['expires_at' => now()->subHour()]);
    expect(collect($this->getJson('/api/admin/platform-users')->json('invitations'))->firstWhere('email', 'rosa@plataforma.test')['state'])->toBe('expired');

    $this->postJson("/api/admin/platform-users/{$rosa->id}/invite")->assertOk();
    preg_match('#/restablecer/([A-Za-z0-9]+)#', collect(PlatformMail::$outbox)->last()['body'], $m);
    $this->postJson('/api/password/reset', ['token' => $m[1], 'password' => 'Clave-nueva-789', 'password_confirmation' => 'Clave-nueva-789'])->assertOk();
    $this->as($this->admin);
    expect(collect($this->getJson('/api/admin/platform-users')->json('invitations'))->firstWhere('email', 'rosa@plataforma.test')['state'])->toBe('accepted');
});

it('soporte no ve ni anula invitaciones', function () {
    $soporte = updAdmin('saas_support');
    $this->as($soporte);
    $this->deleteJson("/api/admin/platform-users/{$this->admin->id}/invite")->assertForbidden();
});
