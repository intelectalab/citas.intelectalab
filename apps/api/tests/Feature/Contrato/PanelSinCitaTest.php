<?php

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->travelTo($this->workday($this->co->tenant, 1)->setTime(10, 0));
    $this->servicio = $this->servicePriced($this->co->tenant, 40, 'Corte rápido');
    DB::table('services')->where('id', $this->servicio->id)->update(['duration_minutes' => 30]);
    $this->ana = $this->professional($this->co, 'Ana Cola');
    $this->as($this->co->owner);

    $this->anotar = fn (array $datos = []) => $this->postJson('/api/walkins', $datos + [
        'branch_id' => $this->co->branch->id, 'service_id' => $this->servicio->id, 'first_name' => 'Llegó', 'last_name' => 'Sin Cita', 'phone' => '987654321',
    ]);
});

it('anotar, cambiar y la cola del día siguen el contrato', function () {
    $nuevo = ($this->anotar)()->assertCreated()->json();
    $this->assertContrato($nuevo, 'sin-cita', 'WalkinSaved');

    $this->assertContrato(
        $this->putJson("/api/walkins/{$nuevo['data']['id']}", ['service_id' => $this->servicio->id, 'professional_id' => $this->ana->id, 'notes' => 'Prefiere a Ana'])->assertOk()->json(),
        'sin-cita',
        'WalkinSaved',
    );

    $cola = $this->getJson('/api/walkins')->assertOk()->json();
    expect($cola['entries'])->toHaveCount(1)->and($cola['context']['services'])->not->toBeEmpty();
    $this->assertContrato($cola, 'sin-cita', 'WalkinBoardData');

    $this->assertContrato(
        $this->getJson('/api/walkins/choices?' . http_build_query(['branch_id' => $this->co->branch->id, 'service_id' => $this->servicio->id]))->assertOk()->json(),
        'sin-cita',
        'WalkinChoices',
    );
});

it('ver quién atiende, atender, terminar e historial siguen el contrato', function () {
    $id = ($this->anotar)()->assertCreated()->json('data.id');
    $otro = ($this->anotar)(['first_name' => 'Otra', 'phone' => '911222333'])->assertCreated()->json('data.id');

    $opciones = $this->getJson("/api/walkins/{$id}/options")->assertOk()->json();
    expect($opciones['candidates'])->not->toBeEmpty();
    $this->assertContrato($opciones, 'sin-cita', 'WalkinOptions');

    $atendido = $this->postJson("/api/walkins/{$id}/serve", ['professional_id' => $this->ana->id])->assertOk()->json();
    $this->assertContrato($atendido, 'sin-cita', 'WalkinServed');

    $this->assertContrato($this->postJson("/api/walkins/{$otro}/status", ['status' => 'left'])->assertOk()->json(), 'sin-cita', 'WalkinSaved');

    $this->travel(1)->days();
    $historial = $this->getJson('/api/walkins?view=history')->assertOk()->json();
    expect($historial['entries'])->not->toBeEmpty();
    $this->assertContrato($historial, 'sin-cita', 'WalkinBoardData');
});

it('el kiosko sigue el contrato', function () {
    \Tests\TestCase::forgetCaches();
    $code = $this->co->tenant->code;

    $info = $this->getJson("/api/kiosk/{$code}")->assertOk()->json();
    expect($info['services'])->not->toBeEmpty();
    $this->assertContrato($info, 'sin-cita', 'KioskData');

    $this->assertContrato($this->getJson("/api/kiosk/{$code}/choices?service_id={$this->servicio->id}")->assertOk()->json(), 'sin-cita', 'KioskChoices');
    $this->assertContrato($this->postJson("/api/kiosk/{$code}/lookup", ['phone' => '955444333'])->assertOk()->json(), 'sin-cita', 'KioskLookup');
    $this->assertContrato(
        $this->postJson("/api/kiosk/{$code}/queue", ['phone' => '955444333', 'name' => 'Kiosko Persona', 'service_id' => $this->servicio->id])->assertCreated()->json(),
        'sin-cita',
        'KioskTicket',
    );
});

it('el contrato de atención sin cita está completo y sus rutas existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/sin-cita.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});
