<?php

use App\Models\User;
use App\Support\EmailBounces;
use App\Support\Messaging;
use App\Support\Sms;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

function icAdmin(): User
{
    return User::forceCreate([
        'id' => (string) Str::uuid(),
        'first_name' => 'Admin', 'last_name' => 'Plataforma', 'email' => 'ic.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
}

function icConsent(object $co, string $customerId, bool $granted = true): void
{
    DB::table('customer_consents')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $co->tenant->id, 'customer_id' => $customerId, 'channel' => 'sms',
        'granted' => $granted, 'source' => 'prueba', 'granted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
}

function icReminder(object $co, $customer): ?object
{
    return Messaging::store($co->tenant, [
        'kind' => 'reminder', 'customer' => $customer, 'subject' => 'Recordatorio de tu cita',
        'body' => '<p>Hola <b>Lucía</b>, te esperamos mañana a las 10:00.</p>', 'dedupe_key' => 'prueba:' . Str::random(6), 'user' => null,
    ]);
}

beforeEach(function () {
    Sms::forget();
    $this->co = $this->company();
    $plan = $this->co->tenant->activeSubscription->plan_id;
    DB::table('saas_plans')->where('id', $plan)->update(['limits' => DB::raw("limits || '{\"sms_month\": 500}'::jsonb")]);
    $this->co->tenant->unsetRelations();
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    DB::table('customers')->where('id', $this->clienta->id)->update(['phone' => '987654321', 'email' => null]);
    $this->clienta->refresh();
});

describe('SMS de respaldo', function () {
    it('conecta Twilio probando las credenciales y manda el aviso por SMS cuando no hay correo', function () {
        $sent = [];
        Http::fake(['https://api.twilio.com/*' => function (HttpRequest $request) use (&$sent) {
            if ($request->method() === 'POST') {
                $sent[] = $request->data();

                return Http::response(['sid' => 'SM123', 'status' => 'queued'], 201);
            }

            return Http::response(['sid' => 'AC123', 'status' => 'active']);
        }]);

        $this->as($this->co->owner)->putJson('/api/integrations/sms', ['provider' => 'twilio', 'key_id' => 'AC0123456789', 'secret' => 'token-secreto-1234', 'sender' => '+15551234567'])
            ->assertOk()->assertJsonPath('connected', true)->assertJsonPath('saved.secret', '••••••••1234');

        $row = DB::table('tenant_integrations')->where('tenant_id', $this->co->tenant->id)->where('kind', 'sms')->first();
        expect($row->credentials)->not->toContain('token-secreto');

        icConsent($this->co, $this->clienta->id);
        $message = icReminder($this->co, $this->clienta);

        expect($message->channel)->toBe('sms')->and($message->to_address)->toBe('+51987654321')->and($message->body)->toBe('Hola Lucía, te esperamos mañana a las 10:00.');

        Messaging::process($this->co->tenant->id);

        expect(DB::table('messages')->where('id', $message->id)->value('status'))->toBe('sent')
            ->and($sent)->toHaveCount(1)
            ->and($sent[0]['To'])->toBe('+51987654321')
            ->and($sent[0]['From'])->toBe('+15551234567');
    });

    it('no usa SMS sin el permiso del cliente ni para campañas', function () {
        Http::fake(['https://api.twilio.com/*' => Http::response(['sid' => 'AC123'])]);
        $this->as($this->co->owner)->putJson('/api/integrations/sms', ['provider' => 'twilio', 'key_id' => 'AC0123456789', 'secret' => 'token-secreto-1234', 'sender' => '+15551234567'])->assertOk();

        $message = icReminder($this->co, $this->clienta);
        expect($message->channel)->toBe('email')->and($message->status)->toBe('not_sent');

        icConsent($this->co, $this->clienta->id);
        $campaign = Messaging::store($this->co->tenant, ['kind' => 'campaign', 'customer' => $this->clienta, 'subject' => 'Promo', 'body' => 'Promo', 'dedupe_key' => null, 'user' => null]);
        expect($campaign->channel)->toBe('email');
    });

    it('firma con AWS para Amazon SNS y explica credenciales malas', function () {
        $auth = null;
        Http::fake(['https://sns.sa-east-1.amazonaws.com/*' => function (HttpRequest $request) use (&$auth) {
            $auth = $request->header('Authorization')[0] ?? '';

            return str_contains($request->body(), 'GetSMSAttributes') && str_contains($auth, 'AKIAMALA')
                ? Http::response('<ErrorResponse/>', 403)
                : Http::response('<PublishResponse><PublishResult><MessageId>abc</MessageId></PublishResult></PublishResponse>');
        }]);

        $this->as($this->co->owner)->putJson('/api/integrations/sms', ['provider' => 'sns', 'key_id' => 'AKIAMALA', 'secret' => 'secreto', 'region' => 'sa-east-1'])
            ->assertStatus(422)->assertJsonPath('errors.secret.0', 'Amazon SNS rechazó las credenciales: cópialas de nuevo desde su panel.');

        $this->as($this->co->owner)->putJson('/api/integrations/sms', ['provider' => 'sns', 'key_id' => 'AKIABUENA', 'secret' => 'secreto', 'region' => 'sa-east-1'])->assertOk();
        expect($auth)->toContain('/sa-east-1/sns/aws4_request');

        $this->as($this->co->owner)->postJson('/api/integrations/sms/test')->assertOk()->assertJsonPath('ok', true);
    });

    it('solo la dueña o quien edita la configuración conecta el SMS', function () {
        $recepcion = $this->staff($this->co, 'reception');
        $this->as($recepcion)->putJson('/api/integrations/sms', ['provider' => 'twilio', 'key_id' => 'AC1', 'secret' => 'x', 'sender' => '+15551234567'])->assertForbidden();
    });
});

describe('rebotes y quejas de correo', function () {
    it('confirma la suscripción de Amazon SNS solo si la dirección es de Amazon', function () {
        Http::fake(['https://sns.sa-east-1.amazonaws.com/*' => Http::response('<ConfirmSubscriptionResponse/>')]);
        $url = '/api/webhooks/email/' . $this->co->tenant->id . '/' . EmailBounces::token($this->co->tenant->id);

        $this->postJson($url, ['Type' => 'SubscriptionConfirmation', 'TopicArn' => 'arn:aws:sns:sa-east-1:1:rebotes', 'SubscribeURL' => 'https://sns.sa-east-1.amazonaws.com/?Action=ConfirmSubscription&Token=abc'])
            ->assertOk()->assertJsonPath('confirmed', true);
        $this->postJson($url, ['Type' => 'SubscriptionConfirmation', 'TopicArn' => 'arn:x', 'SubscribeURL' => 'https://atacante.test/robar'])
            ->assertOk()->assertJsonPath('confirmed', false);

        Http::assertSentCount(1);
    });

    it('anota el rebote de SES y ya no le escribe a ese correo, y pasa al SMS si puede', function () {
        Http::fake(['https://api.twilio.com/*' => Http::response(['sid' => 'AC123'])]);
        DB::table('customers')->where('id', $this->clienta->id)->update(['email' => 'Lucia@Correo.test']);
        $this->clienta->refresh();
        DB::table('tenant_integrations')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'kind' => 'email', 'provider' => 'simulated', 'mode' => 'simulated',
            'settings' => json_encode(['provider' => 'simulated']), 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $url = '/api/webhooks/email/' . $this->co->tenant->id . '/' . EmailBounces::token($this->co->tenant->id);
        $this->postJson($url, ['Type' => 'Notification', 'TopicArn' => 'arn:x', 'Message' => json_encode([
            'notificationType' => 'Bounce', 'bounce' => ['bounceType' => 'Permanent', 'bouncedRecipients' => [['emailAddress' => 'lucia@correo.test', 'diagnosticCode' => 'smtp; 550 no existe']]],
        ])])->assertOk()->assertJsonPath('saved', 1);

        $first = icReminder($this->co, $this->clienta);
        expect($first->status)->toBe('not_sent')->and($first->error)->toBe(EmailBounces::NOT_SENT);

        $this->as($this->co->owner)->putJson('/api/integrations/sms', ['provider' => 'twilio', 'key_id' => 'AC0123456789', 'secret' => 'token-secreto-1234', 'sender' => '+15551234567'])->assertOk();
        icConsent($this->co, $this->clienta->id);
        expect(icReminder($this->co, $this->clienta)->channel)->toBe('sms');
    });

    it('entiende los avisos de Resend y de Brevo y rechaza una dirección falsa', function () {
        $url = '/api/webhooks/email/' . $this->co->tenant->id . '/' . EmailBounces::token($this->co->tenant->id);

        $this->postJson($url, ['type' => 'email.complained', 'data' => ['to' => ['queja@correo.test']]])->assertOk()->assertJsonPath('saved', 1);
        $this->postJson($url, ['event' => 'hard_bounce', 'email' => 'rebote@correo.test', 'reason' => 'mailbox not found'])->assertOk()->assertJsonPath('saved', 1);
        $this->postJson($url, ['event' => 'delivered', 'email' => 'bien@correo.test'])->assertOk()->assertJsonPath('saved', 0);
        $this->postJson('/api/webhooks/email/' . $this->co->tenant->id . '/clave-falsa', ['event' => 'hard_bounce', 'email' => 'x@correo.test'])->assertNotFound();

        expect(DB::table('email_suppressions')->where('tenant_id', $this->co->tenant->id)->pluck('reason', 'email')->all())
            ->toBe(['queja@correo.test' => 'complaint', 'rebote@correo.test' => 'bounce']);
    });

    it('la empresa ve su lista de rebotes con la dirección a registrar y puede quitar uno; otra empresa no', function () {
        EmailBounces::suppress($this->co->tenant->id, 'rebote@correo.test', 'bounce', 'ses', null);
        $res = $this->as($this->co->owner)->getJson('/api/messaging/email/bounces')->assertOk()->assertJsonPath('items.0.email', 'rebote@correo.test');
        expect($res->json('url'))->toContain('/api/webhooks/email/' . $this->co->tenant->id . '/');

        $id = $res->json('items.0.id');
        $otra = $this->company();
        $this->as($otra->owner)->deleteJson("/api/messaging/email/bounces/{$id}")->assertNotFound();
        $this->as($this->co->owner)->deleteJson("/api/messaging/email/bounces/{$id}")->assertOk()->assertJsonCount(0, 'items');
    });
});

describe('estado de integraciones en la consola', function () {
    it('lista cada proveedor de la plataforma y el resumen por empresa sin mostrar claves', function () {
        DB::table('platform_integrations')->insert([
            'id' => (string) Str::uuid(), 'kind' => 'ai', 'provider' => 'anthropic', 'mode' => 'production',
            'credentials' => Crypt::encryptString(json_encode(['api_key' => 'sk-ant-secreta-9999'])), 'settings' => json_encode([]), 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('platform_integration_logs')->insert(['id' => (string) Str::uuid(), 'kind' => 'ai', 'provider' => 'anthropic', 'action' => 'test', 'ok' => false, 'message' => 'Claude rechazó la clave.', 'created_at' => now()]);
        DB::table('tenant_integrations')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'kind' => 'sms', 'provider' => 'twilio', 'mode' => 'production',
            'settings' => json_encode(['key_id' => 'AC1', 'sender' => '+1555']), 'credentials' => Crypt::encryptString(json_encode(['secret' => 'token-secreto-1234'])), 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $res = $this->as(icAdmin())->getJson('/api/admin/integrations/status')->assertOk();
        $platform = collect($res->json('platform'))->keyBy('key');
        $tenants = collect($res->json('tenants'))->keyBy('kind');

        expect($platform['ai']['state'])->toBe('error')->and($platform['ai']['detail'])->toBe('Claude rechazó la clave.')
            ->and($platform['captcha']['state'])->toBe('off')
            ->and($platform->keys()->all())->toContain('email', 'payments', 'invoicing', 'whatsapp', 'storage', 'monitoring', 'google_reserve')
            ->and($tenants['sms']['on'])->toBeGreaterThanOrEqual(1)
            ->and($tenants['sms']['providers'][0]['provider'])->toBe('Twilio')
            ->and($res->getContent())->not->toContain('sk-ant-secreta')->not->toContain('token-secreto');

        $this->as($this->co->owner)->getJson('/api/admin/integrations/status')->assertForbidden();
    });
});

describe('archivos en la nube', function () {
    it('sin claves de S3 los archivos quedan en el servidor; con claves van al bucket', function () {
        expect(\App\Support\Files::cloud())->toBeFalse()->and(\App\Support\Files::name())->toBe('local');

        config(['filesystems.default' => 's3', 'filesystems.disks.s3.key' => 'AKIAPRUEBA', 'filesystems.disks.s3.secret' => 'secreto', 'filesystems.disks.s3.bucket' => 'agenda-privado', 'filesystems.disks.s3.region' => 'sa-east-1']);
        \Illuminate\Support\Facades\Storage::fake('s3');
        \Illuminate\Support\Facades\Storage::fake('local');

        expect(\App\Support\Files::cloud())->toBeTrue();

        $co = $this->company(['business' => 'medical']);
        $servicio = $this->servicePriced($co->tenant, 120, 'Consulta');
        $doctora = $this->professional($co, 'Elena Ruiz');
        $paciente = $this->customer($co->tenant, 'Mario', 'Salas');
        $plantilla = (string) Str::uuid();
        DB::table('record_templates')->insert(['id' => $plantilla, 'tenant_id' => $co->tenant->id, 'name' => 'Consulta', 'fields' => json_encode([['key' => 'motivo', 'label' => 'Motivo', 'type' => 'textarea', 'required' => false]])]);
        DB::table('record_template_services')->insert(['tenant_id' => $co->tenant->id, 'record_template_id' => $plantilla, 'service_id' => $servicio->id]);
        $cita = $this->book($co, $paciente, $servicio, $doctora, $this->at($co->tenant, '09:00'))->assertCreated()->json('id');
        $ficha = $this->as($doctora->user)->putJson("/api/appointments/{$cita}/record", ['data' => ['motivo' => 'Control']])->assertOk()->json('id');

        $this->as($doctora->user)->post("/api/care-records/{$ficha}/files", ['file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('resultado.pdf', "%PDF-1.4\nprueba")], ['Accept' => 'application/json'])->assertCreated();

        $path = DB::table('care_record_files')->where('care_record_id', $ficha)->value('path');
        \Illuminate\Support\Facades\Storage::disk('s3')->assertExists($path);
        \Illuminate\Support\Facades\Storage::disk('local')->assertMissing($path);

        $res = $this->as(icAdmin())->getJson('/api/admin/integrations/status')->assertOk();
        expect(collect($res->json('platform'))->firstWhere('key', 'storage')['state'])->toBe('on');
    });
});
