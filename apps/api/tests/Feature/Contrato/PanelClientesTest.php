<?php

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->co = $this->company();
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    $this->otra = $this->customer($this->co->tenant, 'Lucía', 'Paredes Ríos');
    DB::table('customers')->whereIn('id', [$this->clienta->id, $this->otra->id])->update(['phone' => '987654321', 'email' => 'lucia@example.com']);
    $servicio = $this->servicePriced($this->co->tenant, 50, 'Corte');
    $ana = $this->professional($this->co, 'Ana Torres');
    $this->book($this->co, $this->clienta, $servicio, $ana, $this->at($this->co->tenant, '10:00'))->assertCreated();
    $this->setRules($this->co->tenant, ['dependents.enabled' => true]);
    $this->as($this->co->owner);
    $this->postJson("/api/customers/{$this->clienta->id}/dependents", ['name' => 'Mateo', 'relationship' => 'Hijo'])->assertSuccessful();
});

it('la lista de clientes y la búsqueda para elegir siguen el contrato', function () {
    $pagina = $this->getJson('/api/customers?per_page=50')->assertOk()->json();

    expect($pagina['data'])->toHaveCount(2);
    $this->assertContrato($pagina, 'clientes', 'CustomerPage');

    $elegir = $this->getJson('/api/customers?search=Lucía&pick=1')->assertOk()->json();
    foreach ($elegir['data'] as $fila) {
        $this->assertContrato($fila, 'clientes', 'PickedCustomer');
    }
});

it('la ficha, el perfil, las notas y los dependientes siguen el contrato', function () {
    $id = $this->clienta->id;
    $this->postJson("/api/customers/{$id}/notes", ['body' => 'Prefiere la tarde', 'is_private' => false])->assertSuccessful();

    $this->assertContrato($this->getJson("/api/customers/{$id}")->assertOk()->json(), 'clientes', 'CustomerShow');
    $this->assertContrato($this->getJson("/api/customers/{$id}/profile")->assertOk()->json(), 'clientes', 'CustomerProfile');
    $notas = $this->getJson("/api/customers/{$id}/notes")->assertOk()->json();
    expect($notas['notes'])->toHaveCount(1);
    $this->assertContrato($notas, 'clientes', 'CustomerNotes');
    foreach ($this->getJson("/api/customers/{$id}/dependents")->assertOk()->json() as $dependiente) {
        $this->assertContrato($dependiente, 'clientes', 'CustomerDependent');
    }
});

it('la etapa, el tablero, las etiquetas y los segmentos siguen el contrato', function () {
    $color = $this->getJson('/api/customer-tags')->assertOk()->json('colors.0');
    $this->postJson('/api/customer-tags', ['name' => 'Frecuente', 'color' => $color])->assertSuccessful();

    $this->assertContrato($this->getJson("/api/customers/{$this->clienta->id}/stage-changes")->assertOk()->json(), 'clientes', 'StageData');
    $this->assertContrato($this->getJson('/api/customer-board')->assertOk()->json(), 'clientes', 'BoardInfo');
    $etiquetas = $this->getJson('/api/customer-tags')->assertOk()->json();
    expect($etiquetas['tags'])->not->toBeEmpty();
    $this->assertContrato($etiquetas, 'clientes', 'CustomerTags');
    $this->assertContrato($this->getJson('/api/customers/segments')->assertOk()->json(), 'clientes', 'CustomerSegments');
});

it('la vista previa de unir clientes sigue el contrato', function () {
    $this->assertContrato(
        $this->postJson("/api/customers/{$this->clienta->id}/merge-preview", ['duplicate_id' => $this->otra->id])->assertOk()->json(),
        'clientes',
        'MergePreview',
    );
});

it('el contrato de clientes solo nombra rutas que existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/clientes.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});
