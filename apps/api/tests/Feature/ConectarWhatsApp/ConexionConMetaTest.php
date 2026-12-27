<?php

require_once __DIR__ . '/helpers.php';

use App\Support\Rls;
use App\Support\WhatsApp;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    cwFake($this);
    cwApp();
    $this->co = $this->company();
    $this->otra = $this->company();
});

it('conecta: cambia el código en el servidor, registra el número, recibe avisos y guarda el permiso cifrado', function () {
    $res = cwFinish($this, $this->co)->assertOk();
    $this->assertContrato($res->json(), 'canales', 'WhatsAppConnectionState');
    $res->assertJson(['state' => 'needs_card', 'connection' => 'embedded', 'display_phone' => '+51 987 111 222', 'needs_pin' => false]);
    $row = cwRow($this->co);
    $calls = collect($this->calls);

    expect($calls->pluck('path')->take(4)->all())->toBe(['oauth/access_token', CW_WABA . '/phone_numbers', CW_PHONE . '/register', CW_WABA . '/subscribed_apps'])
        ->and($calls->firstWhere('path', CW_WABA . '/subscribed_apps')['data']['override_callback_uri'])->toEndWith('/api/webhooks/whatsapp/' . $this->co->tenant->id)
        ->and($res->getContent())->not->toContain(CW_TOKEN)
        ->and($row->credentials)->not->toContain(CW_TOKEN)
        ->and($row->settings)->not->toContain(CW_TOKEN)
        ->and(WhatsApp::config($this->co->tenant->id)['token'])->toBe(CW_TOKEN)
        ->and(DB::table('whatsapp_signups')->whereNotNull('credentials')->count())->toBe(0)
        ->and(DB::table('integration_logs')->get()->toJson())->not->toContain(CW_TOKEN)->not->toContain(CW_SECRET);

    $this->as($this->co->owner)->getJson('/api/messaging/whatsapp')->assertOk()->assertJsonPath('config.connection', 'embedded')->assertJsonPath('config.token_saved', null)->assertDontSee(CW_TOKEN);
});

it('prueba 1: un pase usado, vencido, de otro negocio o de otra persona se rechaza', function () {
    $this->assertContrato($this->as($this->co->owner)->getJson('/api/integrations/whatsapp/signup')->assertOk()->json(), 'canales', 'WhatsAppSignup');
    $state = cwState($this, $this->co);
    cwFinish($this, $this->otra, ['state' => $state])->assertUnprocessable()->assertJsonValidationErrors('state');

    $gerente = $this->staff($this->co, 'owner');
    $this->as($gerente)->postJson('/api/integrations/whatsapp/signup', ['code' => 'x', 'waba_id' => CW_WABA, 'phone_number_id' => CW_PHONE, 'state' => $state])->assertUnprocessable();

    $this->travel(31)->minutes();
    cwFinish($this, $this->co, ['state' => $state])->assertUnprocessable()->assertJsonValidationErrors('state');
    $this->travelBack();

    expect($this->calls)->toBe([]);

    cwFinish($this, $this->co, ['state' => $state])->assertOk();
    cwFinish($this, $this->co, ['state' => $state])->assertUnprocessable()->assertJsonValidationErrors('state');
    cwFinish($this, $this->co, ['state' => 'inventado'])->assertUnprocessable();
});

it('prueba 2: un número o una cuenta que no son del permiso se rechazan', function () {
    cwFinish($this, $this->co, ['phone_number_id' => '123123123'])->assertUnprocessable()->assertJsonValidationErrors('phone_number_id');
    cwFinish($this, $this->co, ['waba_id' => '999999'])->assertUnprocessable()->assertJsonValidationErrors('waba_id');

    expect(cwRow($this->co))->toBeNull()
        ->and(collect($this->calls)->filter(fn ($c) => str_ends_with($c['path'], '/register')))->toBeEmpty();
});

it('prueba 3: un aviso con firma válida pero de otra cuenta se rechaza', function () {
    cwFinish($this, $this->co)->assertOk();

    cwTenantHook($this, $this->co, cwText('Hola'), '666')->assertForbidden();
    cwTenantHook($this, $this->co, cwText('Hola'), CW_WABA, CW_SECRET, '4444')->assertForbidden();
    cwTenantHook($this, $this->co, cwText('Hola'), CW_WABA, 'firma-falsa')->assertForbidden();
    expect(DB::table('whatsapp_messages')->count())->toBe(0);

    cwTenantHook($this, $this->co, cwText('Hola'))->assertOk();
    expect(DB::table('whatsapp_messages')->where('tenant_id', $this->co->tenant->id)->count())->toBeGreaterThan(0);
});

it('prueba 4: cerrar la ventana o fallar a la mitad no deja una conexión a medias ni rompe la que había', function () {
    cwState($this, $this->co);
    expect(cwRow($this->co))->toBeNull();
    $this->as($this->co->owner)->getJson('/api/integrations/whatsapp/state')->assertOk()->assertJson(['state' => 'disconnected']);

    cwManual($this, $this->co)->assertOk();
    $antes = (array) cwRow($this->co);
    $this->meta->subscribe = false;
    $res = cwFinish($this, $this->co)->assertUnprocessable();
    expect((array) cwRow($this->co))->toBe($antes)->and($res->getContent())->not->toContain(CW_TOKEN)
        ->and(DB::table('whatsapp_signups')->whereNotNull('credentials')->count())->toBe(0);

    $this->meta->exchange = false;
    cwFinish($this, $this->co)->assertUnprocessable();
    expect((array) cwRow($this->co))->toBe($antes);
});

