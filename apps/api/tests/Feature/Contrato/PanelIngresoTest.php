<?php

require_once __DIR__ . '/../SeguridadIngreso/Ayudantes.php';
require_once __DIR__ . '/plataforma-helpers.php';

use App\Support\AccountSecurity;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company(['plan' => self::PLAN_ESENCIAL]);
});

it('la persona que entró sigue el contrato: dueña, recepción, cliente y consola', function () {
    $duena = $this->as($this->co->owner)->getJson('/api/user')->assertOk()->json();
    expect($duena['tenant']['billing'])->not->toBeNull();
    $this->assertContrato($duena, 'accesos', 'AuthUser');

    $this->assertContrato($this->as($this->staff($this->co, 'reception', $this->co->branch))->getJson('/api/user')->assertOk()->json(), 'accesos', 'AuthUser');
    $this->assertContrato($this->as($this->customer($this->co->tenant))->getJson('/api/user')->assertOk()->json(), 'accesos', 'AuthUser');

    $consola = $this->as(ctAdminPlataforma())->getJson('/api/user')->assertOk()->json();
    expect($consola['tenant'])->toBeNull();
    $this->assertContrato($consola, 'accesos', 'AuthUser');
});

it('recuperar la contraseña y aceptar una invitación siguen el contrato', function () {
    $this->assertContrato($this->postJson('/api/password/forgot', ['email' => $this->co->owner->email])->assertStatus(503)->json(), 'accesos', 'CodedMessage');

    segCorreoListo();
    $this->assertContrato($this->postJson('/api/password/forgot', ['email' => $this->co->owner->email])->assertOk()->json(), 'accesos', 'Message');
    $enlace = segEnlace();
    $this->assertContrato($this->getJson("/api/password/reset/{$enlace}")->assertOk()->json(), 'accesos', 'PasswordResetInfo');
    $hecho = $this->postJson('/api/password/reset', ['token' => $enlace, 'password' => 'Otra-clave-456', 'password_confirmation' => 'Otra-clave-456'])->assertOk()->json();
    expect($hecho)->not->toHaveKey('access_token');
    $this->assertContrato($hecho, 'accesos', 'PasswordResetDone');

    $nueva = $this->staff($this->co, 'reception', $this->co->branch, 'Rosa Invitada');
    AccountSecurity::invite($nueva, $this->co->tenant, false);
    $invitacion = segEnlace();
    $this->assertContrato($this->getJson("/api/password/reset/{$invitacion}")->assertOk()->json(), 'accesos', 'PasswordResetInfo');
    $dentro = $this->postJson('/api/password/reset', ['token' => $invitacion, 'password' => 'Clave-nueva-789', 'password_confirmation' => 'Clave-nueva-789'])->assertOk()->json();
    expect($dentro['access_token'])->not->toBeEmpty();
    $this->assertContrato($dentro, 'accesos', 'PasswordResetDone');
});

it('registrar una empresa desde la página pública sigue el contrato', function () {
    config(['services.turnstile.site_key' => null, 'services.turnstile.secret_key' => null, 'services.signup.min_seconds' => 4]);
    $inicio = $this->getJson('/api/register-tenant/start')->assertOk()->json();
    $this->assertContrato($inicio, 'accesos', 'SignupStart');

    $registro = $this->postJson('/api/register-tenant', [
        'ruc' => '20123456786', 'company_name' => 'Spa Contrato ' . Str::upper(Str::random(4)), 'department' => 'Lima',
        'first_name' => 'Lucía', 'last_name' => 'Flores', 'email' => 'lucia.' . Str::lower(Str::random(6)) . '@correo.test',
        'password' => 'Clave-segura-123', 'plan_id' => self::PLAN_PROFESIONAL, 'accept_terms' => true,
        'form_token' => \App\Support\SignupGuard::token(now()->subMinute()),
    ])->assertCreated()->json();
    $this->assertContrato($registro, 'accesos', 'SignupDone');
});
