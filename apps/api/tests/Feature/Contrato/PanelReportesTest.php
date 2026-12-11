<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    $this->co = $this->company(['modules_off' => []]);
    $this->servicio = $this->servicePriced($this->co->tenant, 100, 'Corte contrato');
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    $this->pro = $this->professional($this->co, 'Ana Contrato', 10);

    $this->openCash($this->co);
    $venta = $this->as($this->co->owner)->postJson('/api/pos/sales', [
        'branch_id' => $this->co->branch->id, 'customer_id' => $this->clienta->id,
        'items' => [['type' => 'service', 'id' => $this->servicio->id, 'quantity' => 1]],
    ])->assertCreated()->json('sale');
    $this->pay($this->co, $venta['id'], ['method' => 'cash', 'amount' => $venta['total']])->assertOk();

    $id = $this->book($this->co, $this->clienta, $this->servicio, $this->pro, $this->at($this->co->tenant, '10:00'))->assertCreated()->json('id');
    $inicio = now()->subDay()->setTime(10, 0);
    DB::table('appointments')->where('id', $id)->update(['status' => 'completed', 'starts_at' => $inicio, 'ends_at' => $inicio->copy()->addMinutes(30), 'completed_at' => $inicio->copy()->addMinutes(30)]);
});

it('cada pestaña de reportes sigue el contrato', function (string $tab) {
    $datos = $this->as($this->co->owner)->getJson('/api/reports?' . http_build_query(['tab' => $tab, 'period' => '30']))->assertOk()->json();

    expect($datos['tab'])->toBe($tab)->and($datos['data'])->not->toBeNull();
    $this->assertContrato($datos, 'reportes', 'ReportData');
})->with(['sales', 'appointments', 'customers', 'pros', 'catalog', 'cash', 'inventory']);

it('los números propios del profesional siguen el contrato', function () {
    $datos = $this->as($this->pro->user)->getJson('/api/reports')->assertOk()->json();

    expect($datos['tab'])->toBe('mine')->and($datos['own_only'])->toBeTrue();
    $this->assertContrato($datos, 'reportes', 'ReportData');
});

it('pedir el reporte en Excel y ver las descargas siguen el contrato', function () {
    $this->assertContrato($this->as($this->co->owner)->postJson('/api/reports/export', ['tab' => 'sales', 'period' => '30'])->assertCreated()->json(), 'reportes', 'ReportExportResult');

    config(['reports.queue_after' => 0]);
    $this->assertContrato($this->as($this->co->owner)->postJson('/api/reports/export', ['tab' => 'appointments', 'period' => '90'])->assertStatus(202)->json(), 'reportes', 'ReportExportResult');

    $lista = $this->as($this->co->owner)->getJson('/api/reports/exports')->assertOk()->json();
    expect($lista['items'])->not->toBeEmpty();
    $this->assertContrato($lista, 'reportes', 'ReportExportsList');
});

it('el contrato de reportes está completo y sus rutas existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/reportes.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});
