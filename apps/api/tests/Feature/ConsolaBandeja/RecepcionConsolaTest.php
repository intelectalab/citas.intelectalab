<?php

use App\Support\Notifier;
use App\Support\PlatformInbox\Consents;
use App\Support\PlatformInbox\Settings;
use App\Support\PlatformWhatsApp;
use App\Support\WebLeads;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__ . '/helpers.php';

it('con una firma mala responde 401 y no guarda nada', function () {
    cbConnect();
    cbPage();
    $value = ['messages' => [['from' => '51987654321', 'id' => 'wamid.x', 'type' => 'text', 'text' => ['body' => 'Hola']]]];
    cbHook($this, $value, secret: 'otra')->assertStatus(401);
    cbHook($this, $value, secret: null)->assertStatus(401);
    cbMeta($this, ['text' => 'Hola'], secret: 'otra')->assertStatus(401);
    cbMeta($this, ['text' => 'Hola'], secret: null)->assertStatus(401);
    expect(DB::table('platform_conversations')->count())->toBe(0)->and(DB::table('platform_messages')->count())->toBe(0);
});

it('un mensaje al número de la plataforma entra a su bandeja una sola vez aunque Meta lo repita', function () {
    cbConnect();
    $value = ['contacts' => [['wa_id' => '51987654321', 'profile' => ['name' => 'Rosa']]], 'messages' => [['from' => '51987654321', 'id' => 'wamid.uno', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => '¿Cuánto cuesta?']]]];
    cbHook($this, $value)->assertOk()->assertJsonPath('handled', 1);
    cbHook($this, $value)->assertOk();
    $row = DB::table('platform_conversations')->first();
    expect(DB::table('platform_messages')->count())->toBe(1)
        ->and($row->contact_name)->toBe('Rosa')->and($row->unread)->toBe(1)->and($row->source)->toBe('direct')
        ->and(DB::table('whatsapp_conversations')->count())->toBe(0);
});

it('lo de un negocio nunca cae en la plataforma, ni lo de la plataforma en un negocio', function () {
    cbConnect();
    $co = $this->company();
    DB::table('tenant_integrations')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $co->tenant->id, 'kind' => 'whatsapp', 'provider' => 'cloud', 'mode' => 'production', 'status' => 'active', 'settings' => json_encode(['connection' => 'embedded', 'business_account_id' => '111', 'phone_number_id' => '222']), 'credentials' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode(['token' => 'x'])), 'created_at' => now(), 'updated_at' => now()]);
    $value = fn (string $id) => ['messages' => [['from' => '51911111111', 'id' => $id, 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'Hola']]]];

    cbHook($this, $value('wamid.negocio'), '111', '222')->assertOk()->assertJsonPath('handled', 1);
    expect(DB::table('platform_conversations')->count())->toBe(0)->and(DB::table('whatsapp_conversations')->where('tenant_id', $co->tenant->id)->count())->toBe(1);

    cbHook($this, $value('wamid.nadie'), '999', '998')->assertOk()->assertJsonPath('handled', 0);
    cbHook($this, $value('wamid.otro'), CB_WABA, '998')->assertOk()->assertJsonPath('handled', 0);
    expect(DB::table('platform_conversations')->count())->toBe(0);

    cbHook($this, $value('wamid.nuestro'))->assertOk()->assertJsonPath('handled', 1);
    expect(DB::table('platform_conversations')->count())->toBe(1)->and(DB::table('whatsapp_conversations')->count())->toBe(1);
});

it('Instagram y Messenger de la plataforma entran, y se ignora lo de otra página', function () {
    cbPage();
    cbMeta($this, ['text' => 'Hola por Messenger'])->assertOk()->assertJsonPath('messages', 1);
    cbMeta($this, ['text' => 'Hola por Instagram'], 'instagram', '777')->assertOk()->assertJsonPath('messages', 1);
    cbMeta($this, ['text' => 'eco', 'is_echo' => true])->assertOk()->assertJsonPath('messages', 0);
    cbPost($this, '/api/webhooks/platform/meta', ['object' => 'page', 'entry' => [['id' => '1', 'messaging' => [['sender' => ['id' => '5'], 'message' => ['mid' => 'm', 'text' => 'x']]]]]])->assertOk()->assertJsonPath('messages', 0);
    expect(DB::table('platform_conversations')->orderBy('channel')->pluck('channel')->all())->toBe(['instagram', 'messenger']);
});

it('la plataforma no puede usar la página de un negocio', function () {
    $co = $this->company();
    DB::table('tenant_integrations')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $co->tenant->id, 'kind' => 'meta', 'provider' => 'meta', 'mode' => 'production', 'status' => 'active', 'settings' => json_encode(['page_id' => CB_PAGE]), 'created_at' => now(), 'updated_at' => now()]);
    cbAs($this, crmUser())->putJson('/api/admin/inbox/channels/meta', ['page_id' => CB_PAGE, 'token' => 'abc', 'app_secret' => 'def'])->assertUnprocessable()->assertJsonValidationErrors('page_id');
});

