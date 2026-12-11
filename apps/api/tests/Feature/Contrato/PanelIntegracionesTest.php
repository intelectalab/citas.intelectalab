<?php

use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/plataforma-helpers.php';

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->pro = $this->professional($this->co, 'Carla Ríos');
    $this->as($this->co->owner);
    $this->gancho = 'https://sistema.ejemplo.test/avisos';
});

it('las claves de la API siguen el contrato al ver, crear y revocar', function () {
    $this->assertContrato($this->getJson('/api/integrations/api')->assertOk()->json(), 'integraciones', 'ApiOverview');

    $clave = $this->postJson('/api/integrations/api/keys', ['name' => 'Página web', 'scopes' => ['appointments' => 'write', 'customers' => 'read', 'services' => 'none']])->assertCreated()->json();
    $this->assertContrato($clave, 'integraciones', 'ApiKeyCreated');
    $this->assertContrato($this->postJson("/api/integrations/api/keys/{$clave['key']['id']}/revoke")->assertOk()->json(), 'integraciones', 'ApiKeyRevoked');

    $resumen = $this->getJson('/api/integrations/api')->assertOk()->json();
    expect($resumen['keys'])->toHaveCount(1);
    $this->assertContrato($resumen, 'integraciones', 'ApiOverviewResponse');
});

it('los webhooks y sus envíos siguen el contrato', function () {
    Http::fake([$this->gancho => Http::response('', 200)]);

    $gancho = $this->postJson('/api/integrations/api/webhooks', ['url' => $this->gancho, 'events' => ['appointment.created'], 'description' => 'Contabilidad'])->assertCreated()->json();
    $this->assertContrato($gancho, 'integraciones', 'WebhookCreated');
    $id = $gancho['webhook']['id'];

    $this->assertContrato($this->postJson("/api/integrations/api/webhooks/{$id}/test")->assertOk()->json(), 'integraciones', 'WebhookTested');
    $this->assertContrato($this->putJson("/api/integrations/api/webhooks/{$id}", ['url' => $this->gancho, 'events' => ['appointment.created', 'appointment.cancelled'], 'active' => false])->assertOk()->json(), 'integraciones', 'WebhookSaved');
    $this->assertContrato($this->postJson("/api/integrations/api/webhooks/{$id}/secret")->assertOk()->json(), 'integraciones', 'WebhookSecret');

    $envios = $this->getJson("/api/integrations/api/webhooks/{$id}/deliveries")->assertOk()->json();
    expect($envios['deliveries'])->not->toBeEmpty();
    $this->assertContrato($envios, 'integraciones', 'WebhookDeliveries');
    $this->assertContrato($this->getJson('/api/integrations/api')->assertOk()->json(), 'integraciones', 'ApiOverview');

    $envio = $envios['deliveries'][0]['id'];
    $this->assertContrato($this->postJson("/api/integrations/api/webhooks/{$id}/deliveries/{$envio}/resend")->assertOk()->json(), 'integraciones', 'DeliveryResent');
    $this->assertContrato($this->deleteJson("/api/integrations/api/webhooks/{$id}")->assertOk()->json(), 'integraciones', 'Message');
});

it('los enlaces de calendario siguen el contrato', function () {
    $this->assertContrato($this->getJson('/api/integrations/api/calendars')->assertOk()->json(), 'integraciones', 'CalendarPayload');

    $nuevo = $this->postJson('/api/integrations/api/calendars', ['professional_id' => $this->pro->id])->assertCreated()->json();
    $this->assertContrato($nuevo, 'integraciones', 'CalendarFeedSaved');
    $this->assertContrato($this->postJson('/api/integrations/api/calendars', ['branch_id' => $this->co->branch->id])->assertCreated()->json(), 'integraciones', 'CalendarFeedSaved');
    $this->assertContrato($this->putJson("/api/integrations/api/calendars/{$nuevo['feed']['id']}", ['detail' => 'full'])->assertOk()->json(), 'integraciones', 'CalendarFeedSaved');
    $this->assertContrato($this->postJson('/api/integrations/api/calendars', ['professional_id' => $this->pro->id])->assertOk()->json(), 'integraciones', 'CalendarFeedSaved');

    $calendarios = $this->getJson('/api/integrations/api/calendars')->assertOk()->json();
    expect(collect($calendarios['professionals'])->firstWhere('id', $this->pro->id)['feed'])->not->toBeNull();
    $this->assertContrato($calendarios, 'integraciones', 'CalendarPayload');
    $this->assertContrato($this->deleteJson("/api/integrations/api/calendars/{$nuevo['feed']['id']}")->assertOk()->json(), 'integraciones', 'Message');
});

it('el contrato de integraciones está completo y sus rutas existen', function () {
    ctRutasDelContrato('integraciones');
});
