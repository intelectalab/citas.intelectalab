<?php

require_once __DIR__ . '/Ayudantes.php';

use App\Models\Customer;
use App\Support\IntegrationStatus;
use App\Support\PlatformMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    segCorreoListo();
    DB::table('platform_integrations')->where('kind', 'email')->update([
        'credentials' => Illuminate\Support\Facades\Crypt::encryptString(json_encode(['password' => 'clave-api'])),
        'settings'    => json_encode(['transport' => 'api', 'service' => 'brevo', 'from_address' => 'avisos@prueba.test', 'from_name' => 'Plataforma', 'test_ok' => true, 'tested_at' => '2026-12-18T18:44:55+00:00']),
    ]);
    PlatformMail::forget();
    $this->correoCaido = true;
    Http::fake(fn () => $this->correoCaido ? Http::response(['message' => 'caído'], 500) : Http::response(['messageId' => '1'], 201));
    $this->co = $this->company();
    $this->email = $this->co->owner->email;
    PlatformMail::forget();
    PlatformMail::$outbox = null;
});

afterEach(function () {
    PlatformMail::$outbox = [];
});

function segPedir(string $email)
{
    PlatformMail::forget();

    return test()->postJson('/api/password/forgot', ['email' => $email]);
}

it('un envío fallido no apaga la recuperación y el siguiente pedido sale', function () {
    segPedir($this->email)->assertStatus(503)->assertJsonPath('code', 'MAIL_FAILED');

    expect(PlatformMail::ready())->toBeTrue();

    $this->correoCaido = false;
    $antes = Http::recorded()->count();
    segPedir($this->email)->assertOk();

    expect(Http::recorded()->count())->toBe($antes + 1);
});

it('la consola avisa del fallo y el aviso se quita cuando un correo sale bien', function () {
    segPedir($this->email);

    $aviso = PlatformMail::present();
    expect($aviso['ready'])->toBeTrue()
        ->and($aviso['failed_at'])->not->toBeNull()
        ->and($aviso['test_message'])->toContain('Falló al enviar');
    expect(collect(IntegrationStatus::platform())->firstWhere('key', 'email')['state'])->toBe('error');

    $this->correoCaido = false;
    segPedir($this->email)->assertOk();
    PlatformMail::forget();

    expect(PlatformMail::present()['failed_at'])->toBeNull();
    expect(collect(IntegrationStatus::platform())->firstWhere('key', 'email')['state'])->toBe('on');
});

it('una prueba fallida no apaga un correo que ya funcionaba', function () {
    expect(PlatformMail::test('alguien@prueba.test')['ok'])->toBeFalse();
    PlatformMail::forget();

    expect(PlatformMail::ready())->toBeTrue()
        ->and(PlatformMail::present()['failed_at'])->not->toBeNull()
        ->and(PlatformMail::present()['tested_at'])->toBe('2026-12-18T18:44:55+00:00');
});

it('un correo que nunca funcionó sigue apagado si su prueba falla', function () {
    DB::table('platform_integrations')->where('kind', 'email')->update(['settings' => json_encode(['transport' => 'api', 'service' => 'brevo', 'from_address' => 'avisos@prueba.test', 'from_name' => 'Plataforma'])]);
    PlatformMail::forget();

    expect(PlatformMail::test('alguien@prueba.test')['ok'])->toBeFalse();
    PlatformMail::forget();

    expect(PlatformMail::ready())->toBeFalse();
});

it('si el código no sale se entra sin código, y cuando el correo vuelve se pide otra vez', function () {
    $this->co->owner->forceFill(['mfa_mode' => 'required'])->saveQuietly();

    segEntrar($this->email)->assertOk()->assertJsonStructure(['access_token']);

    $this->correoCaido = false;
    PlatformMail::forget();
    segEntrar($this->email)->assertOk()->assertJsonPath('requires_code', true);
});

it('si el código no sale al registrarse, la cuenta se crea y se entra sin código', function () {
    $this->postJson('/api/register-customer', [
        'tenant_code' => $this->co->tenant->code, 'first_name' => 'Rosa', 'last_name' => 'Pérez', 'email' => 'rosa@prueba.test', 'phone' => '987654321',
        'password' => 'Otra-clave-456', 'password_confirmation' => 'Otra-clave-456', 'accept_privacy' => true,
    ])->assertCreated()->assertJsonStructure(['access_token']);

    expect(Customer::where('email', 'rosa@prueba.test')->value('verify_email_on_login'))->toBeTrue();
});

it('registrarse con un correo que ya tiene cuenta no deja entrar aunque el código no salga', function () {
    $clienta = $this->customer($this->co->tenant);

    $this->postJson('/api/register-customer', [
        'tenant_code' => $this->co->tenant->code, 'first_name' => 'Rosa', 'last_name' => 'Pérez', 'email' => $clienta->email, 'phone' => '987654321',
        'password' => 'Otra-clave-456', 'password_confirmation' => 'Otra-clave-456', 'accept_privacy' => true,
    ])->assertStatus(503)->assertJsonMissingPath('access_token');
});
