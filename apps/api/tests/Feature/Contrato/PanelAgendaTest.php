<?php

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->co = $this->company();
    $this->servicio = $this->servicePriced($this->co->tenant, 60, 'Pedicure');
    DB::table('services')->where('id', $this->servicio->id)->update(['duration_minutes' => 60, 'online_booking' => true, 'requires_deposit' => false]);
    $this->servicio = DB::table('services')->where('id', $this->servicio->id)->first();
    $this->ana = $this->professional($this->co, 'Ana Torres');
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    DB::table('customers')->where('id', $this->clienta->id)->update(['phone' => '987654321']);
    $this->dia = $this->workday($this->co->tenant)->format('Y-m-d');
    $this->cita = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, "{$this->dia}T10:00")->assertCreated()->json();
    $this->as($this->co->owner)->postJson("/api/appointments/{$this->cita['id']}/status", ['status' => 'confirmed'])->assertOk();
});

it('la cita creada y su detalle siguen el contrato', function () {
    $this->assertContrato($this->cita, 'agenda', 'Appointment');
    $this->assertContrato($this->getJson("/api/appointments/{$this->cita['id']}")->assertOk()->json(), 'agenda', 'Appointment');
});

it('la lista de citas sigue el contrato', function () {
    $lista = $this->as($this->co->owner)->getJson("/api/appointments?date={$this->dia}&with_paid=1")->assertOk()->json();

    expect($lista)->toHaveCount(1);
    foreach ($lista as $cita) {
        $this->assertContrato($cita, 'agenda', 'Appointment');
    }
});

it('el día, la semana y el contexto siguen el contrato', function () {
    $hasta = \Illuminate\Support\Carbon::parse($this->dia)->addDays(6)->format('Y-m-d');
    $branch = $this->co->branch->id;

    $this->assertContrato($this->as($this->co->owner)->getJson("/api/appointments/day?date={$this->dia}&branch_id={$branch}")->assertOk()->json(), 'agenda', 'AgendaDay');
    $this->assertContrato($this->getJson("/api/appointments/range?from={$this->dia}&to={$hasta}&branch_id={$branch}")->assertOk()->json(), 'agenda', 'AgendaRange');
    $this->assertContrato($this->getJson('/api/appointments/context')->assertOk()->json(), 'agenda', 'AppointmentContext');
});

it('los horarios libres, los avisos del cliente y los tiempos siguen el contrato', function () {
    $branch = $this->co->branch->id;

    $this->assertContrato($this->as($this->co->owner)->getJson("/api/appointments/availability?service_id={$this->servicio->id}&branch_id={$branch}&date={$this->dia}&with_busy=1")->assertOk()->json(), 'agenda', 'Availability');
    $this->assertContrato($this->getJson("/api/appointments/customer-notes?customer_id={$this->clienta->id}&service_id={$this->servicio->id}")->assertOk()->json(), 'agenda', 'CustomerNotes');
    $this->assertContrato($this->getJson("/api/appointments/metrics?from={$this->dia}&to={$this->dia}")->assertOk()->json(), 'agenda', 'AttentionMetrics');
});

it('los parecidos y el cambio en lote siguen el contrato', function () {
    $parecidos = $this->as($this->co->owner)->postJson('/api/appointments/customer-duplicates', ['phone' => '987654321'])->assertOk()->json();

    expect($parecidos['matches'])->not->toBeEmpty();
    $this->assertContrato($parecidos, 'agenda', 'CustomerDuplicates');
    $this->assertContrato($this->postJson('/api/appointments/bulk-status', ['ids' => [$this->cita['id']], 'status' => 'cancelled', 'reason' => 'Pidió cambiar'])->assertOk()->json(), 'agenda', 'BulkStatusResult');
});

it('el contrato de la agenda está completo y sus rutas existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/agenda.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});
