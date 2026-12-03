<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2027-03-24 18:00', 'America/Lima'));
    $this->co = $this->company(['modules_off' => []]);
    $this->servicio = $this->servicePriced($this->co->tenant, 100, 'Servicio del panel');
    $this->pro = $this->professional($this->co, 'Carla Panel');

    $this->cita = function (string $cuando, string $estado, ?object $cliente = null) {
        $cliente ??= $this->customer($this->co->tenant);
        $inicio = Carbon::parse($cuando, 'America/Lima');
        DB::table('appointments')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'branch_id' => $this->co->branch->id,
            'customer_id' => $cliente->id, 'service_id' => $this->servicio->id, 'professional_id' => $this->pro->id,
            'code' => 'CIT-' . Str::upper(Str::random(6)), 'status' => $estado, 'price' => 100,
            'starts_at' => $inicio->toIso8601String(), 'ends_at' => $inicio->copy()->addHour()->toIso8601String(), 'completed_at' => $estado === 'completed' ? $inicio->copy()->addHour()->toIso8601String() : null,
            'source' => 'backoffice', 'created_at' => $inicio->copy()->subDay()->toIso8601String(), 'updated_at' => now(),
        ]);
    };

    $this->venta = function (float $monto, ?string $cuando = null) {
        $s = $this->servicePriced($this->co->tenant, $monto, 'Venta ' . Str::random(4));
        $venta = $this->sell($this->co, [['type' => 'service', 'id' => $s->id]], ['customer_id' => $this->customer($this->co->tenant)->id]);
        $this->pay($this->co, $venta['id'], ['method' => 'cash', 'amount' => $venta['total']])->assertOk();

        if ($cuando) {
            $fecha = Carbon::parse($cuando, 'America/Lima')->toIso8601String();
            DB::table('sales')->where('id', $venta['id'])->update(['paid_at' => $fecha, 'created_at' => $fecha]);
            DB::table('payments')->where('sale_id', $venta['id'])->update(['confirmed_at' => $fecha, 'created_at' => $fecha]);
        }
    };

    $this->panel = fn () => $this->as($this->co->owner)->getJson('/api/dashboard')->assertOk()->json();
    $this->reporte = fn (array $q) => $this->as($this->co->owner)->getJson('/api/reports?' . http_build_query($q))->assertOk()->json('data');
});

it('atendidas y no asistió del mes cuadran con el reporte de citas de los últimos 30 días', function () {
    ($this->cita)('2027-03-24 09:00', 'completed');
    ($this->cita)('2027-03-10 10:00', 'completed');
    ($this->cita)('2027-02-23 10:00', 'completed');
    ($this->cita)('2027-02-22 10:00', 'completed');
    ($this->cita)('2027-03-15 10:00', 'no_show');
    ($this->cita)('2027-02-22 11:00', 'no_show');
    ($this->cita)('2027-03-12 10:00', 'cancelled');

    $panel = ($this->panel)()['month'];
    $reporte = ($this->reporte)(['tab' => 'appointments', 'period' => '30'])['summary'];
    $total = $panel['attended'] + $panel['no_show'] + $panel['cancelled'];

    expect($panel['attended'])->toBe(3)
        ->and($panel['attended'])->toBe($reporte['completed'])
        ->and((int) round($panel['no_show'] * 100 / $total))->toBe($reporte['no_show'])
        ->and((int) round($panel['cancelled'] * 100 / $total))->toBe($reporte['cancelled']);
});

it('ventas y ticket promedio del panel cuadran con el reporte de ventas de los últimos 30 días', function () {
    $this->openCash($this->co);
    ($this->venta)(120);
    ($this->venta)(80, '2027-03-01 12:00');
    ($this->venta)(300, '2027-02-23 09:00');
    ($this->venta)(650, '2027-02-20 09:00');

    $panel = ($this->panel)()['month'];
    $reporte = ($this->reporte)(['tab' => 'sales', 'period' => '30'])['summary'];

    expect($panel['sales'])->toBe(3)
        ->and($panel['sales'])->toBe($reporte['sales'])
        ->and(money($panel['ticket']))->toBe(money($reporte['ticket']));
});

it('lo cobrado hoy cuadra con lo cobrado en el reporte de ventas de hoy', function () {
    $this->openCash($this->co);
    ($this->venta)(150);
    ($this->venta)(50);
    ($this->venta)(70, '2027-03-23 12:00');

    $hoy = ['tab' => 'sales', 'period' => 'custom', 'from' => '2027-03-24', 'to' => '2027-03-24'];

    expect(money(($this->panel)()['today']['value']))->toBe(200.0)
        ->and(money(($this->panel)()['today']['value']))->toBe(money(($this->reporte)($hoy)['summary']['income']));
});

it('clientes nuevos del mes cuadran con el reporte de clientes del mes en curso', function () {
    foreach (['2027-03-02', '2027-03-20', '2027-02-27'] as $dia) {
        $c = $this->customer($this->co->tenant);
        DB::table('customers')->where('id', $c->id)->update(['created_at' => Carbon::parse("{$dia} 10:00", 'America/Lima')->toIso8601String()]);
    }

    $panel = ($this->panel)()['month']['new_customers'];
    $reporte = ($this->reporte)(['tab' => 'customers', 'period' => 'month'])['summary'];

    expect($panel)->toBe(collect($reporte)->get('new'))->and($panel)->toBeGreaterThanOrEqual(2);
});

it('la ocupación de hoy cuadra con la del reporte de citas de hoy', function () {
    ($this->cita)('2027-03-24 09:00', 'completed');
    ($this->cita)('2027-03-24 11:00', 'confirmed');
    ($this->cita)('2027-03-24 13:00', 'cancelled');

    $hoy = ['tab' => 'appointments', 'period' => 'custom', 'from' => '2027-03-24', 'to' => '2027-03-24'];

    expect(($this->panel)()['today']['occupancy'])->toBe(($this->reporte)($hoy)['summary']['occupancy'])
        ->and(($this->panel)()['today']['occupancy'])->toBeGreaterThan(0);
});
