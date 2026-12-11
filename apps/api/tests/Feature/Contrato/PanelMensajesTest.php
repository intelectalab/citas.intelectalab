<?php

use App\Http\Controllers\Api\MessageController;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->travelTo(Carbon::parse('2026-11-20 10:30', 'America/Lima'));
    $this->as($this->co->owner);

    Http::fake(['https://graph.facebook.com/*' => fn (HttpRequest $request) => $request->method() === 'GET'
        ? Http::response(['display_phone_number' => '+51 999 888 777', 'verified_name' => 'Salón'], 200)
        : Http::response(['messages' => [['id' => 'wamid.' . Str::random(8)], ], 'id' => 'media-1'], 200)]);

    DB::table('tenant_integrations')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'kind' => 'email', 'provider' => 'simulated', 'mode' => 'simulated',
        'settings' => json_encode(['from_address' => 'hola@empresa.test', 'from_name' => 'Empresa']), 'status' => 'active',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->secreto = 'secreto-de-prueba';
    $this->putJson('/api/messaging/whatsapp', [
        'provider' => 'cloud', 'phone_number_id' => '1234567890', 'business_account_id' => '555',
        'token' => 'EAA-token-de-prueba', 'app_secret' => $this->secreto, 'verify_token' => 'verificar-123',
    ])->assertOk();

    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    DB::table('customers')->where('id', $this->clienta->id)->update(['phone' => '987654321', 'email' => 'lucia@cliente.test']);
    MessageController::saveConsents($this->co->tenant->id, $this->clienta->id, ['email' => true, 'whatsapp' => true], 'staff');
});

it('la bandeja de mensajes y sus acciones siguen el contrato', function () {
    $ahora = $this->postJson('/api/messages', ['customer_id' => $this->clienta->id, 'subject' => 'Hola', 'body' => 'Tus resultados están listos'])->assertCreated()->json();
    $this->assertContrato($ahora, 'mensajes', 'Message');

    $programado = $this->postJson('/api/messages', ['customer_id' => $this->clienta->id, 'subject' => 'Control', 'body' => 'Te toca tu control', 'scheduled_at' => '2026-11-22T09:00'])->assertCreated()->json();
    $this->assertContrato($this->putJson("/api/messages/{$programado['id']}", ['subject' => 'Control', 'body' => 'Te toca tu control', 'scheduled_at' => '2026-11-23T09:00'])->assertOk()->json(), 'mensajes', 'Message');
    $this->assertContrato($this->postJson("/api/messages/{$programado['id']}/cancel")->assertOk()->json(), 'mensajes', 'Message');

    DB::table('messages')->where('id', $ahora['id'])->update(['status' => 'failed', 'error' => 'Buzón lleno']);
    $this->assertContrato($this->postJson("/api/messages/{$ahora['id']}/retry")->assertOk()->json(), 'mensajes', 'Message');

    $this->assertContrato($this->postJson("/api/customers/{$this->clienta->id}/calls", ['outcome' => 'answered', 'note' => 'Confirmó su cita'])->assertCreated()->json(), 'mensajes', 'Message');
    $this->assertContrato($this->postJson('/api/messages/process')->assertOk()->json(), 'mensajes', 'ProcessResult');

    $bandeja = $this->getJson('/api/messages')->assertOk()->json();
    expect($bandeja['messages'])->not->toBeEmpty();
    $this->assertContrato($bandeja, 'mensajes', 'MessagesBoard');
    $this->assertContrato($this->getJson('/api/messages?customer_id=' . $this->clienta->id)->assertOk()->json(), 'mensajes', 'MessagesBoard');
});

it('la configuración de mensajes, la vista previa y los canales del cliente siguen el contrato', function () {
    $this->assertContrato($this->getJson('/api/messaging/settings')->assertOk()->json(), 'mensajes', 'MessagingSettingsData');
    $this->assertContrato($this->postJson('/api/messaging/preview', ['subject' => 'Hola [Nombre]', 'body' => 'Te esperamos', 'color' => '#3F768C'])->assertOk()->json(), 'mensajes', 'EmailPreview');
    $this->assertContrato($this->getJson("/api/customers/{$this->clienta->id}/channels")->assertOk()->json(), 'mensajes', 'CustomerChannels');
});

it('las conversaciones de WhatsApp siguen el contrato', function () {
    $payload = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => [
        'contacts' => [['wa_id' => '51987654321', 'profile' => ['name' => 'Lucía WA']]],
        'messages' => [['from' => '51987654321', 'id' => 'wamid.IN1', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'Hola, quiero una cita']]],
    ]]]]]]);
    $this->call('POST', "/api/webhooks/whatsapp/{$this->co->tenant->id}", [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $payload, $this->secreto),
    ], $payload)->assertOk();

    $bandeja = $this->getJson('/api/whatsapp/conversations')->assertOk()->json();
    expect($bandeja['conversations'])->toHaveCount(1);
    $this->assertContrato($bandeja, 'mensajes', 'WhatsAppInbox');
    $id = $bandeja['conversations'][0]['id'];

    $this->assertContrato($this->getJson("/api/whatsapp/conversations/{$id}")->assertOk()->json(), 'mensajes', 'WhatsAppThread');
    $respuesta = $this->postJson("/api/whatsapp/conversations/{$id}/reply", ['body' => 'Claro, ¿qué día?'])->assertOk()->json();
    expect($respuesta['messages'])->toHaveCount(2);
    $this->assertContrato($respuesta, 'mensajes', 'WhatsAppThread');
    $this->assertContrato($this->post("/api/whatsapp/conversations/{$id}/file", ['file' => UploadedFile::fake()->create('receta.pdf', 20, 'application/pdf')], ['Accept' => 'application/json'])->assertOk()->json(), 'mensajes', 'WhatsAppThread');
    DB::table('whatsapp_conversations')->where('id', $id)->update(['status' => 'needs_human', 'handoff_reason' => 'Pidió hablar con una persona']);
    $this->assertContrato($this->postJson("/api/whatsapp/conversations/{$id}/resolve")->assertOk()->json(), 'mensajes', 'WhatsAppThread');
});

it('el tablero y la prueba del recepcionista con IA siguen el contrato', function () {
    $this->assertContrato($this->getJson('/api/assistant/board')->assertOk()->json(), 'mensajes', 'AssistantBoard');
    $this->assertContrato($this->getJson('/api/assistant/board?days=7')->assertOk()->json(), 'mensajes', 'AssistantBoard');
    $this->assertContrato($this->postJson('/api/assistant/simulate', ['text' => 'Hola, ¿atienden el sábado?', 'customer_id' => $this->clienta->id])->assertOk()->json(), 'mensajes', 'AssistantSimulation');
    $this->assertContrato($this->postJson('/api/assistant/simulate', ['text' => 'Tengo fiebre y dolor de pecho'])->assertOk()->json(), 'mensajes', 'AssistantSimulation');
});

it('el contrato de mensajes está completo y sus rutas existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/mensajes.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});
