<?php

require_once __DIR__ . '/../SeguridadIngreso/Ayudantes.php';

use App\Models\Customer;
use App\Support\PlatformMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function cuentasCodigo(): string
{
    preg_match('/<h2>(\d{6})<\/h2>/', segUltimoCorreo()['body'] ?? '', $m);

    return $m[1] ?? '';
}

function cuentasEnlace(): string
{
    preg_match('#/restablecer/([A-Za-z0-9]+)#', segUltimoCorreo()['body'] ?? '', $m);

    return $m[1] ?? '';
}

describe('Correo confirmado al registrarse (líneas 25 y 192)', function () {
    beforeEach(function () {
        segCorreoListo();
        $this->co = $this->company();
        $this->correo = 'ana.' . Str::lower(Str::random(5)) . '@cliente.test';
    });

    it('quien se registra y no escribe el código tiene que confirmarlo la próxima vez que entra', function () {
        $this->postJson('/api/register-customer', ['tenant_code' => $this->co->tenant->code, 'first_name' => 'Ana', 'last_name' => 'Ríos', 'email' => $this->correo, 'password' => 'Clave-segura-123', 'accept_privacy' => true])
            ->assertStatus(202)->assertJsonPath('requires_code', true);

        $clienta = Customer::where('email', $this->correo)->first();
        expect($clienta->email_verified_at)->toBeNull()->and($clienta->verify_email_on_login)->toBeTrue();

        $res = segEntrar($this->correo, 'Clave-segura-123')->assertOk()->assertJsonPath('requires_code', true);
        $this->postJson('/api/login/verify', ['challenge' => $res->json('challenge'), 'code' => cuentasCodigo()])->assertOk()->assertJsonStructure(['access_token']);

        $clienta->refresh();
        expect($clienta->email_verified_at)->not->toBeNull()->and($clienta->verify_email_on_login)->toBeFalse();
        segEntrar($this->correo, 'Clave-segura-123')->assertOk()->assertJsonStructure(['access_token']);
    });

    it('una clienta registrada por la sede confirma su correo desde el portal', function () {
        $clienta = $this->customer($this->co->tenant);
        expect($clienta->email_verified_at)->toBeNull();

        $this->as($clienta)->getJson('/api/portal/overview')->assertOk()->assertJsonPath('customer.email_verified', false)->assertJsonPath('customer.can_verify_email', true);

        $reto = $this->as($clienta)->postJson('/api/portal/email', ['email' => $clienta->email])->assertOk()->json('challenge');
        $codigo = cuentasCodigo();
        $this->as($clienta)->postJson('/api/portal/email/confirm', ['challenge' => $reto, 'code' => '000000'])->assertStatus(422);
        $this->as($clienta)->postJson('/api/portal/email/confirm', ['challenge' => $reto, 'code' => $codigo])->assertOk()->assertJsonPath('email_verified', true);

        expect($clienta->fresh()->email_verified_at)->not->toBeNull();
    });

    it('si recepción cambia el correo en la ficha, deja de estar confirmado', function () {
        $clienta = $this->customer($this->co->tenant);
        $clienta->forceFill(['email_verified_at' => now()])->save();

        $this->as($this->co->owner)->putJson("/api/customers/{$clienta->id}", ['email' => 'otro.' . Str::lower(Str::random(5)) . '@cliente.test'])->assertOk();

        expect($clienta->fresh()->email_verified_at)->toBeNull();
    });
});

