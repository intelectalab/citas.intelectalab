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
})->with(['build', 'sales', 'appointments', 'customers', 'pros', 'catalog', 'cash', 'inventory']);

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

it('el reporte armado, su detalle, los guardados y los envíos siguen el contrato', function () {
    $consulta = ['group' => 'service', 'metrics' => ['sales', 'completed', 'ticket', 'no_show_rate'], 'period' => '30', 'compare' => true, 'filters' => ['branch_id' => $this->co->branch->id]];
    $reporte = $this->as($this->co->owner)->postJson('/api/reports/query', $consulta)->assertOk()->json();
    expect($reporte['rows'])->not->toBeEmpty();
    $this->assertContrato($reporte, 'reportes', 'ReportResult');

    foreach (['sales', 'completed'] as $cifra) {
        $detalle = $this->as($this->co->owner)->postJson('/api/reports/query/rows', ['query' => ['metric' => $cifra] + $consulta, 'key' => $this->servicio->id])->assertOk()->json();
        expect($detalle['items'])->not->toBeEmpty();
        $this->assertContrato($detalle, 'reportes', 'ReportRows');
    }

    $guardado = $this->as($this->co->owner)->postJson('/api/reports/saved', ['name' => 'Mis servicios', 'shared' => true, 'definition' => $consulta])->assertCreated()->json();
    $this->assertContrato($guardado, 'reportes', 'SavedReport');
    $this->assertContrato($this->as($this->co->owner)->getJson('/api/reports/saved')->assertOk()->json(), 'reportes', 'SavedReportsList');

    $envio = $this->as($this->co->owner)->postJson('/api/reports/schedules', ['saved_report_id' => $guardado['id'], 'frequency' => 'weekly', 'format' => 'xlsx', 'recipients' => [$this->co->owner->email]])->assertCreated()->json();
    $this->assertContrato($envio, 'reportes', 'ReportSchedule');
    $this->assertContrato($this->as($this->co->owner)->getJson('/api/reports/schedules')->assertOk()->json(), 'reportes', 'ReportSchedulesList');

    $this->assertContrato($this->as($this->co->owner)->postJson('/api/reports/export', ['query' => $consulta, 'kind' => 'detail', 'format' => 'csv'])->assertCreated()->json(), 'reportes', 'ReportExportResult');
});

it('el contrato de reportes está completo y sus rutas existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/reportes.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});
