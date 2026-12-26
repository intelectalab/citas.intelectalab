<?php

use App\Http\Controllers\Api\MessageController;
use Illuminate\Http\Client\Request as HttpRequest;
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
        : Http::response(['messages' => [['id' => 'wamid.' . Str::random(8)]]], 200)]);

    DB::table('tenant_integrations')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'kind' => 'email', 'provider' => 'simulated', 'mode' => 'simulated',
        'settings' => json_encode(['from_address' => 'hola@empresa.test', 'from_name' => 'Empresa']), 'status' => 'active',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->putJson('/api/messaging/whatsapp', [
        'provider' => 'cloud', 'phone_number_id' => '1234567890', 'business_account_id' => '555',
        'token' => 'EAA-token-de-prueba', 'app_secret' => 'secreto', 'verify_token' => 'verificar-123',
        'templates' => ['booking_confirmation' => ['name' => 'cita_agendada', 'language' => 'es']],
    ])->assertOk();

    foreach ([['Lucía', '987654321', 'lucia@cliente.test'], ['Rosa', null, 'rosa@cliente.test'], ['Ana', '987111222', null]] as [$nombre, $celular, $correo]) {
        $cliente = $this->customer($this->co->tenant, $nombre, 'Prueba');
        DB::table('customers')->where('id', $cliente->id)->update(['phone' => $celular, 'email' => $correo]);
        MessageController::saveConsents($this->co->tenant->id, $cliente->id, ['email' => true, 'whatsapp' => true, 'marketing' => true], 'staff');
    }
    $this->cupon = (string) Str::uuid();
    DB::table('coupons')->insert(['id' => $this->cupon, 'tenant_id' => $this->co->tenant->id, 'code' => 'PROMO10', 'discount_type' => 'percent', 'discount_value' => 10]);
});

it('la lista, las opciones, los grupos y el público siguen el contrato', function () {
    $this->assertContrato($this->getJson('/api/campaigns/options')->assertOk()->json(), 'campanas', 'CampaignOptions');
    $this->assertContrato($this->getJson('/api/campaigns/segments')->assertOk()->json(), 'campanas', 'SegmentsList');

    foreach (['email', 'whatsapp', 'both'] as $canal) {
        $publico = $this->postJson('/api/campaigns/audience', ['group' => 'all', 'channel' => $canal])->assertOk()->json();
        expect($publico['total'])->toBe(3);
        $this->assertContrato($publico, 'campanas', 'Audience');
    }

    $this->postJson('/api/campaigns', ['name' => 'Borrador', 'group' => 'all', 'send' => 'draft'])->assertCreated();
    $lista = $this->getJson('/api/campaigns')->assertOk()->json();
    expect($lista['campaigns'])->toHaveCount(1);
    $this->assertContrato($lista, 'campanas', 'CampaignList');
});

it('crear, cambiar, cancelar y ver una campaña enviada por los dos canales siguen el contrato', function () {
    $programada = $this->postJson('/api/campaigns', ['name' => 'Para mañana', 'group' => 'all', 'subject' => 'Hola [Nombre]', 'body' => 'Te esperamos', 'send' => 'scheduled', 'scheduled_at' => '2026-11-21T09:00'])->assertCreated()->json();
    $this->assertContrato($programada, 'campanas', 'Campaign');
    $this->assertContrato($this->putJson("/api/campaigns/{$programada['id']}", ['name' => 'Para pasado', 'group' => 'all', 'subject' => 'Hola', 'body' => 'Te esperamos', 'coupon_id' => $this->cupon, 'send' => 'scheduled', 'scheduled_at' => '2026-11-22T09:00'])->assertOk()->json(), 'campanas', 'Campaign');
    $this->assertContrato($this->postJson("/api/campaigns/{$programada['id']}/cancel")->assertOk()->json(), 'campanas', 'Campaign');

    $enviada = $this->postJson('/api/campaigns', [
        'name' => 'Promo', 'group' => 'all', 'channel' => 'both', 'subject' => 'Promo [Nombre]', 'body' => 'Usa [Cupón]', 'coupon_id' => $this->cupon, 'send' => 'now',
        'wa_template' => 'promo_noviembre', 'wa_language' => 'es', 'wa_params' => ['Nombre'],
    ])->assertCreated()->json();
    $this->assertContrato($enviada, 'campanas', 'Campaign');

    $detalle = $this->getJson("/api/campaigns/{$enviada['id']}")->assertOk()->json();
    expect($detalle['recipients'])->not->toBeEmpty()
        ->and($detalle['results'])->not->toBeNull();
    $this->assertContrato($detalle, 'campanas', 'CampaignDetail');
});

it('la página pública para dejar de recibir promociones sigue el contrato', function () {
    $enviada = $this->postJson('/api/campaigns', ['name' => 'Promo', 'group' => 'all', 'subject' => 'Promo', 'body' => 'Hola', 'send' => 'now'])->assertCreated()->json();
    $destinatario = DB::table('marketing_campaign_recipients')->where('marketing_campaign_id', $enviada['id'])->where('status', '!=', 'skipped')->value('id');

    $this->assertContrato($this->getJson("/api/promotions/unsubscribe/{$destinatario}")->assertOk()->json(), 'campanas', 'UnsubscribeState');
    $baja = $this->postJson("/api/promotions/unsubscribe/{$destinatario}")->assertOk()->json();
    expect($baja['unsubscribed'])->toBeTrue();
    $this->assertContrato($baja, 'campanas', 'UnsubscribeState');
});

it('el contrato de campañas está completo y sus rutas existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/campanas.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});
