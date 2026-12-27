<?php

require_once __DIR__ . '/helpers.php';

use App\Http\Controllers\Api\MessageController;
use App\Support\WhatsApp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function cwState2(object $test): array
{
    return cwAs($test, $test->co->owner)->getJson('/api/integrations/whatsapp/state')->assertOk()->json();
}

function cwCampaign(object $test, string $status = 'sending'): array
{
    $campaign = (string) Str::uuid();
    DB::table('marketing_campaigns')->insert(['id' => $campaign, 'tenant_id' => $test->co->tenant->id, 'name' => 'Promo', 'channel' => 'whatsapp', 'status' => $status, 'stats' => json_encode(['total' => 1]), 'created_at' => now(), 'updated_at' => now()]);
    $message = (string) Str::uuid();
    DB::table('messages')->insert(['id' => $message, 'tenant_id' => $test->co->tenant->id, 'customer_id' => $test->clienta->id, 'channel' => 'whatsapp', 'kind' => 'campaign', 'to_address' => '51987654321', 'body' => 'Hola', 'status' => 'queued', 'entity_type' => 'campaign', 'entity_id' => $campaign, 'created_at' => now(), 'updated_at' => now()]);

    return [$campaign, $message];
}

function cwNotices(object $test, string $type): int
{
    return DB::table('user_notifications')->where('tenant_id', $test->co->tenant->id)->where('user_id', $test->co->owner->id)->where('type', $type)->count();
}

beforeEach(function () {
    cwFake($this);
    cwApp();
    $this->co = $this->company();
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    DB::table('customers')->where('id', $this->clienta->id)->update(['phone' => '987 654 321']);
    cwFinish($this, $this->co)->assertOk();
});

it('la tarjeta pasa de «falta tu tarjeta» a «listo» cuando llega la prueba', function () {
    expect(cwState2($this))->toMatchArray(['state' => 'needs_card', 'test_waiting' => false]);

    $this->postJson('/api/messaging/whatsapp/test', ['to' => '987654321'])->assertOk()->assertJson(['ok' => true]);
    $id = cwSettings($this->co)['test_message_id'];
    expect(cwState2($this))->toMatchArray(['state' => 'needs_card', 'test_waiting' => true]);

    cwTenantHook($this, $this->co, ['statuses' => [['id' => 'otro', 'status' => 'delivered']]])->assertOk();
    expect(cwState2($this)['state'])->toBe('needs_card');

    cwTenantHook($this, $this->co, ['statuses' => [['id' => $id, 'status' => 'delivered']]])->assertOk();
    $state = cwState2($this);
    expect($state)->toMatchArray(['state' => 'ready', 'test_waiting' => false])->and(collect($state['steps'])->pluck('done')->all())->toBe([true, true, true]);
});

it('prueba 6: sin pago se detiene la campaña, avisa una sola vez y el recordatorio sale por correo', function () {
    [$campaign, $message] = cwCampaign($this);
    $fallo = ['statuses' => [['id' => 'wamid.x', 'status' => 'failed', 'errors' => [['code' => 131042, 'title' => 'payment']]]]];

    cwTenantHook($this, $this->co, $fallo)->assertOk();
    cwTenantHook($this, $this->co, $fallo)->assertOk();

    $row = DB::table('marketing_campaigns')->where('id', $campaign)->first();
    expect($row->status)->toBe('blocked')
        ->and(json_decode($row->stats, true))->toMatchArray(['total' => 1])->toHaveKey('blocked')
        ->and(DB::table('messages')->where('id', $message)->value('status'))->toBe('not_sent')
        ->and(cwNotices($this, 'whatsapp.payment'))->toBe(1)
        ->and(cwState2($this)['state'])->toBe('needs_card');

    $this->as($this->co->owner)->putJson('/api/messaging/whatsapp/rules', ['channel' => 'whatsapp', 'consent' => 'required', 'assistant_enabled' => false])->assertOk();
    MessageController::saveConsents($this->co->tenant->id, $this->clienta->id, ['whatsapp' => true], 'staff');
    $servicio = $this->servicePriced($this->co->tenant, 80, 'Manicure');
    $this->book($this->co, $this->clienta, $servicio, $this->professional($this->co, 'Ana Torres'), $this->at($this->co->tenant))->assertCreated();

    expect(DB::table('messages')->where('tenant_id', $this->co->tenant->id)->where('kind', 'booking_confirmation')->pluck('channel')->all())->toBe(['email']);
});

