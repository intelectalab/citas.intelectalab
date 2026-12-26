<?php

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->co = $this->company();
    $this->pro = $this->professional($this->co, 'Ana Torres');
    $this->servicio = $this->servicePriced($this->co->tenant, 80, 'Corte');
    $this->dia = $this->workday($this->co->tenant);
    $this->regla = $this->as($this->co->owner)->postJson('/api/off-peak-prices', [
        'name' => 'Mañanas', 'weekdays' => [0, 1, 2, 3, 4, 5, 6], 'starts_local' => '09:00', 'ends_local' => '13:00', 'percent' => 25,
    ])->assertCreated()->json();
});

it('el precio en horas vacías, la agenda y los horarios siguen el contrato', function () {
    $this->assertContrato($this->regla, 'servicios', 'OffPeakPrice');
    $this->assertContrato($this->getJson('/api/off-peak-prices')->assertOk()->json(), 'servicios', 'OffPeakPricesData');
    $this->assertContrato($this->getJson('/api/appointments/context')->assertOk()->json(), 'agenda', 'AppointmentContext');
    $horas = $this->getJson('/api/appointments/availability?' . http_build_query(['service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'date' => $this->dia->format('Y-m-d'), 'with_busy' => 1]))->assertOk()->json();
    $this->assertContrato($horas, 'agenda', 'Availability');
    expect($horas['offers'])->not->toBeEmpty();
});

it('la próxima cita y el buscador siguen el contrato', function () {
    $clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    $cita = $this->postJson('/api/appointments', [
        'customer_id' => $clienta->id, 'service_id' => $this->servicio->id, 'professional_id' => $this->pro->id, 'branch_id' => $this->co->branch->id, 'starts_at' => $this->at($this->co->tenant, '10:00'),
    ])->assertCreated()->json();
    $this->assertContrato($cita, 'agenda', 'Appointment');
    DB::table('appointments')->where('id', $cita['id'])->update(['status' => 'completed', 'starts_at' => now()->subDay()->toIso8601String(), 'ends_at' => now()->subDay()->addHour()->toIso8601String()]);
    $venta = $this->sell($this->co, [['type' => 'appointment', 'id' => $cita['id']]]);
    $proxima = $this->as($this->co->owner)->getJson("/api/sales/{$venta['id']}/next-visit")->assertOk()->json();
    $this->assertContrato($proxima, 'ventas', 'NextVisit');
    expect($proxima['options'])->not->toBeEmpty();

    foreach ($this->getJson('/api/customers?pick=1')->assertOk()->json('data') as $fila) {
        $this->assertContrato($fila, 'clientes', 'PickedCustomer');
        expect($fila['last_service'])->not->toBeNull();
    }
});
