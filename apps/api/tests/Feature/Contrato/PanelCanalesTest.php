<?php

use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::fake(['https://api.twilio.com/*' => Http::response(['sid' => 'AC123']), 'https://api.culqi.com/*' => Http::response(['data' => []])]);
    $this->co = $this->company(['modules_off' => []]);
    $this->as($this->co->owner);
});

it('WhatsApp, sus reglas y el asistente con IA siguen el contrato', function () {
    $this->assertContrato($this->getJson('/api/messaging/whatsapp')->assertOk()->json(), 'canales', 'WhatsAppSettings');
    $this->assertContrato($this->putJson('/api/messaging/whatsapp', ['provider' => 'simulated'])->assertOk()->json(), 'canales', 'WhatsAppResult');
    $this->assertContrato($this->getJson('/api/messaging/whatsapp/templates')->assertOk()->json(), 'canales', 'WhatsAppTemplates');
    $this->assertContrato($this->postJson('/api/messaging/whatsapp/test')->assertOk()->json(), 'canales', 'WhatsAppResult');
    $this->assertContrato($this->putJson('/api/messaging/whatsapp/rules', ['channel' => 'both', 'consent' => 'unless_revoked', 'assistant_enabled' => true, 'blocked_words' => 'receta, dosis', 'assistant_can_book' => true, 'assistant_handoff_minutes' => 30])->assertOk()->json(), 'canales', 'WhatsAppResult');
    $conectado = $this->getJson('/api/messaging/whatsapp')->assertOk()->json();
    expect($conectado['config']['provider'])->toBe('simulated');
    $this->assertContrato($conectado, 'canales', 'WhatsAppSettings');
    $this->assertContrato($conectado['assistant']['ai'], 'canales', 'AssistantAi');
    $this->assertContrato($this->deleteJson('/api/messaging/whatsapp')->assertOk()->json(), 'canales', 'WhatsAppResult');
});

it('el SMS, los rebotes de correo y la página de enlaces siguen el contrato', function () {
    $this->assertContrato($this->getJson('/api/integrations/sms')->assertOk()->json(), 'canales', 'SmsSettings');
    $this->assertContrato($this->putJson('/api/integrations/sms', ['provider' => 'twilio', 'key_id' => 'AC0123456789', 'secret' => 'token-secreto-1234', 'sender' => '+15551234567'])->assertOk()->json(), 'canales', 'SmsResult');
    $this->assertContrato($this->getJson('/api/integrations/sms')->assertOk()->json(), 'canales', 'SmsSettings');
    $this->assertContrato($this->deleteJson('/api/integrations/sms')->assertOk()->json(), 'canales', 'SmsResult');

    $this->assertContrato($this->getJson('/api/messaging/email/bounces')->assertOk()->json(), 'canales', 'EmailBounces');

    $this->assertContrato($this->getJson('/api/link-page')->assertOk()->json(), 'canales', 'LinkPage');
    $this->assertContrato($this->putJson('/api/link-page', ['enabled' => true, 'title' => 'Mi salón', 'show_promotions' => true])->assertOk()->json(), 'canales', 'LinkPage');
    $this->assertContrato($this->putJson('/api/link-page/channels', ['google_enabled' => false, 'ga4_id' => 'G-AB12CD34EF', 'meta_pixel_id' => '123456789012345'])->assertOk()->json(), 'canales', 'LinkPage');
});

it('la página de reservas sigue el contrato al leerla, guardarla, publicarla y cambiar su dirección', function () {
    $pagina = $this->getJson('/api/booking-page')->assertOk()->json();
    $this->assertContrato($pagina, 'canales', 'BookingPage');
    $this->assertContrato($this->putJson('/api/booking-page/publish', ['published' => false])->assertOk()->json(), 'canales', 'BookingPage');
    $this->assertContrato($this->putJson('/api/booking-page/slug', ['slug' => 'salon-rosa-' . strtolower(\Illuminate\Support\Str::random(4))])->assertOk()->json(), 'canales', 'BookingPage');
    $this->assertContrato($this->deleteJson('/api/booking-page/cover')->assertOk()->json(), 'canales', 'BookingPage');
});

it('pagos en línea, transferencias, avisos de la pasarela y facturación siguen el contrato', function () {
    $this->assertContrato($this->getJson('/api/integrations')->assertOk()->json(), 'canales', 'CompanyIntegrations');
    $this->assertContrato($this->putJson('/api/integrations/payments', ['provider' => 'culqi', 'public_key' => 'pk_test_abc', 'secret_key' => 'sk_test_abc'])->assertOk()->json(), 'canales', 'CompanyIntegrations');
    $this->assertContrato($this->getJson('/api/integrations')->assertOk()->json(), 'canales', 'CompanyIntegrations');
    $this->assertContrato($this->postJson('/api/integrations/payments/test', ['provider' => 'culqi'])->assertOk()->json(), 'canales', 'IntegrationTest');
    $this->assertContrato($this->getJson('/api/integrations/payment-webhooks')->assertOk()->json(), 'canales', 'GatewayWebhooks');

    $transferencia = $this->getJson('/api/integrations/transfer')->assertOk()->json();
    $this->assertContrato($transferencia, 'canales', 'TransferSettings');
    $config = ['enabled' => true, 'accounts' => [['bank' => 'BCP', 'holder' => 'Salón Rosa SAC', 'account_number' => '191-1234567-0-12', 'cci' => '00219100123456701255']]] + $transferencia['transfer'];
    $this->assertContrato($this->putJson('/api/integrations/transfer', $config)->assertOk()->json(), 'canales', 'TransferSaved');

    $png = 'data:image/png;base64,' . base64_encode(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
    $this->assertContrato($this->putJson('/api/payment-qr/yape', ['image' => $png, 'holder' => 'Rosa Quispe'])->assertOk()->json(), 'canales', 'PaymentQrSaved');
    $this->assertContrato($this->deleteJson('/api/payment-qr/yape')->assertOk()->json(), 'canales', 'PaymentQrSaved');

    $this->assertContrato($this->getJson('/api/integrations/invoicing')->assertOk()->json(), 'canales', 'Invoicing');
    $this->assertContrato($this->putJson('/api/integrations/invoicing', ['provider' => 'simulated'])->assertOk()->json(), 'canales', 'InvoicingResult');
    $this->assertContrato($this->postJson('/api/integrations/invoicing/test')->assertOk()->json(), 'canales', 'InvoicingResult');
});

it('el contrato de canales está completo y sus rutas existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/canales.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});
