<?php

use App\Support\Automations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->travelTo(Carbon::parse('2026-11-20 10:30', 'America/Lima'));
    $this->as($this->co->owner);

    DB::table('tenant_integrations')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'kind' => 'email', 'provider' => 'simulated', 'mode' => 'simulated',
        'settings' => json_encode(['from_address' => 'hola@empresa.test', 'from_name' => 'Empresa']), 'status' => 'active',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->cupon = (string) Str::uuid();
    DB::table('coupons')->insert(['id' => $this->cupon, 'tenant_id' => $this->co->tenant->id, 'code' => 'CUMPLE10', 'discount_type' => 'percent', 'discount_value' => 10]);
});

it('el tablero de automatizaciones sigue el contrato con historial y cupones', function () {
    $cumple = $this->customer($this->co->tenant, 'Rosa', 'Cumple');
    DB::table('customers')->where('id', $cumple->id)->update(['birth_date' => '1990-11-20']);
    DB::table('customer_consents')->insert(['tenant_id' => $this->co->tenant->id, 'customer_id' => $cumple->id, 'channel' => 'email', 'granted' => true, 'granted_at' => now()]);

    $id = collect($this->getJson('/api/automations')->assertOk()->json('automations'))->firstWhere('key', 'birthday')['id'];
    $this->putJson("/api/automations/{$id}", ['active' => true, 'coupon_id' => $this->cupon])->assertOk();
    Automations::run($this->co->tenant, true);

    $tablero = $this->getJson('/api/automations')->assertOk()->json();

    expect($tablero['automations'])->toHaveCount(9)
        ->and($tablero['coupons'])->toHaveCount(1)
        ->and($tablero['history'])->not->toBeEmpty();
    $this->assertContrato($tablero, 'automatizaciones', 'AutomationsPayload');
});

it('guardar una automatización sigue el contrato y trae el mensaje', function () {
    $reglas = collect($this->getJson('/api/automations')->assertOk()->json('automations'))->keyBy('key');

    $respuesta = $this->putJson("/api/automations/{$reglas['inactive']['id']}", ['active' => true, 'channel' => 'email', 'condition' => 45, 'repeat_days' => 90])->assertOk()->json();
    expect($respuesta['message'])->toBe('Automatización encendida.');
    $this->assertContrato($respuesta, 'automatizaciones', 'AutomationsPayload');

    $this->assertContrato($this->putJson("/api/automations/{$reglas['no_show']['id']}", ['active' => false, 'subject' => 'Te extrañamos', 'body' => 'Hola [Nombre]', 'delay_minutes' => 60])->assertOk()->json(), 'automatizaciones', 'AutomationsPayload');
});

it('el contrato de automatizaciones está completo y sus rutas existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/automatizaciones.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});
