<?php

use App\Http\Middleware\SecurityHeaders;
use App\Logging\MaskPersonalData;
use App\Support\ErrorLogs;
use App\Support\Messaging;
use App\Support\PersonalData;
use App\Support\SafeUrl;
use App\Support\Uploads;
use App\Support\Webhooks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Monolog\Level;
use Monolog\LogRecord;

afterEach(function () {
    Uploads::$scanner = null;
});

describe('Cabeceras de seguridad', function () {
    it('las respuestas de la API llevan las cabeceras de protección', function () {
        $response = $this->getJson('/api/plans');

        $response->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('X-Frame-Options', 'DENY');

        expect($response->headers->get('Content-Security-Policy'))->toContain("default-src 'none'")->toContain("frame-ancestors 'none'");
    });

    it('los errores también llevan las cabeceras', function () {
        $this->getJson('/api/user')->assertStatus(401)->assertHeader('X-Content-Type-Options', 'nosniff');
    });

    it('HSTS solo se envía por https cuando está encendido', function () {
        config(['security.headers.hsts' => true]);

        expect($this->getJson('/api/plans')->headers->has('Strict-Transport-Security'))->toBeFalse();
        expect($this->getJson('https://localhost/api/plans')->headers->get('Strict-Transport-Security'))->toContain('max-age=');
    });

    it('los archivos solo se pueden mostrar dentro de los dominios propios', function () {
        config(['security.headers.frame_origins' => ['https://citas.ejemplo.test', 'javascript:alert(1)']]);

        expect(SecurityHeaders::frameAncestors())->toBe("'self' https://citas.ejemplo.test");
    });
});

describe('CORS restringido a los dominios propios', function () {
    it('responde a la web propia y no a un dominio ajeno', function () {
        $own = $this->withHeaders(['Origin' => 'http://localhost:3000'])->getJson('/api/plans');
        $foreign = $this->withHeaders(['Origin' => 'https://sitio-ajeno.test'])->getJson('/api/plans');

        expect($own->headers->get('Access-Control-Allow-Origin'))->toBe('http://localhost:3000')
            ->and($foreign->headers->get('Access-Control-Allow-Origin'))->not->toBe('https://sitio-ajeno.test');
    });

    it('en producción no se acepta el comodín', function () {
        $origins = (function () {
            $_ENV['APP_ENV'] = 'production';
            $_ENV['CORS_ALLOWED_ORIGINS'] = '*,http://inseguro.test,https://citas.ejemplo.test';
            $previous = $_SERVER['CORS_ALLOWED_ORIGINS'] ?? null;
            $_SERVER['CORS_ALLOWED_ORIGINS'] = $_ENV['CORS_ALLOWED_ORIGINS'];
            putenv('APP_ENV=production');
            putenv('CORS_ALLOWED_ORIGINS=*,http://inseguro.test,https://citas.ejemplo.test');

            try {
                return (require base_path('config/cors.php'))['allowed_origins'];
            } finally {
                $_ENV['APP_ENV'] = 'testing';
                unset($_ENV['CORS_ALLOWED_ORIGINS']);
                if ($previous === null) { unset($_SERVER['CORS_ALLOWED_ORIGINS']); } else { $_SERVER['CORS_ALLOWED_ORIGINS'] = $previous; }
                putenv('APP_ENV=testing');
                putenv('CORS_ALLOWED_ORIGINS');
            }
        })();

        expect($origins)->toBe(['https://citas.ejemplo.test']);
    });
});

describe('Límites de tasa', function () {
    it('la API pública corta por conexión aunque la clave sea falsa', function () {
        config(['security.rate.public_api_ip_per_minute' => 60]);

        for ($i = 0; $i < 60; $i++) {
            $this->getJson('/api/v1/services', ['Authorization' => 'Bearer falsa'])->assertStatus(401);
        }

        $this->getJson('/api/v1/services', ['Authorization' => 'Bearer falsa'])->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');
    });

    it('recuperar contraseña corta por correo aunque cambie la conexión', function () {
        config(['security.rate.forgot_per_hour_email' => 2]);

        foreach (['10.0.0.1', '10.0.0.2'] as $ip) {
            expect($this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/password/forgot', ['email' => 'Alguien@Correo.test'])->status())->not->toBe(429);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.3'])->postJson('/api/password/forgot', ['email' => 'alguien@correo.test'])->assertStatus(429);
    });

    it('las rutas del portal, del equipo, del kiosko y públicas tienen límite', function () {
        $routes = collect(app('router')->getRoutes()->getRoutes());
        $limited = fn (string $uri, string $method = 'GET') => $routes->first(fn ($r) => $r->uri() === $uri && in_array($method, $r->methods(), true))?->gatherMiddleware();

        expect(collect($limited('api/portal/overview'))->contains('throttle:portal'))->toBeTrue()
            ->and(collect($limited('api/customers'))->contains('throttle:account'))->toBeTrue()
            ->and(collect($limited('api/v1/services'))->contains('throttle:public-api-ip'))->toBeTrue()
            ->and(collect($limited('api/kiosk/{code}/lookup', 'POST'))->contains(fn ($m) => str_starts_with($m, 'throttle:')))->toBeTrue()
            ->and(collect($limited('api/login', 'POST'))->contains(fn ($m) => str_starts_with($m, 'throttle:')))->toBeTrue()
            ->and(collect($limited('api/public/booking/{slug}/appointments', 'POST'))->contains('throttle:public-booking-write'))->toBeTrue();
    });

    it('el límite por cuenta separa a cada persona', function () {
        config(['security.rate.account_per_minute' => 60]);
        $co = $this->company();
        $this->as($co->owner);

        for ($i = 0; $i < 60; $i++) {
            RateLimiter::hit(md5('account' . 'account|' . $co->owner->id), 60);
        }

        $this->getJson('/api/customers')->assertStatus(429);
    });
});

