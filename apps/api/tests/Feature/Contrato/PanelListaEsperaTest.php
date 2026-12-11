<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->servicio = $this->servicePriced($this->co->tenant, 80, 'Corte clásico');
    DB::table('services')->where('id', $this->servicio->id)->update(['duration_minutes' => 60]);
    $this->ana = $this->professional($this->co, 'Ana Torres');
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    DB::table('tenant_integrations')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'kind' => 'email', 'provider' => 'simulated', 'mode' => 'simulated',
        'settings' => json_encode(['from_address' => 'citas@empresa.test', 'from_name' => 'Empresa']), 'status' => 'active',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->as($this->co->owner);

    $this->anotar = fn () => $this->postJson('/api/waitlist', [
        'customer_id' => $this->clienta->id, 'service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id,
        'professional_id' => $this->ana->id, 'date_from' => now('America/Lima')->format('Y-m-d'), 'time_from' => '09:00', 'time_to' => '18:00',
    ]);
});

it('anotar, cambiar y la lista siguen el contrato', function () {
    $entrada = ($this->anotar)()->assertCreated()->json();
    $this->assertContrato($entrada, 'lista-espera', 'WaitlistEntry');

    $this->assertContrato(($this->anotar)()->assertStatus(409)->json(), 'lista-espera', 'WaitlistError');

    $this->assertContrato(
        $this->putJson("/api/waitlist/{$entrada['id']}", ['service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'date_from' => now('America/Lima')->format('Y-m-d'), 'date_to' => now('America/Lima')->addDays(10)->format('Y-m-d'), 'notes' => 'Solo tardes'])->assertOk()->json(),
        'lista-espera',
        'WaitlistEntry',
    );

    $lista = $this->getJson('/api/waitlist')->assertOk()->json();
    expect($lista)->toHaveCount(1);
    foreach ($lista as $fila) {
        $this->assertContrato($fila, 'lista-espera', 'WaitlistEntry');
    }
});

it('buscar horarios y avisar siguen el contrato', function () {
    $id = ($this->anotar)()->assertCreated()->json('id');

    $horarios = $this->getJson("/api/waitlist/{$id}/slots")->assertOk()->json();
    expect($horarios['days'])->not->toBeEmpty();
    $this->assertContrato($horarios, 'lista-espera', 'WaitlistSlots');

    $avisado = $this->postJson("/api/waitlist/{$id}/status", ['status' => 'notified'])->assertOk()->json();
    expect($avisado)->toHaveKey('notice');
    $this->assertContrato($avisado, 'lista-espera', 'WaitlistStatusResult');

    $this->assertContrato($this->postJson("/api/waitlist/{$id}/status", ['status' => 'cancelled'])->assertOk()->json(), 'lista-espera', 'WaitlistStatusResult');
    expect($this->getJson('/api/waitlist?view=closed')->assertOk()->json())->toHaveCount(1);
});

it('el contrato de lista de espera está completo y sus rutas existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/lista-espera.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});
