<?php

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->servicio = $this->servicePriced($this->co->tenant, 80, 'Manicure');
    $this->ana = $this->professional($this->co, 'Ana Torres');
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
});

it('el saldo pendiente del detalle de la cita no cuenta la venta de esa misma cita', function () {
    $cita = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '10:00'))->assertCreated()->json('id');

    $deEsta = $this->sell($this->co, [['type' => 'service', 'id' => $this->servicio->id]], ['customer_id' => $this->clienta->id]);
    DB::table('sales')->where('id', $deEsta['id'])->update(['appointment_id' => $cita, 'status' => 'partial', 'balance' => 56]);

    $saldo = fn () => $this->as($this->co->owner)->getJson("/api/appointments/{$cita}")->assertOk()->json('customer_profile.balance');

    expect((float) $saldo())->toBe(0.0);

    $anterior = $this->sell($this->co, [['type' => 'service', 'id' => $this->servicio->id]], ['customer_id' => $this->clienta->id]);
    DB::table('sales')->where('id', $anterior['id'])->update(['status' => 'pending', 'balance' => 80]);

    expect((float) $saldo())->toBe(80.0);
});