describe('Direcciones que configura la empresa (SSRF)', function () {
    it('en producción no se aceptan direcciones internas', function () {
        app()->instance('env', 'production');
        app()['env'] = 'production';

        expect(Webhooks::urlProblem('https://127.0.0.1/avisos'))->toBe(SafeUrl::INTERNAL)
            ->and(Webhooks::urlProblem('https://169.254.169.254/latest/meta-data'))->toBe(SafeUrl::INTERNAL)
            ->and(Webhooks::urlProblem('https://10.1.2.3/x'))->toBe(SafeUrl::INTERNAL)
            ->and(Webhooks::urlProblem('https://localhost/x'))->toBe(SafeUrl::INTERNAL)
            ->and(Webhooks::urlProblem('http://93.184.216.34/x'))->toContain('https://')
            ->and(Webhooks::urlProblem('https://93.184.216.34/x'))->toBeNull()
            ->and(SafeUrl::publicHost('192.168.1.10'))->toBeFalse()
            ->and(SafeUrl::publicHost('[::1]'))->toBeFalse();
    });

    it('un webhook guardado que apunta a la red interna no se envía', function () {
        $co = $this->company();
        $id = (string) \Illuminate\Support\Str::uuid();
        DB::table('webhook_endpoints')->insert(['id' => $id, 'tenant_id' => $co->tenant->id, 'url' => 'https://127.0.0.1/avisos', 'events' => json_encode(['*']), 'secret' => 'x', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        app()['env'] = 'production';
        \Illuminate\Support\Facades\Http::fake();

        expect(Webhooks::test(DB::table('webhook_endpoints')->find($id)))->toBeFalse();
        \Illuminate\Support\Facades\Http::assertNothingSent();
        expect(DB::table('webhook_deliveries')->where('webhook_id', $id)->value('error'))->toBe(SafeUrl::INTERNAL);
    });
});

describe('Archivos subidos', function () {
    it('un comprobante que dice ser imagen pero no lo es se rechaza', function () {
        expect(fn () => Uploads::assertBytes('<html><script>alert(1)</script>', 'png', 'voucher'))->toThrow(ValidationException::class)
            ->and(fn () => Uploads::assertBytes('%PDF-1.7 contenido', 'pdf', 'voucher'))->not->toThrow(ValidationException::class)
            ->and(Uploads::matches("RIFF\0\0\0\0WEBPVP8 ", 'webp'))->toBeTrue();
    });

    it('el punto de enganche del antivirus está apagado por defecto y bloquea lo infectado al encenderse', function () {
        expect(Uploads::enabled())->toBeFalse();

        Uploads::$scanner = fn () => 'infected';

        expect(fn () => Uploads::assertBytes("\x89PNG\r\n\x1a\nEICAR", 'png', 'voucher'))->toThrow(ValidationException::class, Uploads::INFECTED);
    });

    it('si el antivirus no responde, solo bloquea cuando así se configura', function () {
        Uploads::$scanner = fn () => 'error';

        expect(fn () => Uploads::assertClean('x', 'file'))->not->toThrow(ValidationException::class);

        config(['security.antivirus.block_when_unavailable' => true]);

        expect(fn () => Uploads::assertClean('x', 'file'))->toThrow(ValidationException::class, Uploads::UNAVAILABLE);
    });

    it('la extensión del archivo guardado sale del contenido, no del nombre', function () {
        $file = \Illuminate\Http\UploadedFile::fake()->image('foto.php.png');
        $renamed = new \Illuminate\Http\UploadedFile($file->getRealPath(), 'malo.php', 'image/png', null, true);

        expect(Uploads::extension($renamed))->toBe('png');
    });

    it('la ficha rechaza un adjunto con virus', function () {
        Uploads::$scanner = fn () => 'infected';

        expect(fn () => Uploads::assertFile(\Illuminate\Http\UploadedFile::fake()->image('a.png'), 'file'))->toThrow(ValidationException::class, Uploads::INFECTED);
    });
});

describe('Registros sin datos personales', function () {
    it('enmascara correos, teléfonos, documentos y valores de la base', function () {
        $text = PersonalData::mask('Falló para rosa.quispe@correo.test con celular +51 987 654 321, DNI 45678912 y RUC 20123456789. DETAIL: Key (email)=(rosa@x.test) already exists. name=Rosa');

        expect($text)->not->toContain('rosa.quispe@correo.test')
            ->not->toContain('987 654 321')
            ->not->toContain('45678912')
            ->not->toContain('20123456789')
            ->not->toContain('rosa@x.test')
            ->not->toContain('name=Rosa')
            ->toContain('[correo]')->toContain('[número]');
    });

    it('no confunde fechas, horas ni identificadores', function () {
        $text = PersonalData::mask('Cita 0b9f4c1e-1234-4abc-9def-123456789abc el 2026-12-01 10:00:00 en la línea 1234');

        expect($text)->toContain('0b9f4c1e-1234-4abc-9def-123456789abc')->toContain('2026-12-01 10:00:00')->toContain('1234');
    });

    it('un error de base de datos se guarda sin los valores de la consulta', function () {
        $error = new \Illuminate\Database\QueryException('pgsql', 'insert into customers (email, phone) values (?, ?)', ['ana@correo.test', '987654321'],
            new \PDOException("SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key\nDETAIL:  Key (email)=(ana@correo.test) already exists."));

        ErrorLogs::capture($error);

        $row = DB::table('error_logs')->latest('last_seen_at')->first();

        expect($row->message)->not->toContain('ana@correo.test')->not->toContain('987654321')->toContain('SQLSTATE[23505]')->toContain('insert into customers');
    });

    it('los errores de la web guardan la dirección sin parámetros', function () {
        $this->postJson('/api/client-errors', ['message' => 'Falló al guardar a luis@correo.test', 'url' => 'https://citas.test/clientes?email=luis@correo.test&dni=45678912'])->assertSuccessful();

        $row = DB::table('error_logs')->where('source', 'web')->first();

        expect($row->url)->toBe('/clientes')->and($row->message)->not->toContain('luis@correo.test');
    });

    it('el registro del servidor enmascara mensaje y excepción', function () {
        $record = new LogRecord(new \DateTimeImmutable(), 'local', Level::Error, 'No se pudo enviar a marta@correo.test', ['exception' => new \RuntimeException('Teléfono 987654321'), 'to' => 'marta@correo.test']);

        $clean = MaskPersonalData::clean($record);

        expect($clean->message)->not->toContain('987654321')
            ->and($clean->context['exception'])->toBeString()->not->toContain('987654321')
            ->and($clean->context['to'])->toBe('[correo]');
    });
});

describe('Marketing y exportaciones', function () {
    it('una promoción en cola no sale si el cliente retiró su consentimiento', function () {
        $co = $this->company();
        $customer = $this->customer($co->tenant);
        DB::table('customer_consents')->insert(['tenant_id' => $co->tenant->id, 'customer_id' => $customer->id, 'channel' => 'email', 'granted' => true, 'source' => 'portal', 'granted_at' => now()]);
        $message = (object) ['tenant_id' => $co->tenant->id, 'customer_id' => $customer->id, 'kind' => 'campaign'];

        expect(Messaging::marketingAllowed($message))->toBeTrue();

        DB::table('customer_consents')->where('customer_id', $customer->id)->update(['granted' => false, 'revoked_at' => now()]);

        expect(Messaging::marketingAllowed($message))->toBeFalse();
    });

    it('aceptar la política y cambiar avisos por SMS deja historial con fecha, origen e IP', function () {
        $co = $this->company();
        $customer = $this->customer($co->tenant);

        $this->as($customer)->withServerVariables(['REMOTE_ADDR' => '200.48.1.2'])->postJson('/api/portal/privacy/accept')->assertOk();
        $this->as($customer)->withServerVariables(['REMOTE_ADDR' => '200.48.1.2'])->putJson('/api/portal/consents', ['sms' => true])->assertOk();

        $events = DB::table('customer_consent_events')->where('customer_id', $customer->id)->get()->keyBy('channel');

        expect($events['data_processing']->ip_address ?? null)->toBe('200.48.1.2')
            ->and($events['data_processing']->source)->toBe('portal')
            ->and((bool) $events['sms']->granted)->toBeTrue();
    });

    it('pedir todos los datos de la empresa avisa a los demás administradores', function () {
        $co = $this->company();
        $admin = $this->staff($co, 'owner', null, 'Admin Dos');

        $this->as($co->owner)->postJson('/api/billing/exports')->assertStatus(202);

        expect(DB::table('user_notifications')->where('user_id', $admin->id)->where('type', 'customers.exported')->exists())->toBeTrue()
            ->and(DB::table('audit_events')->where('tenant_id', $co->tenant->id)->where('action', \App\Http\Controllers\Api\DataExportController::ACTION)->exists())->toBeTrue();
    });
});
