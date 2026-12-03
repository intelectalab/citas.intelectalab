<?php

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->co = $this->company();
    $this->ana = $this->professional($this->co, 'Ana Torres');
    $this->as($this->co->owner);
    $this->categoria = $this->postJson('/api/service-categories', ['name' => 'Cejas y pestañas', 'color' => '#3C7DC4'])->assertCreated()->json();
});

it('crear y cambiar una categoría siguen el contrato, y la lista también', function () {
    $this->assertContrato($this->categoria, 'servicios', 'SavedServiceCategory');
    $this->assertContrato($this->putJson("/api/service-categories/{$this->categoria['id']}", ['name' => 'Manos', 'color' => null])->assertOk()->json(), 'servicios', 'SavedServiceCategory');

    $lista = $this->getJson('/api/service-categories')->assertOk()->json();
    expect($lista)->not->toBeEmpty();
    foreach ($lista as $fila) {
        $this->assertContrato($fila, 'servicios', 'ServiceCategoryRow');
    }
});

it('crear, cambiar y listar servicios siguen el contrato', function () {
    $creado = $this->postJson('/api/services', [
        'name' => 'Manicure', 'category_id' => $this->categoria['id'], 'duration_minutes' => 45, 'price' => 35,
        'professional_ids' => [$this->ana->id], 'requires_deposit' => true, 'deposit_type' => 'percent', 'deposit_value' => 30,
        'recall_label' => 'Retoque', 'recall_days' => 20, 'tax_mode' => 'custom', 'tax_rate' => 10,
    ])->assertCreated()->json();
    $this->assertContrato($creado, 'servicios', 'SavedService');

    $guardado = $this->putJson("/api/services/{$creado['id']}", [
        'name' => 'Manicure spa', 'duration_minutes' => 50, 'price' => 40, 'status_id' => $creado['status_id'],
        'branch_prices' => [['branch_id' => $this->co->branch->id, 'price' => 45]],
    ])->assertOk()->json();
    $this->assertContrato($guardado, 'servicios', 'SavedService');

    $lista = $this->getJson('/api/services')->assertOk()->json();
    expect(collect($lista)->pluck('id'))->toContain($creado['id']);
    foreach ($lista as $fila) {
        $this->assertContrato($fila, 'servicios', 'ServiceRow');
    }
    $fila = collect($lista)->firstWhere('id', $creado['id']);
    expect($fila['category']['name'])->toBe('Cejas y pestañas')
        ->and($fila['professional_names'])->toBe(['Ana Torres'])
        ->and($fila['branch_prices'][0]['price'])->toEqual(45);
});

it('el código sugerido, el impacto y la baja siguen el contrato', function () {
    $this->assertContrato($this->getJson("/api/services/next-code?category_id={$this->categoria['id']}")->assertOk()->json(), 'servicios', 'NextServiceCode');

    $servicio = $this->servicePriced($this->co->tenant, 60, 'Pedicure');
    $cliente = $this->customer($this->co->tenant);
    $this->book($this->co, $cliente, $servicio, $this->ana, $this->at($this->co->tenant))->assertCreated();

    $impacto = $this->getJson("/api/services/{$servicio->id}/impact")->assertOk()->json();
    expect($impacto['future_count'])->toBe(1);
    $this->assertContrato($impacto, 'servicios', 'ServiceImpact');

    $this->assertContrato($this->deleteJson("/api/services/{$servicio->id}")->assertOk()->json(), 'servicios', 'ServiceDeleted');
    $libre = $this->postJson('/api/services', ['name' => 'Sin uso', 'duration_minutes' => 30, 'price' => 10])->assertCreated()->json();
    $this->assertContrato($this->deleteJson("/api/services/{$libre['id']}")->assertOk()->json(), 'servicios', 'ServiceDeleted');
    expect(DB::table('services')->where('id', $libre['id'])->exists())->toBeFalse();
});

it('el contrato de servicios está completo y sus rutas existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/servicios.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});
