<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->servicio = $this->servicePriced($this->co->tenant, 80, 'Limpieza');
    $this->ana = $this->professional($this->co, 'Ana Torres');
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    DB::table('tenant_integrations')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'kind' => 'email', 'provider' => 'simulated', 'mode' => 'simulated',
        'settings' => json_encode(['from_address' => 'citas@empresa.test', 'from_name' => 'Empresa']), 'status' => 'active',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->as($this->co->owner);

    $this->registrar = fn (int $dias = 20, ?object $cliente = null) => $this->postJson('/api/recalls', [
        'customer_id' => ($cliente ?? $this->clienta)->id, 'label' => 'Control de limpieza', 'due_date' => now('America/Lima')->addDays($dias)->format('Y-m-d'),
        'service_id' => $this->servicio->id, 'professional_id' => $this->ana->id, 'notes' => 'Revisar encías',
    ]);
});

it('registrar, cambiar y la lista siguen el contrato', function () {
    $control = ($this->registrar)()->assertCreated()->json();
    $this->assertContrato($control, 'controles', 'Recall');

    $this->assertContrato(
        $this->putJson("/api/recalls/{$control['id']}", ['label' => 'Control semestral', 'due_date' => now('America/Lima')->addDays(30)->format('Y-m-d')])->assertOk()->json(),
        'controles',
        'Recall',
    );

    $lista = $this->getJson('/api/recalls')->assertOk()->json();
    expect($lista)->toHaveCount(1);
    foreach ($lista as $fila) {
        $this->assertContrato($fila, 'controles', 'Recall');
    }
});

it('avisar, cerrar y el resumen siguen el contrato', function () {
    $id = ($this->registrar)()->assertCreated()->json('id');
    $otro = ($this->registrar)(40, $this->customer($this->co->tenant, 'Marta', 'Quispe'))->assertCreated()->json('id');

    $avisado = $this->postJson("/api/recalls/{$id}/status", ['status' => 'notified'])->assertOk()->json();
    expect($avisado)->toHaveKey('notice');
    $this->assertContrato($avisado, 'controles', 'RecallStatusResult');

    $this->assertContrato($this->postJson("/api/recalls/{$otro}/status", ['status' => 'cancelled', 'reason' => 'Se mudó'])->assertOk()->json(), 'controles', 'RecallStatusResult');
    $this->assertContrato($this->postJson("/api/recalls/{$id}/status", ['status' => 'done'])->assertOk()->json(), 'controles', 'RecallStatusResult');

    $resumen = $this->getJson('/api/recalls/summary')->assertOk()->json();
    expect($resumen['total'])->toBe(2);
    $this->assertContrato($resumen, 'controles', 'RecallSummary');
});

it('el contrato de controles está completo y sus rutas existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/controles.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});
