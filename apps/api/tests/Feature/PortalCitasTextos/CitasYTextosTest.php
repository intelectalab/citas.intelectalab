<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company();
    $this->servicio = $this->servicePriced($this->co->tenant, 80, 'Manicure');
    $this->ana = $this->professional($this->co, 'Ana Torres');
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
});

it('el control del portal dice qué servicio toca reservar', function () {
    \App\Models\Recall::create([
        'tenant_id' => $this->co->tenant->id, 'customer_id' => $this->clienta->id, 'service_id' => $this->servicio->id,
        'label' => 'Control de uñas', 'due_date' => now()->addDays(3)->format('Y-m-d'), 'status' => 'pending',
    ]);

    $this->as($this->clienta)->getJson('/api/portal/overview')->assertOk()->assertJsonPath('controls.0.service_id', $this->servicio->id);
});

it('el enlace de la cita trae la dirección de la sede', function () {
    DB::table('branches')->where('id', $this->co->branch->id)->update(['address' => 'Av. Larco 123', 'district' => 'Miraflores', 'department' => 'Lima']);
    $cita = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '10:00'))->assertCreated()->json();
    $token = basename(\App\Support\AppointmentLinks::url(\App\Models\Appointment::find($cita['id'])));

    $respuesta = $this->getJson("/api/public/appointment/{$token}")->assertOk()->assertJsonPath('branch_address', 'Av. Larco 123, Miraflores, Lima');
    $this->assertContrato($respuesta->json(), 'reserva', 'AppointmentLinkData');
});

it('sin dirección registrada, el enlace de la cita no inventa ninguna', function () {
    DB::table('branches')->where('id', $this->co->branch->id)->update(['address' => null, 'district' => null, 'department' => null]);
    $cita = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '10:00'))->assertCreated()->json();
    $token = basename(\App\Support\AppointmentLinks::url(\App\Models\Appointment::find($cita['id'])));

    $this->getJson("/api/public/appointment/{$token}")->assertOk()->assertJsonPath('branch_address', null);
});

it('el saldo pendiente que muestra una cita no cuenta la venta de esa misma cita', function () {
    $cita = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '10:00'))->assertCreated()->json();
    $vender = function (float $saldo, ?string $cita, bool $enCabecera = false) {
        $id = (string) Str::uuid();
        DB::table('sales')->insert([
            'id' => $id, 'tenant_id' => $this->co->tenant->id, 'branch_id' => $this->co->branch->id, 'customer_id' => $this->clienta->id, 'appointment_id' => $enCabecera ? $cita : null,
            'code' => 'V-' . Str::upper(Str::random(8)), 'status' => 'pending', 'total' => $saldo, 'balance' => $saldo,
        ]);
        DB::table('sale_items')->insert(['tenant_id' => $this->co->tenant->id, 'sale_id' => $id, 'item_type' => 'service', 'description' => 'Manicure', 'quantity' => 1, 'unit_price' => $saldo, 'total' => $saldo, 'appointment_id' => $cita]);
    };
    $saldo = fn () => $this->as($this->co->owner)->getJson("/api/appointments/{$cita['id']}")->assertOk()->json('customer_profile.balance');

    $vender(80, $cita['id']);
    expect($saldo())->toEqual(0);

    $vender(35, null);
    expect($saldo())->toEqual(35);
});

it('los avisos al desactivar o eliminar a un profesional no suponen que es hombre', function () {
    $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '10:00'))->assertCreated();

    $borrar = $this->as($this->co->owner)->deleteJson("/api/professionals/{$this->ana->id}")->assertStatus(409)->json('message');
    expect($borrar)->not->toContain('Desactívalo')->toContain('su historia');

    $inactivo = DB::table('statuses')->where('slug', 'inactive')->whereIn('module_id', DB::table('status_modules')->where('name', 'professionals')->select('id'))->value('id');
    $aviso = $this->putJson("/api/professionals/{$this->ana->id}", ['status_id' => $inactivo, 'future_action' => 'keep'])->assertOk()->json('notice');
    expect($aviso)->toBe('Se desactivó. Ya no puede entrar al sistema. Su cita por venir sigue agendada: pásala a otra persona desde Citas.');
});