describe('Cambiar el correo desde el portal (línea 167)', function () {
    beforeEach(function () {
        segCorreoListo();
        $this->co = $this->company();
        $this->clienta = $this->customer($this->co->tenant);
        $this->nuevo = 'nuevo.' . Str::lower(Str::random(5)) . '@cliente.test';
    });

    it('pide la contraseña, manda el código al correo nuevo y cambia el correo al confirmarlo', function () {
        $this->as($this->clienta)->postJson('/api/portal/email', ['email' => $this->nuevo])->assertStatus(422)->assertJsonValidationErrors('current_password');

        $reto = $this->as($this->clienta)->postJson('/api/portal/email', ['email' => $this->nuevo, 'current_password' => SEG_CLAVE])->assertOk()->json('challenge');
        expect(segUltimoCorreo()['to'] ?? null)->toBe($this->nuevo)
            ->and($this->clienta->fresh()->email)->not->toBe($this->nuevo);

        $antes = $this->clienta->email;
        $codigo = cuentasCodigo();
        $this->as($this->clienta)->postJson('/api/portal/email/confirm', ['challenge' => $reto, 'code' => $codigo])->assertOk();

        $fresca = $this->clienta->fresh();
        expect($fresca->email)->toBe($this->nuevo)
            ->and($fresca->email_verified_at)->not->toBeNull()
            ->and($fresca->pending_email)->toBeNull()
            ->and(collect(PlatformMail::$outbox)->pluck('to'))->toContain($antes);

        segEntrar($this->nuevo)->assertOk()->assertJsonStructure(['access_token']);
    });

    it('no deja usar un correo de otra cuenta de la misma empresa', function () {
        $otra = $this->customer($this->co->tenant, 'Otra');

        $this->as($this->clienta)->postJson('/api/portal/email', ['email' => $otra->email, 'current_password' => SEG_CLAVE])->assertStatus(422)->assertJsonValidationErrors('email');
    });
});

describe('Enlace de activación en vez del documento (línea 190)', function () {
    beforeEach(function () {
        segCorreoListo();
        $this->co = $this->company();
    });

    it('la clienta nueva no recibe el documento como contraseña y entra con el enlace', function () {
        $correo = 'rosa.' . Str::lower(Str::random(5)) . '@cliente.test';
        $id = $this->as($this->co->owner)->postJson('/api/customers', ['first_name' => 'Rosa', 'last_name' => 'Paz', 'email' => $correo, 'document_number' => '44556677'])->assertCreated()->json('customer.id');

        $clienta = Customer::find($id);
        expect($clienta->password_hash)->toBeNull()->and($clienta->portal_access)->toBe('not_invited');
        segEntrar($correo, '44556677')->assertStatus(401);

        $this->as($this->co->owner)->postJson("/api/customers/{$id}/portal-access/reset")->assertOk()->assertJsonPath('customer.portal_access', 'invited');
        $token = cuentasEnlace();
        $this->getJson("/api/password/reset/{$token}")->assertOk()->assertJsonPath('invite', true)->assertJsonPath('account', 'customer');
        $this->postJson('/api/password/reset', ['token' => $token, 'password' => 'Clave-de-rosa-1', 'password_confirmation' => 'Clave-de-rosa-1'])->assertOk();

        $clienta->refresh();
        expect($clienta->portal_access)->toBe('active')->and($clienta->email_verified_at)->not->toBeNull();
        segEntrar($correo, 'Clave-de-rosa-1')->assertOk()->assertJsonStructure(['access_token']);
    });

    it('la clienta sin contraseña puede pedir el enlace con «¿Olvidaste tu contraseña?»', function () {
        $correo = 'luz.' . Str::lower(Str::random(5)) . '@cliente.test';
        $this->as($this->co->owner)->postJson('/api/customers', ['first_name' => 'Luz', 'last_name' => 'Paz', 'email' => $correo])->assertCreated();

        $this->postJson('/api/password/forgot', ['email' => $correo])->assertOk();
        expect(cuentasEnlace())->not->toBe('');
    });

    it('las clientas que ya entraban con su documento siguen igual', function () {
        $id = (string) Str::uuid();
        DB::table('customers')->insert(['id' => $id, 'tenant_id' => $this->co->tenant->id, 'code' => 'CLI-' . Str::upper(Str::random(6)), 'first_name' => 'Eva', 'last_name' => 'Paz', 'email' => 'eva.' . Str::lower(Str::random(5)) . '@cliente.test', 'document_number' => '11223344', 'password_hash' => bcrypt('11223344'), 'must_change_password' => true, 'created_at' => now(), 'updated_at' => now()]);

        segEntrar(Customer::find($id)->email, '11223344')->assertOk()->assertJsonStructure(['access_token']);
    });

    it('si la empresa apaga la regla, vuelve a usarse el documento', function () {
        $this->setRules($this->co->tenant, ['security.portal_link' => false]);
        $id = $this->as($this->co->owner)->postJson('/api/customers', ['first_name' => 'Ada', 'last_name' => 'Paz', 'email' => 'ada.' . Str::lower(Str::random(5)) . '@cliente.test', 'document_number' => '99887766'])->assertCreated()->json('customer.id');

        expect(Customer::find($id)->portal_access)->toBe('pending');
    });

    it('sin correo de la plataforma se sigue usando el documento', function () {
        DB::table('platform_integrations')->where('kind', 'email')->delete();
        Tests\TestCase::forgetCaches();
        PlatformMail::forget();

        $id = $this->as($this->co->owner)->postJson('/api/customers', ['first_name' => 'Ada', 'last_name' => 'Paz', 'email' => 'ada.' . Str::lower(Str::random(5)) . '@cliente.test', 'document_number' => '99887766'])->assertCreated()->json('customer.id');

        expect(Customer::find($id)->portal_access)->toBe('pending');
    });
});

