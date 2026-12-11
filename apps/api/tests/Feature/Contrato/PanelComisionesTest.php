<?php

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->servicio = $this->servicePriced($this->co->tenant, 118, 'Color contrato');
    $this->ana = $this->professional($this->co, 'Ana Torres', 30);
    $this->as($this->co->owner);

    $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->servicio->id, 'professional_id' => $this->ana->id]]);
    $this->pay($this->co, $venta['id'], ['method' => 'card', 'amount' => $venta['total']])->assertOk();
});

it('las comisiones del mes siguen el contrato', function () {
    $datos = $this->as($this->co->owner)->getJson('/api/commissions')->assertOk()->json();

    expect($datos['entries'])->not->toBeEmpty()->and($datos['by_professional'])->not->toBeEmpty();
    $this->assertContrato($datos, 'comisiones', 'CommissionsData');
});

it('aprobar, pagar y recalcular siguen el contrato', function () {
    $ids = DB::table('commission_entries')->where('tenant_id', $this->co->tenant->id)->pluck('id')->all();

    $this->assertContrato($this->postJson('/api/commissions/transition', ['ids' => $ids, 'to' => 'approved'])->assertOk()->json(), 'comisiones', 'CommissionTransitionResult');
    $this->assertContrato($this->postJson('/api/commissions/transition', ['ids' => $ids, 'to' => 'paid'])->assertOk()->json(), 'comisiones', 'CommissionTransitionResult');

    $periodo = $this->getJson('/api/commissions')->json('period');
    $this->assertContrato($this->postJson('/api/commissions/recalculate', ['period' => $periodo])->assertOk()->json(), 'comisiones', 'CommissionRecalculateResult');
});

it('las reglas, su vista previa y crear, cambiar y quitar una regla siguen el contrato', function () {
    $regla = $this->postJson('/api/commission-rules', ['type' => 'service', 'service_id' => $this->servicio->id, 'percent' => 40])->assertCreated()->json();
    $this->assertContrato($regla, 'comisiones', 'CommissionRule');
    $this->assertContrato($this->postJson('/api/commission-rules', ['type' => 'exception', 'service_id' => $this->servicio->id, 'professional_id' => $this->ana->id, 'percent' => 10, 'fixed' => 5])->assertCreated()->json(), 'comisiones', 'CommissionRule');

    $datos = $this->getJson('/api/commission-rules')->assertOk()->json();
    expect($datos['rules'])->toHaveCount(2);
    $this->assertContrato($datos, 'comisiones', 'CommissionRulesData');

    $vista = $this->getJson('/api/commission-rules/preview?' . http_build_query(['professional_id' => $this->ana->id, 'kind' => 'service', 'reference_id' => $this->servicio->id]))->assertOk()->json();
    expect($vista['found'])->toBeTrue();
    $this->assertContrato($vista, 'comisiones', 'CommissionRulePreview');

    $this->assertContrato($this->putJson("/api/commission-rules/{$regla['id']}", ['type' => 'service', 'service_id' => $this->servicio->id, 'percent' => 35])->assertOk()->json(), 'comisiones', 'CommissionRule');
    $this->assertContrato($this->deleteJson("/api/commission-rules/{$regla['id']}")->assertOk()->json(), 'comisiones', 'CommissionMessage');
});

it('el contrato de comisiones está completo y sus rutas existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/comisiones.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});