it('un rechazo por pago al enviar la prueba pide la tarjeta, y al llegar la siguiente se recupera', function () {
    $this->meta->send = '131042';
    $this->as($this->co->owner)->postJson('/api/messaging/whatsapp/test', ['to' => '987654321'])->assertOk()->assertJson(['ok' => false]);
    expect(cwState2($this)['state'])->toBe('needs_card')->and(cwNotices($this, 'whatsapp.payment'))->toBe(1);

    $this->meta->send = null;
    $this->postJson('/api/messaging/whatsapp/test', ['to' => '987654321'])->assertOk()->assertJson(['ok' => true]);
    cwTenantHook($this, $this->co, ['statuses' => [['id' => cwSettings($this->co)['test_message_id'], 'status' => 'read']]])->assertOk();
    expect(cwState2($this)['state'])->toBe('ready');
});

it('desconectar desde Meta deja la tarjeta sin conectar, avisa una vez y conserva las conversaciones', function () {
    cwTenantHook($this, $this->co, cwText('Hola'))->assertOk();
    $mensajes = DB::table('whatsapp_messages')->count();
    $quitar = ['event' => 'PARTNER_REMOVED', 'waba_info' => ['waba_id' => CW_WABA, 'owner_business_id' => '1']];

    cwEvent($this, $quitar, 'account_update', '1')->assertOk()->assertJson(['handled' => 1]);
    cwEvent($this, $quitar, 'account_update', '1')->assertOk();

    expect(cwState2($this))->toMatchArray(['state' => 'disconnected', 'display_phone' => '+51 987 111 222'])
        ->and(WhatsApp::connected($this->co->tenant->id))->toBeFalse()
        ->and(cwNotices($this, 'whatsapp.disconnected'))->toBe(1)
        ->and(DB::table('whatsapp_messages')->count())->toBe($mensajes);

    cwFinish($this, $this->co)->assertOk()->assertJson(['state' => 'needs_card']);
    expect(WhatsApp::connected($this->co->tenant->id))->toBeTrue();
});

it('no se desconecta por un aviso de otra aplicación, viejo o sin firma', function () {
    cwEvent($this, ['event' => 'PARTNER_APP_UNINSTALLED', 'waba_info' => ['waba_id' => CW_WABA, 'partner_app_id' => '1']])->assertOk();
    cwHook($this, '/api/webhooks/platform/whatsapp', ['id' => CW_WABA, 'time' => now()->subHour()->timestamp, 'changes' => [['field' => 'account_update', 'value' => ['event' => 'ACCOUNT_DELETED']]]])->assertOk();
    cwHook($this, '/api/webhooks/platform/whatsapp', ['id' => CW_WABA, 'changes' => [['field' => 'account_update', 'value' => ['event' => 'ACCOUNT_DELETED']]]], 'mala')->assertStatus(401);
    cwEvent($this, ['event' => 'ACCOUNT_DELETED'], 'account_update', '666')->assertOk()->assertJson(['handled' => 0]);

    expect(cwState2($this)['state'])->toBe('needs_card');
});

it('Meta desactiva y reactiva la cuenta', function () {
    cwEvent($this, ['event' => 'DISABLED_UPDATE', 'ban_info' => ['waba_ban_state' => 'DISABLE']])->assertOk();
    expect(cwState2($this)['state'])->toBe('error')->and(WhatsApp::connected($this->co->tenant->id))->toBeFalse();
    cwEvent($this, ['event' => 'DISABLED_UPDATE', 'ban_info' => ['waba_ban_state' => 'REINSTATE']])->assertOk();
    expect(cwState2($this)['state'])->toBe('needs_card')->and(WhatsApp::connected($this->co->tenant->id))->toBeTrue();
});

it('la entrada de la plataforma se verifica con su propia clave', function () {
    $token = \App\Support\MetaApp::config()['verify_token'];
    $this->get("/api/webhooks/platform/whatsapp?hub_mode=subscribe&hub_verify_token={$token}&hub_challenge=55")->assertOk()->assertSee('55');
    $this->get('/api/webhooks/platform/whatsapp?hub_mode=subscribe&hub_verify_token=x&hub_challenge=55')->assertForbidden();
});