describe('Política de privacidad (línea 753)', function () {
    beforeEach(function () {
        $this->co = $this->company();
        $this->clienta = $this->customer($this->co->tenant);
    });

    it('la pide a quien registró la sede y otra vez cuando la política cambia', function () {
        $this->as($this->clienta)->getJson('/api/portal/overview')->assertOk()->assertJsonPath('privacy_pending', true);

        $this->as($this->clienta)->postJson('/api/portal/privacy/accept')->assertOk();
        $this->as($this->clienta)->getJson('/api/portal/overview')->assertJsonPath('privacy_pending', false);

        $this->travel(1)->minutes();
        $this->as($this->co->owner)->putJson('/api/branding/privacy', ['body' => '<p>Política nueva de [Empresa] con otro texto.</p>'])->assertSuccessful();

        $this->as($this->clienta)->getJson('/api/portal/overview')->assertJsonPath('privacy_pending', true);
        $this->as($this->co->owner)->getJson("/api/customers/{$this->clienta->id}")->assertOk()->assertJsonPath('privacy.pending', true);
    });
});

describe('Bloqueo por equipo (línea 841)', function () {
    beforeEach(function () {
        $this->co = $this->company();
        $this->email = $this->co->owner->email;
    });

    it('quien falla desde otro equipo no deja bloqueada a la dueña', function () {
        $intruso = ['device_id' => str_repeat('a', 32)];
        $duena = ['device_id' => str_repeat('b', 32)];

        foreach (range(1, 4) as $i) {
            segEntrar($this->email, 'mala', $intruso)->assertStatus(401);
        }
        segEntrar($this->email, 'mala', $intruso)->assertStatus(423);
        segEntrar($this->email, SEG_CLAVE, $intruso)->assertStatus(423);

        segEntrar($this->email, SEG_CLAVE, $duena)->assertOk()->assertJsonStructure(['access_token']);
        expect(collect(PlatformMail::$outbox)->pluck('subject'))->toContain('Bloqueamos un equipo por 15 minutos');
    });

    it('si fallan desde muchos equipos distintos, bloquea toda la cuenta', function () {
        foreach (range(1, 15) as $i) {
            if ($i % 8 === 0) {
                $this->travel(61)->seconds();
            }
            segEntrar($this->email, 'mala', ['device_id' => 'equipo' . str_pad((string) $i, 12, '0', STR_PAD_LEFT)]);
        }

        segEntrar($this->email, SEG_CLAVE, ['device_id' => str_repeat('z', 32)])->assertStatus(423);
        expect(collect(PlatformMail::$outbox)->pluck('subject'))->toContain('Bloqueamos tu cuenta por 15 minutos');
    });

    it('desbloquear desde el panel quita también los bloqueos por equipo', function () {
        foreach (range(1, 5) as $i) {
            segEntrar($this->email, 'mala');
        }
        segEntrar($this->email)->assertStatus(423);

        \App\Support\AccountSecurity::unlock($this->co->owner->fresh());
        segEntrar($this->email)->assertOk();
    });
});