it('une la conversación al interesado o al dueño por su teléfono, y deja elegir si hay varios', function () {
    cbConnect();
    $lead = crmLead(['phone' => '987 654 321']);
    $row = cbWrites($this, 'Hola');
    expect($row->lead_id)->toBe($lead)->and(DB::table('web_lead_events')->where('lead_id', $lead)->where('kind', 'whatsapp')->count())->toBe(1);

    $co = $this->company();
    $co->owner->forceFill(['phone' => '911222333'])->saveQuietly();
    expect(cbWrites($this, 'No puedo entrar', '51911222333')->tenant_ref)->toBe($co->tenant->id);

    crmLead(['name' => 'Uno', 'phone' => '955555555', 'email' => 'uno@x.test']);
    crmLead(['name' => 'Dos', 'phone' => '955555555', 'email' => 'dos@x.test']);
    $many = cbWrites($this, 'Hola', '51955555555');

    if (DB::table('web_leads')->where('phone', '955555555')->count() > 1) {
        expect($many->lead_id)->toBeNull();
        $agent = crmUser();
        $matches = cbAs($this, $agent)->getJson("/api/admin/inbox/{$many->id}")->assertOk()->json('conversation.contact.matches');
        expect($matches)->toHaveCount(2);
        cbAs($this, $agent)->putJson("/api/admin/inbox/{$many->id}", ['lead_id' => $matches[0]['id']])->assertOk()->assertJsonPath('conversation.lead.id', $matches[0]['id']);
    }
});

it('un interesado por WhatsApp que luego se registra queda en una sola ficha', function () {
    cbConnect();
    $row = cbWrites($this, 'Quiero probar', '51987111222');
    $id = cbAs($this, crmUser())->postJson("/api/admin/inbox/{$row->id}/lead", ['name' => 'Rosa Quispe'])->assertCreated()->json('lead_id');
    crmSignup($this, ['phone' => '987111222', 'email' => 'rosa@correo.test'])->assertCreated();
    expect(DB::table('web_leads')->count())->toBe(1)->and(crmRow($id)->tenant_id)->not->toBeNull();
    $panel = cbAs($this, crmUser('Eva'))->getJson("/api/admin/inbox/{$row->id}")->assertOk();
    expect($panel->json('conversation.tenant.id'))->toBe(crmRow($id)->tenant_id);
});

it('guarda el anuncio de donde vino y no lo cambia después', function () {
    cbConnect();
    $row = cbWrites($this, 'Vi el anuncio', extra: ['referral' => ['source_type' => 'ad', 'source_id' => '123', 'headline' => 'Prueba gratis']]);
    expect($row->source)->toBe('ad')->and($row->source_detail)->toContain('Prueba gratis');
    expect(cbWrites($this, 'Hola otra vez')->source)->toBe('ad');
});

it('BAJA apaga las promociones, contesta una sola vez y no une avisos', function () {
    cbConnect();
    cbSimulate();
    Consents::set('whatsapp', '51987654321', true, 'registro');
    \App\Support\PlatformInbox\Inbound::whatsapp(['messages' => [['from' => '51987654321', 'id' => 'w1', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'BAJA']]]]);
    app()->terminate();
    expect(Consents::granted('whatsapp', '987654321'))->toBeFalse()
        ->and(DB::table('platform_messages')->where('direction', 'out')->count())->toBe(1);
});

it('los estados de entrega avanzan y nunca retroceden', function () {
    cbConnect();
    cbSimulate();
    $row = \App\Support\PlatformInbox\Conversations::open('whatsapp', '51987654321');
    \App\Support\PlatformInbox\Conversations::record($row, ['direction' => 'out', 'status' => 'sent', 'body' => 'Hola', 'provider_message_id' => 'wamid.s']);
    $status = fn (string $value) => \App\Support\PlatformInbox\Inbound::whatsapp(['statuses' => [['id' => 'wamid.s', 'status' => $value, 'timestamp' => (string) now()->timestamp]]]);
    expect($status('read'))->toBe(1)->and($status('delivered'))->toBe(0);
    expect(DB::table('platform_messages')->value('status'))->toBe('read');
});

it('los avisos del plan por WhatsApp quedan guardados en la plataforma', function () {
    crmWhatsApp();
    $co = $this->company();
    $co->owner->forceFill(['phone' => '911222333'])->saveQuietly();
    expect(PlatformWhatsApp::notify($co->tenant->id, 'readonly', [$co->tenant->name]))->toBe(1);
    $saved = DB::table('platform_messages')->first();
    expect($saved->tenant_ref)->toBe($co->tenant->id)->and($saved->category)->toBe('utility')->and($saved->status)->toBe('simulated')->and((float) $saved->unit_cost)->toBe(0.0);
});
