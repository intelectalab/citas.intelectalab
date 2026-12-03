<?php

beforeEach(function () {
    $this->co = $this->company();
    $this->servicio = $this->servicePriced($this->co->tenant, 80, 'Limpieza');
    $this->ana = $this->professional($this->co, 'Ana Torres');
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    $this->turno = $this->openCash($this->co);
    $this->venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->servicio->id, 'quantity' => 1, 'professional_id' => $this->ana->id]], ['customer_id' => $this->clienta->id]);
    $this->pay($this->co, $this->venta['id'], ['method' => 'cash', 'amount' => 80])->assertSuccessful();
    $this->pendiente = $this->sell($this->co, [['type' => 'service', 'id' => $this->servicio->id, 'quantity' => 1, 'professional_id' => $this->ana->id]], ['customer_id' => $this->clienta->id]);
    $this->as($this->co->owner);
});

it('la caja, el turno y la caja en línea siguen el contrato', function () {
    $this->assertContrato($this->getJson('/api/cash')->assertOk()->json(), 'ventas', 'CashBoardData');
    $this->assertContrato($this->getJson("/api/cash/sessions/{$this->turno['id']}")->assertOk()->json(), 'ventas', 'CashSession');
    $this->assertContrato($this->getJson('/api/cash/online?branch_id=' . $this->co->branch->id)->assertOk()->json(), 'ventas', 'OnlineCashDay');
});

it('el punto de venta, la venta cargada y la vista previa siguen el contrato', function () {
    $branch = $this->co->branch->id;

    $this->assertContrato($this->getJson("/api/pos?branch_id={$branch}")->assertOk()->json(), 'ventas', 'PosBoard');
    $this->assertContrato($this->getJson("/api/pos/sales/{$this->pendiente['id']}")->assertOk()->json(), 'ventas', 'LoadedCart');
    $this->assertContrato(
        $this->postJson('/api/pos/preview', ['branch_id' => $branch, 'customer_id' => $this->clienta->id, 'items' => [['type' => 'service', 'id' => $this->servicio->id, 'quantity' => 2]]])->assertOk()->json(),
        'ventas',
        'CartPreview',
    );
    $this->assertContrato($this->getJson("/api/pos/walk-in?branch_id={$branch}&service_id={$this->servicio->id}")->assertOk()->json(), 'ventas', 'WalkInOptions');
});

it('las ventas, su detalle, los pagos y los comprobantes siguen el contrato', function () {
    $ventas = $this->getJson('/api/sales')->assertOk()->json();
    expect($ventas['sales'])->not->toBeEmpty();
    $this->assertContrato($ventas, 'ventas', 'SalesList');
    $this->assertContrato($this->getJson("/api/sales/{$this->venta['id']}")->assertOk()->json(), 'ventas', 'SaleDetail');
    $pagos = $this->getJson('/api/payments')->assertOk()->json();
    expect($pagos['payments'])->not->toBeEmpty();
    $this->assertContrato($pagos, 'ventas', 'PaymentsList');
    $this->assertContrato($this->getJson('/api/invoices')->assertOk()->json(), 'ventas', 'InvoicesList');
});

it('el cobro de una cita sigue el contrato', function () {
    $cita = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '15:00'))->assertCreated()->json('id');

    $this->assertContrato($this->as($this->co->owner)->getJson("/api/appointments/{$cita}/sale")->assertOk()->json(), 'ventas', 'ChargeContext');
});

it('al cobrar una cita con fidelización encendida llegan los puntos como los lee la pantalla', function () {
    $co = $this->company(['modules_off' => []]);
    $servicio = $this->servicePriced($co->tenant, 100, 'Corte');
    $ana = $this->professional($co, 'Ana Torres');
    $clienta = $this->customer($co->tenant, 'Rosa', 'Quispe');
    $this->as($co->owner)->postJson('/api/loyalty/points/adjust', ['customer_id' => $clienta->id, 'type' => 'adjust', 'points' => 500, 'reason' => 'Prueba'])->assertSuccessful();
    $cita = $this->book($co, $clienta, $servicio, $ana, $this->at($co->tenant, '11:00'))->assertCreated()->json('id');

    $cobro = $this->as($co->owner)->getJson("/api/appointments/{$cita}/sale")->assertOk()->json();

    $this->assertContrato($cobro, 'ventas', 'ChargeContext');
    expect($cobro['loyalty']['points'])->not->toBeNull()
        ->and($cobro['loyalty']['points']['balance'])->toBe(500)
        ->and($cobro['loyalty']['points']['can_redeem'])->toBeTrue()
        ->and($cobro['loyalty']['points']['will_earn'])->toBeGreaterThan(0);
});

it('el contrato de caja y ventas solo nombra rutas que existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/ventas.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});
