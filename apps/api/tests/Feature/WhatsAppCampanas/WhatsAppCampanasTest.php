<?php

use App\Http\Controllers\Api\MessageController;
use App\Support\Messaging;
use App\Support\MessageQuota;
use App\Support\WhatsAppBrake;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

function wcAs(object $test, object $user): object
{
    \Tests\TestCase::forgetCaches();
    $user->unsetRelations();
    \Laravel\Sanctum\Sanctum::actingAs($user, ['*']);

    return $test;
}

function wcConnect(object $test, object $co): void
{
    wcAs($test, $co->owner)->putJson('/api/messaging/whatsapp', [
        'provider' => 'cloud', 'phone_number_id' => '1234567890', 'business_account_id' => '555',
        'token' => 'EAA-token-de-prueba', 'app_secret' => 'secreto', 'verify_token' => 'verificar-123',
        'templates' => ['booking_confirmation' => ['name' => 'cita_agendada', 'language' => 'es']],
    ])->assertOk();
}

function wcAdmin(): \App\Models\User
{
    return \App\Models\User::forceCreate([
        'id' => (string) Str::uuid(), 'first_name' => 'Ana', 'last_name' => 'Plataforma', 'email' => 'freno.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
}

function wcEmail(string $tenantId): void
{
    DB::table('tenant_integrations')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'kind' => 'email', 'provider' => 'simulated', 'mode' => 'simulated',
        'settings' => json_encode(['from_address' => 'citas@empresa.test', 'from_name' => 'Empresa']), 'status' => 'active',
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

function wcLimits(object $co, array $limits): void
{
    $planId = $co->tenant->activeSubscription->plan_id;
    $current = json_decode((string) DB::table('saas_plans')->where('id', $planId)->value('limits'), true) ?: [];
    DB::table('saas_plans')->where('id', $planId)->update(['limits' => json_encode(array_merge($current, $limits))]);
    $co->tenant->unsetRelations();
}

function wcClient(object $test, object $co, string $name, ?string $phone, bool $wa = true, bool $email = true, bool $avisos = false): object
{
    $customer = (fn () => $this->customer($co->tenant, $name, 'Prueba'))->call($test);
    DB::table('customers')->where('id', $customer->id)->update(['phone' => $phone]);
    MessageController::saveConsents($co->tenant->id, $customer->id, ['email' => $email, 'marketing' => $wa] + ($avisos ? ['whatsapp' => true] : []), 'staff');

    return $customer->refresh();
}

function wcPayload(array $extra = []): array
{
    return $extra + [
        'name' => 'Promo de noviembre', 'group' => 'all', 'channel' => 'whatsapp', 'send' => 'now',
        'wa_template' => 'promo_noviembre', 'wa_language' => 'es', 'wa_params' => ['Nombre', 'Empresa'],
    ];
}

beforeEach(function () {
    $this->co = $this->company();
    $this->sent = [];
    $test = $this;
    Http::fake(['https://graph.facebook.com/*' => function (HttpRequest $request) use ($test) {
        $test->sent[] = $request->data();

        return $request->method() === 'GET'
            ? Http::response(['display_phone_number' => '+51 999 888 777', 'verified_name' => 'Salón'], 200)
            : Http::response(['messages' => [['id' => 'wamid.C' . count($test->sent)]]], 200);
    }]);
});

it('la vista previa dice cuántos reciben por cada canal y por qué se excluye a los demás', function () {
    wcConnect($this, $this->co);
    wcEmail($this->co->tenant->id);
    wcClient($this, $this->co, 'Lucía', '987654321');
    wcClient($this, $this->co, 'Sin celular', null);
    wcClient($this, $this->co, 'Sin permiso', '987654322', false);
    $baja = wcClient($this, $this->co, 'De baja', '987654323');
    MessageController::saveConsents($this->co->tenant->id, $baja->id, ['email' => false, 'marketing' => false], 'unsubscribe');

    $res = wcAs($this, $this->co->owner)->postJson('/api/campaigns/audience', ['group' => 'all', 'channel' => 'both'])->assertOk();

    expect($res->json('channels.whatsapp'))->toMatchArray(['eligible' => 1, 'no_phone' => 1, 'no_consent' => 1, 'unsubscribed' => 1, 'not_connected' => 0])
        ->and($res->json('channels.email.eligible'))->toBe(2)
        ->and($res->json('channels.email.no_consent'))->toBe(1)
        ->and($res->json('eligible'))->toBe(3)
        ->and($res->json('quota.whatsapp.needed'))->toBe(1)
        ->and($res->json('quota.whatsapp.limit'))->toBeNull();
});

it('una campaña por WhatsApp sale con la plantilla aprobada y los datos de cada cliente', function () {
    wcConnect($this, $this->co);
    $lucia = wcClient($this, $this->co, 'Lucía', '987654321');
    wcClient($this, $this->co, 'Sin permiso', '987654322', false);

    $res = wcAs($this, $this->co->owner)->postJson('/api/campaigns', wcPayload())->assertCreated();
    Messaging::process($this->co->tenant->id);

    $post = collect($this->sent)->firstWhere('type', 'template');
    $recipients = DB::table('marketing_campaign_recipients')->where('marketing_campaign_id', $res->json('id'))->get();

    expect($res->json('channel'))->toBe('whatsapp')
        ->and($res->json('subject'))->toBe('')
        ->and($post['template']['name'])->toBe('promo_noviembre')
        ->and($post['template']['language']['code'])->toBe('es')
        ->and($post['template']['components'][0]['parameters'][0]['text'])->toBe('Lucía')
        ->and($post['to'])->toBe('51987654321')
        ->and($recipients->where('channel', 'whatsapp')->where('status', 'pending')->pluck('customer_id')->all())->toBe([$lucia->id])
        ->and($recipients->where('status', 'skipped')->first()->skip_reason)->toBe('No aceptó recibir promociones por WhatsApp.')
        ->and(DB::table('messages')->where('entity_id', $res->json('id'))->where('channel', 'whatsapp')->value('status'))->toBe('sent');

    $show = wcAs($this, $this->co->owner)->getJson('/api/campaigns/' . $res->json('id'))->assertOk();
    expect($show->json('results.sent'))->toBe(1)
        ->and($show->json('results.by_channel.whatsapp.sent'))->toBe(1)
        ->and(collect($show->json('recipients'))->firstWhere('state', 'sent')['channel'])->toBe('whatsapp');
});

it('con los dos canales cada cliente recibe un solo mensaje: WhatsApp, y correo si no tiene', function () {
    wcConnect($this, $this->co);
    wcEmail($this->co->tenant->id);
    wcClient($this, $this->co, 'Lucía', '987654321');
    wcClient($this, $this->co, 'Sin celular', null);

    $res = wcAs($this, $this->co->owner)->postJson('/api/campaigns', wcPayload(['channel' => 'both', 'subject' => 'Hola [Nombre]', 'body' => 'Te esperamos']))->assertCreated();
    Messaging::process($this->co->tenant->id);

    expect(DB::table('marketing_campaign_recipients')->where('marketing_campaign_id', $res->json('id'))->orderBy('channel')->pluck('channel')->all())->toBe(['email', 'whatsapp'])
        ->and(DB::table('messages')->where('entity_id', $res->json('id'))->orderBy('channel')->pluck('status')->all())->toBe(['simulated', 'sent']);
});

it('pide la plantilla y que WhatsApp esté conectado', function () {
    wcClient($this, $this->co, 'Lucía', '987654321');

    wcAs($this, $this->co->owner)->postJson('/api/campaigns', wcPayload(['wa_template' => '']))->assertJsonValidationErrors('wa_template');
    wcAs($this, $this->co->owner)->postJson('/api/campaigns', wcPayload(['wa_template' => 'Promo Nov']))->assertJsonValidationErrors('wa_template');
    wcAs($this, $this->co->owner)->postJson('/api/campaigns', wcPayload())
        ->assertJsonValidationErrors(['channel' => 'conecta WhatsApp']);
    wcAs($this, $this->co->owner)->postJson('/api/campaigns', wcPayload(['wa_params' => ['Cupón']]))->assertJsonValidationErrors('coupon_id');
});

it('el enlace de baja también saca al cliente de las campañas por WhatsApp', function () {
    wcConnect($this, $this->co);
    $lucia = wcClient($this, $this->co, 'Lucía', '987654321');
    wcClient($this, $this->co, 'Otra', '987654329');

    $res = wcAs($this, $this->co->owner)->postJson('/api/campaigns', wcPayload(['wa_params' => ['Nombre', 'Baja']]))->assertCreated();
    $recipient = DB::table('marketing_campaign_recipients')->where('marketing_campaign_id', $res->json('id'))->where('customer_id', $lucia->id)->first();

    expect(json_decode(DB::table('messages')->where('id', $recipient->message_id)->value('meta'), true)['vars']['2'])->toContain('/promociones/baja/' . $recipient->id);

    $this->getJson('/api/promotions/unsubscribe/' . $recipient->id)->assertOk()->assertJsonPath('unsubscribed', false);
    $this->postJson('/api/promotions/unsubscribe/' . $recipient->id)->assertOk();

    $audience = wcAs($this, $this->co->owner)->postJson('/api/campaigns/audience', ['group' => 'all', 'channel' => 'whatsapp'])->assertOk();
    expect($audience->json('channels.whatsapp.unsubscribed'))->toBe(1)
        ->and($audience->json('channels.whatsapp.eligible'))->toBe(1);
});

it('los números de WhatsApp que guarda el plan ya no frenan una campaña', function () {
    wcConnect($this, $this->co);
    wcLimits($this->co, ['whatsapp_month' => 1]);
    wcClient($this, $this->co, 'Lucía', '987654321');
    wcClient($this, $this->co, 'Rosa', '987654322');

    wcAs($this, $this->co->owner)->postJson('/api/campaigns', wcPayload())->assertCreated();
    Messaging::process($this->co->tenant->id);

    expect(WhatsAppBrake::usedToday($this->co->tenant))->toBe(2);
});

it('con el freno del día alcanzado, el resto de la promoción sale mañana y se avisa una sola vez al negocio y a la plataforma', function () {
    $platform = wcAdmin();
    wcConnect($this, $this->co);
    WhatsAppBrake::saveFor($this->co->tenant->id, 1);

    foreach (['Ana', 'Bea', 'Cata'] as $i => $name) {
        wcClient($this, $this->co, $name, '98765432' . $i);
    }

    $id = wcAs($this, $this->co->owner)->postJson('/api/campaigns', wcPayload())->assertCreated()->json('id');
    Messaging::process($this->co->tenant->id);
    Messaging::process($this->co->tenant->id);

    $rows = DB::table('messages')->where('entity_id', $id)->get();
    $waiting = $rows->where('status', 'scheduled');
    $tomorrow = now($this->co->tenant->zone())->addDay()->format('Y-m-d');

    expect(WhatsAppBrake::usedToday($this->co->tenant))->toBe(1)
        ->and($waiting)->toHaveCount(2)
        ->and($waiting->map(fn ($m) => \Illuminate\Support\Carbon::parse($m->scheduled_at)->setTimezone($this->co->tenant->zone())->format('Y-m-d'))->unique()->values()->all())->toBe([$tomorrow])
        ->and(DB::table('user_notifications')->where('user_id', $this->co->owner->id)->where('type', 'whatsapp.brake')->count())->toBe(1)
        ->and(DB::table('user_notifications')->where('user_id', $platform->id)->where('type', 'whatsapp.brake')->count())->toBe(1);

    $this->travelTo(now($this->co->tenant->zone())->addDay()->setTime(12, 0));
    Messaging::process($this->co->tenant->id);

    expect(DB::table('messages')->where('entity_id', $id)->whereIn('status', MessageQuota::SENT)->count())->toBe(2);
});

it('al revisar la campaña dice si no cabe toda en un día', function () {
    wcConnect($this, $this->co);
    WhatsAppBrake::saveFor($this->co->tenant->id, 1);
    wcClient($this, $this->co, 'Lucía', '987654321');
    wcClient($this, $this->co, 'Rosa', '987654322');

    expect(wcAs($this, $this->co->owner)->postJson('/api/campaigns/audience', ['group' => 'all', 'channel' => 'whatsapp'])->assertOk()->json('whatsapp_note'))->toContain('el resto sale desde mañana');
    WhatsAppBrake::saveFor($this->co->tenant->id, null);
    expect(wcAs($this, $this->co->owner)->postJson('/api/campaigns/audience', ['group' => 'all', 'channel' => 'whatsapp'])->assertOk()->json('whatsapp_note'))->toBeNull();
});

it('la consola cambia el freno para todos o para un solo negocio', function () {
    $admin = wcAdmin();
    $id = $this->co->tenant->id;
    expect(WhatsAppBrake::limit($id))->toBe(5000);

    wcAs($this, $admin)->putJson('/api/admin/whatsapp-brake', ['limit' => 3000])->assertOk()->assertJsonPath('limit', 3000);
    wcAs($this, $admin)->putJson("/api/admin/tenants/{$id}/whatsapp-brake", ['limit' => 9000])->assertOk()->assertJsonPath('exceptions.0.limit', 9000)->assertJsonPath('exceptions.0.used_today', 0);
    expect(WhatsAppBrake::limit($id))->toBe(9000)->and(WhatsAppBrake::limit((string) Str::uuid()))->toBe(3000);

    $this->assertContrato(wcAs($this, $admin)->getJson('/api/admin/whatsapp-brake')->assertOk()->json(), 'saldo', 'WhatsAppBrake');
    wcAs($this, $admin)->putJson("/api/admin/tenants/{$id}/whatsapp-brake", ['limit' => null])->assertOk()->assertJsonCount(0, 'exceptions');
    wcAs($this, $admin)->putJson('/api/admin/whatsapp-brake', ['limit' => 0])->assertUnprocessable();
    wcAs($this, $admin)->putJson('/api/admin/whatsapp-brake', ['limit' => null])->assertUnprocessable();
    wcAs($this, $this->co->owner)->putJson('/api/admin/whatsapp-brake', ['limit' => 1])->assertForbidden();

    expect(WhatsAppBrake::limit($id))->toBe(3000)
        ->and(DB::table('audit_events')->where('action', 'platform.whatsapp_brake_changed')->count())->toBe(3);
});

it('el tope de correos de campañas vacío no limita y con número sí', function () {
    wcEmail($this->co->tenant->id);
    wcClient($this, $this->co, 'Lucía', '987654321');
    wcClient($this, $this->co, 'Rosa', '987654322');
    $payload = ['name' => 'Correo', 'group' => 'all', 'channel' => 'email', 'send' => 'now', 'subject' => 'Hola', 'body' => 'Promo'];

    wcLimits($this->co, ['campaign_emails_month' => 1]);
    wcAs($this, $this->co->owner)->postJson('/api/campaigns', $payload)->assertJsonValidationErrors(['send' => 'correos de campañas']);

    wcLimits($this->co, ['campaign_emails_month' => null]);
    wcAs($this, $this->co->owner)->postJson('/api/campaigns', $payload)->assertCreated();
    Messaging::process($this->co->tenant->id);

    expect(MessageQuota::used($this->co->tenant, 'campaign_email'))->toBe(2);
});

it('un aviso automático por WhatsApp con el freno del día alcanzado sale por correo y lo dice', function () {
    wcConnect($this, $this->co);
    wcEmail($this->co->tenant->id);
    WhatsAppBrake::saveFor($this->co->tenant->id, 1);
    DB::table('messages')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'channel' => 'whatsapp', 'kind' => 'booking_confirmation', 'to_address' => '51987654321', 'body' => 'x', 'status' => 'sent', 'sent_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    $this->setRules($this->co->tenant, ['whatsapp.channel' => 'whatsapp']);
    $servicio = $this->servicePriced($this->co->tenant, 80, 'Manicure');
    DB::table('services')->where('id', $servicio->id)->update(['duration_minutes' => 60]);
    $ana = $this->professional($this->co, 'Ana Torres');
    $lucia = wcClient($this, $this->co, 'Lucía', '987654321', avisos: true);

    $this->book($this->co, $lucia, $servicio, $ana, $this->at($this->co->tenant))->assertCreated();
    Messaging::process($this->co->tenant->id);
    Messaging::process($this->co->tenant->id);

    $rows = DB::table('messages')->where('tenant_id', $this->co->tenant->id)->where('kind', 'booking_confirmation')->where('customer_id', $lucia->id)->get()->keyBy('channel');

    expect($rows['whatsapp']->status)->toBe('not_sent')
        ->and($rows['whatsapp']->error)->toContain('hoy ya salieron 1 mensajes')
        ->and($rows['whatsapp']->error)->toContain('Se envió por correo')
        ->and($rows['email']->status)->toBe('simulated')
        ->and(collect($this->sent)->where('type', 'template'))->toHaveCount(0);
});

it('los avisos automáticos por WhatsApp cuentan en el uso del mes y Tu plan lo muestra sin límite', function () {
    wcConnect($this, $this->co);
    $this->setRules($this->co->tenant, ['whatsapp.channel' => 'whatsapp']);
    $servicio = $this->servicePriced($this->co->tenant, 80, 'Manicure');
    DB::table('services')->where('id', $servicio->id)->update(['duration_minutes' => 60]);
    $ana = $this->professional($this->co, 'Ana Torres');
    $lucia = wcClient($this, $this->co, 'Lucía', '987654321', avisos: true);

    $this->book($this->co, $lucia, $servicio, $ana, $this->at($this->co->tenant))->assertCreated();
    Messaging::process($this->co->tenant->id);

    $usage = collect(wcAs($this, $this->co->owner)->getJson('/api/company')->assertOk()->json('usage'))->keyBy('key');

    expect($usage['whatsapp_month'])->toMatchArray(['used' => 1, 'limit' => null])
        ->and($usage['campaign_emails_month'])->toMatchArray(['used' => 0, 'limit' => null]);
});

it('las opciones de campañas traen los canales, los datos de la plantilla y el uso del plan', function () {
    $res = wcAs($this, $this->co->owner)->getJson('/api/campaigns/options')->assertOk();

    expect(collect($res->json('channels'))->pluck('key')->all())->toBe(['email', 'whatsapp', 'both'])
        ->and(collect($res->json('wa_variables'))->pluck('key')->all())->toContain('Nombre', 'Baja')
        ->and($res->json('whatsapp.state'))->toBe('none')
        ->and($res->json('quota.whatsapp.limit'))->toBeNull();
});

it('otra empresa no ve ni usa el tope de la primera', function () {
    wcConnect($this, $this->co);
    wcClient($this, $this->co, 'Lucía', '987654321');
    wcAs($this, $this->co->owner)->postJson('/api/campaigns', wcPayload())->assertCreated();
    Messaging::process($this->co->tenant->id);

    $otra = $this->company();

    expect(MessageQuota::used($this->co->tenant, 'whatsapp'))->toBe(1)
        ->and(MessageQuota::used($otra->tenant, 'whatsapp'))->toBe(0);
});
