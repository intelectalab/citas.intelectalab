<?php

use App\Support\EmailBounces;
use App\Support\Messaging;
use App\Support\PlatformMail;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

function crPlatformMail(): void
{
    DB::table('platform_integrations')->where('kind', 'email')->delete();
    DB::table('platform_integrations')->insert([
        'id' => (string) Str::uuid(), 'kind' => 'email', 'provider' => 'api', 'status' => 'active',
        'settings' => json_encode(['transport' => 'api', 'service' => 'brevo', 'from_address' => 'avisos@plataforma.test', 'from_name' => 'Plataforma', 'test_ok' => true]),
        'credentials' => Crypt::encryptString(json_encode(['password' => 'clave-plataforma'])),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    PlatformMail::forget();
}

function crOwnMail(object $co): void
{
    DB::table('tenant_integrations')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $co->tenant->id, 'kind' => 'email', 'provider' => 'api', 'mode' => 'production', 'status' => 'active',
        'settings' => json_encode(['transport' => 'api', 'service' => 'brevo', 'from_address' => 'hola@empresa.test', 'from_name' => 'Mi Empresa', 'reply_to' => 'respuestas@empresa.test']),
        'credentials' => Crypt::encryptString(json_encode(['password' => 'clave-empresa'])),
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

function crReminder(object $co, $customer): ?object
{
    return Messaging::store($co->tenant, [
        'kind' => 'reminder', 'customer' => $customer, 'subject' => 'Recordatorio de tu cita',
        'body' => '<p>Te esperamos mañana.</p>', 'dedupe_key' => 'prueba:' . Str::random(6), 'user' => null,
    ]);
}

beforeEach(function () {
    PlatformMail::forget();
    $this->co = $this->company();
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    DB::table('customers')->where('id', $this->clienta->id)->update(['email' => 'lucia@correo.test']);
    $this->clienta->refresh();
});

afterEach(fn () => PlatformMail::forget());

describe('avisos de rebote de Elastic Email', function () {
    it('anota el rebote definitivo y la queja, e ignora los rebotes pasajeros', function () {
        $url = '/api/webhooks/email/' . $this->co->tenant->id . '/' . EmailBounces::token($this->co->tenant->id);

        $this->postJson($url, ['transaction' => 't1', 'to' => 'NoExiste@Correo.test', 'status' => 'Error', 'category' => 'NoMailbox'])->assertOk()->assertJsonPath('saved', 1);
        $this->get($url . '?transaction=t2&to=queja@correo.test&status=AbuseReport&category=Unknown')->assertOk()->assertJsonPath('saved', 1);
        $this->postJson($url, ['transaction' => 't3', 'to' => 'lleno@correo.test', 'status' => 'Error', 'category' => 'Throttled'])->assertOk()->assertJsonPath('saved', 0);
        $this->postJson($url, ['transaction' => 't4', 'to' => 'leido@correo.test', 'status' => 'Opened'])->assertOk()->assertJsonPath('saved', 0);

        expect(DB::table('email_suppressions')->where('tenant_id', $this->co->tenant->id)->orderBy('email')->pluck('reason', 'email')->all())
            ->toBe(['noexiste@correo.test' => 'bounce', 'queja@correo.test' => 'complaint']);
    });

    it('la plataforma recibe los avisos de Elastic Email en su propia dirección', function () {
        $url = '/api/webhooks/email/platform/' . EmailBounces::token(null);

        $this->post($url, ['transaction' => 't1', 'to' => 'malo@correo.test', 'status' => 'Error', 'category' => 'DNSProblem'])->assertOk()->assertJsonPath('saved', 1);

        expect(EmailBounces::suppressed(null, 'malo@correo.test'))->toBeTrue();
    });
});

describe('correo de la plataforma como respaldo', function () {
    it('sin correo propio, el aviso sale por el de la plataforma con el nombre de la empresa', function () {
        $sent = [];
        Http::fake(['*/v3/smtp/email' => function (HttpRequest $request) use (&$sent) {
            $sent[] = ['key' => $request->header('api-key')[0] ?? null, 'body' => $request->data()];

            return Http::response(['messageId' => 'm1'], 201);
        }]);
        crPlatformMail();

        expect(Messaging::emailReady($this->co->tenant->id))->toBeTrue();
        $message = crReminder($this->co, $this->clienta);
        Messaging::process($this->co->tenant->id);

        $row = DB::table('messages')->where('id', $message->id)->first();
        expect($row->status)->toBe('sent')->and($row->provider)->toBe('platform')
            ->and($sent)->toHaveCount(1)
            ->and($sent[0]['key'])->toBe('clave-plataforma')
            ->and($sent[0]['body']['sender']['email'])->toBe('avisos@plataforma.test')
            ->and($sent[0]['body']['sender']['name'])->toBe(Messaging::companyName($this->co->tenant))
            ->and($sent[0]['body']['replyTo']['email'])->toBe($this->co->owner->email);

        $this->as($this->co->owner)->getJson('/api/messaging/settings')->assertOk()
            ->assertJsonPath('email.state', 'platform')
            ->assertJsonPath('email.backup.address', 'avisos@plataforma.test');
    });

    it('si el correo propio falla, el mismo aviso sale por el de la plataforma', function () {
        $sent = [];
        Http::fake(['*/v3/smtp/email' => function (HttpRequest $request) use (&$sent) {
            $key = $request->header('api-key')[0] ?? null;
            $sent[] = $key;

            return $key === 'clave-empresa' ? Http::response(['message' => 'Key not found'], 401) : Http::response(['messageId' => 'm2'], 201);
        }]);
        crPlatformMail();
        crOwnMail($this->co);

        $message = crReminder($this->co, $this->clienta);
        Messaging::process($this->co->tenant->id);

        $row = DB::table('messages')->where('id', $message->id)->first();
        expect($row->status)->toBe('sent')->and($row->provider)->toBe('platform')
            ->and($sent)->toBe(['clave-empresa', 'clave-plataforma']);

        $this->as($this->co->owner)->getJson('/api/messaging/settings')->assertOk()
            ->assertJsonPath('email.config.from_address', 'hola@empresa.test')
            ->assertJsonPath('email.backup.address', 'avisos@plataforma.test');
    });

    it('con el correo propio funcionando, sale por el suyo', function () {
        $sent = [];
        Http::fake(['*/v3/smtp/email' => function (HttpRequest $request) use (&$sent) {
            $sent[] = $request->header('api-key')[0] ?? null;

            return Http::response(['messageId' => 'm3'], 201);
        }]);
        crPlatformMail();
        crOwnMail($this->co);

        $message = crReminder($this->co, $this->clienta);
        Messaging::process($this->co->tenant->id);

        expect(DB::table('messages')->where('id', $message->id)->value('provider'))->toBe('smtp')->and($sent)->toBe(['clave-empresa']);
    });

    it('no usa el de la plataforma para una dirección que rebotó en la plataforma', function () {
        Http::fake(['*/v3/smtp/email' => Http::response(['messageId' => 'm4'], 201)]);
        crPlatformMail();
        EmailBounces::suppress(null, 'lucia@correo.test', 'bounce', 'elasticemail', null);

        $message = crReminder($this->co, $this->clienta);
        Messaging::process($this->co->tenant->id);

        expect(DB::table('messages')->where('id', $message->id)->value('status'))->toBe('not_sent');
        Http::assertNothingSent();
    });

    it('sin correo de la plataforma ni propio, sigue sin enviarse', function () {
        expect(Messaging::emailReady($this->co->tenant->id))->toBeFalse()
            ->and(crReminder($this->co, $this->clienta)->status)->toBe('not_sent');
    });
});

describe('dos configuraciones del correo de la plataforma', function () {
    it('guarda Elastic Email sin borrar el servidor propio y se puede volver al otro sin escribir la clave', function () {
        require_once __DIR__ . '/../Contrato/plataforma-helpers.php';
        $this->as(ctAdminPlataforma());

        $this->putJson('/api/admin/platform-mail', ['profile' => 'own', 'transport' => 'smtp', 'host' => 'mail.citas.test', 'port' => 465, 'security' => 'ssl', 'username' => 'avisos@citas.test', 'password' => 'clave-propia', 'from_address' => 'avisos@citas.test'])
            ->assertOk()->assertJsonPath('profile', 'own');
        PlatformMail::test('yo@correo.test');

        $elastic = $this->putJson('/api/admin/platform-mail', ['profile' => 'elasticemail', 'host' => 'otro.test', 'port' => 25, 'username' => 'notificaciones@citas.test', 'password' => 'clave-elastic', 'from_address' => 'notificaciones@citas.test', 'from_name' => 'Citas'])
            ->assertOk()->assertJsonPath('profile', 'elasticemail')->assertJsonPath('host', 'smtp.elasticemail.com')->assertJsonPath('port', 2525)->assertJsonPath('security', 'tls')->json();
        $this->assertContrato($elastic, 'plataforma', 'PlatformMail');

        expect(collect($elastic['profiles'])->where('saved', true)->pluck('key')->all())->toBe(['own', 'elasticemail'])
            ->and(PlatformMail::config()['password'])->toBe('clave-elastic')
            ->and(PlatformMail::config('own')['password'])->toBe('clave-propia');

        $this->putJson('/api/admin/platform-mail', ['profile' => 'own', 'transport' => 'smtp', 'host' => 'mail.citas.test', 'port' => 465, 'security' => 'ssl', 'username' => 'avisos@citas.test', 'from_address' => 'avisos@citas.test'])
            ->assertOk()->assertJsonPath('profile', 'own')->assertJsonPath('host', 'mail.citas.test')->assertJsonPath('has_password', true);
        expect(PlatformMail::config('elasticemail')['password'])->toBe('clave-elastic');

        $this->deleteJson('/api/admin/platform-mail?profile=own')->assertOk()->assertJsonPath('profile', 'elasticemail')->assertJsonPath('configured', true);
        $this->deleteJson('/api/admin/platform-mail?profile=elasticemail')->assertOk()->assertJsonPath('configured', false);
    });

    it('lee el correo guardado antes de este cambio como servidor propio', function () {
        DB::table('platform_integrations')->insert([
            'id' => (string) Str::uuid(), 'kind' => 'email', 'provider' => 'smtp', 'status' => 'active',
            'settings' => json_encode(['transport' => 'smtp', 'host' => 'mail.antes.test', 'port' => 465, 'security' => 'ssl', 'from_address' => 'avisos@antes.test', 'test_ok' => true]),
            'credentials' => Crypt::encryptString(json_encode(['password' => 'clave-antigua'])),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        PlatformMail::forget();

        expect(PlatformMail::active())->toBe('own')->and(PlatformMail::ready())->toBeTrue()
            ->and(PlatformMail::config()['password'])->toBe('clave-antigua');
    });
});
