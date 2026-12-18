<?php

require_once __DIR__ . '/../SeguridadIngreso/Ayudantes.php';

use App\Support\Captcha;
use App\Support\PasswordRule;
use App\Support\Sessions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

const TURNSTILE_INGRESO = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

function captchaEn(array $places): void
{
    DB::table('platform_integrations')->insert([
        'id' => (string) Str::uuid(), 'kind' => 'captcha', 'provider' => 'turnstile', 'mode' => 'production',
        'settings' => json_encode(['site_key' => '0xSITIO', 'places' => $places]),
        'credentials' => Crypt::encryptString(json_encode(['secret_key' => '0xSECRETO'])),
        'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);
    Tests\TestCase::forgetCaches();
}

describe('Captcha del inicio de sesión', function () {
    beforeEach(function () {
        $this->co = $this->company();
        $this->email = $this->co->owner->email;
    });

    it('viene apagado de fábrica aunque el captcha esté configurado sin lugares guardados', function () {
        DB::table('platform_integrations')->insert([
            'id' => (string) Str::uuid(), 'kind' => 'captcha', 'provider' => 'turnstile', 'mode' => 'production',
            'settings' => json_encode(['site_key' => '0xSITIO']),
            'credentials' => Crypt::encryptString(json_encode(['secret_key' => '0xSECRETO'])),
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);

        expect(Captcha::on('login'))->toBeFalse()
            ->and(Captcha::on('forgot'))->toBeFalse()
            ->and(Captcha::on('signup'))->toBeTrue();

        foreach (range(1, 3) as $i) {
            segEntrar($this->email, 'mala')->assertStatus(401)->assertJsonPath('captcha_site_key', null);
        }
    });

    it('encendido, aparece desde el tercer intento fallido y exige la verificación', function () {
        captchaEn(['login']);
        Http::fake([TURNSTILE_INGRESO => Http::response(['success' => false, 'error-codes' => ['invalid-input-response']])]);

        segEntrar($this->email, 'mala')->assertStatus(401)->assertJsonPath('captcha_site_key', null);
        segEntrar($this->email, 'mala')->assertStatus(401)->assertJsonPath('captcha_site_key', '0xSITIO');

        segEntrar($this->email)->assertStatus(422)
            ->assertJsonPath('captcha_site_key', '0xSITIO')
            ->assertJsonValidationErrors([Captcha::FIELD]);
    });

    it('con la verificación correcta entra y vuelve a no pedirla', function () {
        captchaEn(['login']);
        Http::fake([TURNSTILE_INGRESO => Http::response(['success' => true])]);

        segEntrar($this->email, 'mala');
        segEntrar($this->email, 'mala');

        segEntrar($this->email, SEG_CLAVE, [Captcha::FIELD => 'ok'])->assertOk()->assertJsonStructure(['access_token']);
        expect(Captcha::needed(request(), 'login'))->toBeFalse();
    });

    it('la consola marca login y recuperar como apagados de fábrica', function () {
        $admin = App\Models\User::forceCreate([
            'id' => (string) Str::uuid(), 'first_name' => 'Gerente', 'last_name' => 'Plataforma', 'email' => 'cap.' . Str::lower(Str::random(5)) . '@plataforma.test',
            'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
        ]);

        $places = collect($this->as($admin)->getJson('/api/admin/integrations')->assertOk()->json('captcha.all_places'))->keyBy('key');

        expect($places['login']['default'])->toBeFalse()
            ->and($places['forgot']['default'])->toBeFalse()
            ->and($places['signup']['default'])->toBeTrue();
    });
});

describe('Captcha de recuperar contraseña', function () {
    it('desde el tercer pedido exige la verificación', function () {
        segCorreoListo();
        captchaEn(['forgot']);
        Http::fake([TURNSTILE_INGRESO => Http::response(['success' => false, 'error-codes' => ['invalid-input-response']])]);

        $this->postJson('/api/password/forgot', ['email' => 'nadie@prueba.test'])->assertOk()->assertJsonPath('captcha_site_key', null);
        $this->postJson('/api/password/forgot', ['email' => 'nadie@prueba.test'])->assertOk()->assertJsonPath('captcha_site_key', '0xSITIO');
        $this->postJson('/api/password/forgot', ['email' => 'nadie@prueba.test'])->assertStatus(422)->assertJsonValidationErrors([Captcha::FIELD]);
    });
});

describe('Contraseñas filtradas', function () {
    it('rechaza una contraseña que aparece en filtraciones', function () {
        config(['security.passwords.breach_check' => true]);
        $hash = strtoupper(sha1('Peru2024'));
        Http::fake(['api.pwnedpasswords.com/*' => Http::response(substr($hash, 5) . ":120\r\n")]);

        $result = Validator::make(['password' => 'Peru2024'], ['password' => PasswordRule::rules()], PasswordRule::messages());

        expect($result->fails())->toBeTrue()
            ->and($result->errors()->first('password'))->toBe(PasswordRule::LEAKED);
    });

    it('si el servicio no responde deja pasar la contraseña', function () {
        config(['security.passwords.breach_check' => true]);
        Http::fake(['api.pwnedpasswords.com/*' => Http::response('', 500)]);

        expect(Validator::make(['password' => 'Peru2024'], ['password' => PasswordRule::rules()])->fails())->toBeFalse();
    });
});

describe('Sesión del portal', function () {
    it('dura 7 días de fábrica y la del personal 12 horas', function () {
        expect(Sessions::portalMinutes())->toBe(60 * 24 * 7)
            ->and(Sessions::staffMinutes())->toBe(60 * 12);
    });
});