it('prueba 5: una conexión hecha a mano sigue enviando y recibiendo igual', function () {
    cwManual($this, $this->co)->assertOk()->assertJsonPath('config.connection', 'manual')->assertJsonPath('config.verify_token', 'verificar-manual');

    $this->get("/api/webhooks/whatsapp/{$this->co->tenant->id}?hub_mode=subscribe&hub_verify_token=verificar-manual&hub_challenge=77")->assertOk()->assertSee('77');
    cwTenantHook($this, $this->co, cwText('Hola'), 'cualquiera', 'secreto-manual')->assertOk();
    expect(DB::table('whatsapp_messages')->where('tenant_id', $this->co->tenant->id)->count())->toBeGreaterThan(0);

    $this->as($this->co->owner)->postJson('/api/messaging/whatsapp/test', ['to' => '987654321'])->assertOk()->assertJson(['ok' => true]);
    $envio = collect($this->calls)->first(fn ($c) => str_ends_with($c['path'], '/messages'));
    expect($envio['path'])->toBe('1234567890/messages')->and($envio['auth'])->toBe('Bearer token-manual');
});

it('un número ya conectado a otro negocio no se puede conectar, ni con la ventana ni a mano', function () {
    cwFinish($this, $this->co)->assertOk();
    cwFinish($this, $this->otra)->assertStatus(409);
    cwManual($this, $this->otra, ['phone_number_id' => CW_PHONE])->assertStatus(409);

    expect(cwRow($this->otra))->toBeNull();
});

it('si el número ya tenía PIN lo pide, y solo queda conectado con el PIN correcto', function () {
    $this->meta->pin = '246810';
    cwFinish($this, $this->co)->assertOk()->assertJson(['state' => 'disconnected', 'needs_pin' => true]);
    expect(cwRow($this->co))->toBeNull();

    $this->as($this->co->owner)->postJson('/api/integrations/whatsapp/pin', ['pin' => '111111'])->assertUnprocessable()->assertJsonValidationErrors('pin');
    $this->postJson('/api/integrations/whatsapp/pin', ['pin' => '246810'])->assertOk()->assertJson(['state' => 'needs_card', 'needs_pin' => false]);
    expect(DB::table('whatsapp_signups')->whereNotNull('credentials')->count())->toBe(0);
});

it('un número ya activo o compartido con el celular no se vuelve a registrar', function () {
    $this->meta->numbers = [['id' => CW_PHONE, 'display_phone_number' => '+51 987 111 222', 'status' => 'CONNECTED', 'is_on_biz_app' => true, 'platform_type' => 'CLOUD_API']];
    cwFinish($this, $this->co, ['phone_number_id' => null])->assertOk();
    $paths = collect($this->calls)->pluck('path');

    expect($paths->filter(fn ($p) => str_ends_with($p, '/register')))->toBeEmpty()
        ->and($paths->filter(fn ($p) => str_ends_with($p, '/smb_app_data')))->toHaveCount(2);
});

it('la dirección de avisos se verifica con la clave de la conexión en curso', function () {
    cwFinish($this, $this->co)->assertOk();
    $sent = collect($this->calls)->firstWhere('path', CW_WABA . '/subscribed_apps')['data']['verify_token'];

    $this->get("/api/webhooks/whatsapp/{$this->co->tenant->id}?hub_mode=subscribe&hub_verify_token={$sent}&hub_challenge=99")->assertOk()->assertSee('99');
    $this->get("/api/webhooks/whatsapp/{$this->co->tenant->id}?hub_mode=subscribe&hub_verify_token=otra&hub_challenge=99")->assertForbidden();
    $this->get("/api/webhooks/whatsapp/{$this->otra->tenant->id}?hub_mode=subscribe&hub_verify_token={$sent}&hub_challenge=99")->assertNotFound();
});

it('guardar las plantillas no pierde la conexión con Meta, y desconectar avisa a Meta', function () {
    cwFinish($this, $this->co)->assertOk();
    $clave = cwRow($this->co)->credentials;
    $this->as($this->co->owner)->putJson('/api/messaging/whatsapp', ['provider' => 'cloud', 'templates' => ['reminder' => ['name' => 'mi_recordatorio', 'language' => 'es']]])->assertOk();

    expect(cwSettings($this->co))->toMatchArray(['connection' => 'embedded', 'phone_number_id' => CW_PHONE])
        ->and(cwRow($this->co)->credentials)->toBe($clave);

    $this->deleteJson('/api/messaging/whatsapp')->assertOk();
    expect(cwRow($this->co))->toBeNull()->and(collect($this->calls)->last())->toMatchArray(['method' => 'DELETE', 'path' => CW_WABA . '/subscribed_apps']);
});

it('apagada en la consola no abre conexiones y sin permiso tampoco', function () {
    cwApp(['active' => false]);
    $this->as($this->co->owner)->getJson('/api/integrations/whatsapp/signup')->assertUnprocessable();
    $this->getJson('/api/integrations/whatsapp/state')->assertOk()->assertJson(['available' => false]);
    cwApp();
    $this->as($this->staff($this->co, 'professional'))->getJson('/api/integrations/whatsapp/signup')->assertForbidden();
});

it('los intentos de un negocio no se ven desde otro', function () {
    cwState($this, $this->co);
    expect(DB::selectOne("select relrowsecurity as r from pg_class where relname = 'whatsapp_signups'")->r)->toBeTrue()
        ->and(DB::table('pg_policies')->where('tablename', 'whatsapp_signups')->exists())->toBeTrue();
});
