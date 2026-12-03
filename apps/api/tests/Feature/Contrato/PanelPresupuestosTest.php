<?php

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->clienta = $this->customer($this->co->tenant, 'Paciente', 'Contrato');
    $this->servicio = $this->servicePriced($this->co->tenant, 100, 'Limpieza dental');
    $this->ana = $this->professional($this->co, 'Ana Torres');
    $this->as($this->co->owner);

    $this->crear = function (array $datos = []) {
        $tablero = $this->postJson('/api/quotes', $datos + [
            'customer_id' => $this->clienta->id, 'branch_id' => $this->co->branch->id, 'professional_id' => $this->ana->id, 'title' => 'Plan de limpieza',
            'items' => [['item_type' => 'service', 'reference_id' => $this->servicio->id, 'description' => 'Limpieza', 'quantity' => 2, 'unit_price' => 100, 'discount' => 20, 'zone' => '11, 21']],
        ])->assertOk()->json();

        return [$tablero, DB::table('quotes')->where('tenant_id', $this->co->tenant->id)->orderByDesc('code')->first()];
    };
});

it('el tablero y el presupuesto creado siguen el contrato', function () {
    [$creado] = ($this->crear)([
        'installments' => [['due_date' => now()->addMonth()->toDateString(), 'amount' => 90], ['due_date' => now()->addMonths(2)->toDateString(), 'amount' => 90]],
    ]);
    $tablero = $this->getJson('/api/quotes')->assertOk()->json();

    expect($tablero['quotes'])->toHaveCount(1)
        ->and($tablero['quotes'][0]['items'])->not->toBeEmpty()
        ->and($tablero['quotes'][0]['installments'])->toHaveCount(2)
        ->and($tablero['quotes'][0]['history'])->not->toBeEmpty();
    $this->assertContrato($creado, 'presupuestos', 'QuotesBoardData');
    $this->assertContrato($tablero, 'presupuestos', 'QuotesBoardData');
});

it('editar, cambiar de estado y descontar sesiones siguen el contrato', function () {
    [, $q] = ($this->crear)();

    $this->assertContrato($this->putJson("/api/quotes/{$q->id}", [
        'customer_id' => $this->clienta->id, 'branch_id' => $this->co->branch->id, 'title' => 'Plan editado',
        'items' => [['item_type' => 'service', 'reference_id' => $this->servicio->id, 'description' => 'Limpieza', 'quantity' => 2, 'unit_price' => 100]],
    ])->assertOk()->json(), 'presupuestos', 'QuotesBoardData');
    $this->assertContrato($this->postJson("/api/quotes/{$q->id}/status", ['status' => 'sent'])->assertOk()->json(), 'presupuestos', 'QuotesBoardData');

    $aprobado = $this->postJson("/api/quotes/{$q->id}/status", ['status' => 'accepted'])->assertOk()->json();
    expect(collect($aprobado['quotes'])->firstWhere('id', $q->id)['plan'])->not->toBeNull();
    $this->assertContrato($aprobado, 'presupuestos', 'QuotesBoardData');

    $item = DB::table('quote_items')->where('quote_id', $q->id)->value('id');
    $this->assertContrato($this->postJson("/api/quotes/{$q->id}/items/{$item}/sessions", ['note' => 'Atendida sin cita'])->assertOk()->json(), 'presupuestos', 'QuotesBoardData');
});

it('pasar a cobro sigue el contrato y trae la venta creada', function () {
    [, $q] = ($this->crear)(['status' => 'sent']);

    $tablero = $this->postJson("/api/quotes/{$q->id}/sale")->assertOk()->json();

    expect($tablero['created_sale_id'])->toBe(DB::table('quotes')->where('id', $q->id)->value('sale_id'));
    $this->assertContrato($tablero, 'presupuestos', 'QuotesBoardData');
});

it('la vista previa y la anulación de un aprobado siguen el contrato', function () {
    $this->openCash($this->co);
    [, $q] = ($this->crear)();
    $this->postJson("/api/quotes/{$q->id}/status", ['status' => 'accepted'])->assertOk();
    $this->pay($this->co, DB::table('quotes')->where('id', $q->id)->value('sale_id'), ['method' => 'cash', 'amount' => 180])->assertOk();
    $this->as($this->co->owner);

    $previa = $this->getJson("/api/quotes/{$q->id}/cancel")->assertOk()->json();
    expect($previa['sale'])->not->toBeNull()->and($previa['cash'])->not->toBeEmpty();
    $this->assertContrato($previa, 'presupuestos', 'QuoteCancelPreview');

    $tablero = $this->postJson("/api/quotes/{$q->id}/cancel", ['reason' => 'Se muda', 'refund_amount' => $previa['refund_max'], 'method' => 'cash', 'cash_session_id' => $previa['cash'][0]['id']])->assertOk()->json();
    expect($tablero['cancel_result']['message'])->toContain('anulado');
    $this->assertContrato($tablero, 'presupuestos', 'QuotesBoardData');
});

it('el contrato de presupuestos está completo y sus rutas existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/presupuestos.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});
