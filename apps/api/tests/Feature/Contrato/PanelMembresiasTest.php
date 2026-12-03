<?php

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->co = $this->company();
    $this->servicio = $this->servicePriced($this->co->tenant, 50, 'Masaje de prueba');
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');

    $this->crearPlan = fn (array $datos = []) => $this->as($this->co->owner)->postJson('/api/membership-plans', $datos + [
        'name' => 'Plan Bienestar', 'price' => 100, 'billing_period' => 'monthly',
        'discount_percent' => 10, 'discount_scope' => 'services',
        'items' => [['service_id' => $this->servicio->id, 'sessions' => 2]],
    ])->assertCreated()->json();

    $this->vender = function (array $plan) {
        $venta = $this->sell($this->co, [['type' => 'membership', 'id' => $plan['id']]], ['customer_id' => $this->clienta->id]);
        $this->pay($this->co, $venta['id'], ['method' => 'card', 'amount' => $venta['total']])->assertOk();

        return DB::table('memberships')->where('sale_id', $venta['id'])->first();
    };
});

it('el catálogo creado, editado y eliminado sigue el contrato', function () {
    $plan = ($this->crearPlan)();
    $this->assertContrato($plan, 'membresias', 'MembershipPlan');

    $editado = $this->putJson("/api/membership-plans/{$plan['id']}", [
        'name' => 'Plan Bienestar', 'price' => 120, 'billing_period' => 'quarterly', 'discount_percent' => 15, 'discount_scope' => 'all',
    ])->assertOk()->json();
    $this->assertContrato($editado, 'membresias', 'MembershipPlan');

    $this->assertContrato($this->deleteJson("/api/membership-plans/{$plan['id']}")->assertOk()->json(), 'membresias', 'DeletedPlan');
});

it('el tablero sigue el contrato', function () {
    ($this->vender)(($this->crearPlan)());

    $tablero = $this->as($this->co->owner)->getJson('/api/memberships')->assertOk()->json();
    expect($tablero['memberships'])->toHaveCount(1)->and($tablero['options']['services'])->not->toBeEmpty();
    $this->assertContrato($tablero, 'membresias', 'MembershipsBoardData');
});

it('el detalle, pausar, reanudar y cancelar siguen el contrato', function () {
    $membresia = ($this->vender)(($this->crearPlan)());

    $this->assertContrato($this->as($this->co->owner)->getJson("/api/memberships/{$membresia->id}")->assertOk()->json(), 'membresias', 'MembershipDetailData');

    $pausada = $this->postJson("/api/memberships/{$membresia->id}/pause", ['reason' => 'Viaja por un mes'])->assertOk()->json();
    expect($pausada['status'])->toBe('paused')->and($pausada['events'])->not->toBeEmpty();
    $this->assertContrato($pausada, 'membresias', 'MembershipDetailData');

    $reanudada = $this->postJson("/api/memberships/{$membresia->id}/resume")->assertOk()->json();
    expect($reanudada)->toHaveKey('result');
    $this->assertContrato($reanudada, 'membresias', 'MembershipDetailData');

    $this->assertContrato($this->postJson("/api/memberships/{$membresia->id}/cancel", ['reason' => 'Se mudó de ciudad'])->assertOk()->json(), 'membresias', 'MembershipDetailData');
});

it('el contrato de membresías está completo y sus rutas existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/membresias.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});
