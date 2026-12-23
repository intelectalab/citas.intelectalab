<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-03-10T15:00:00Z'));
    $this->co = $this->company();
    $this->setRules($this->co->tenant, ['pos.pay_before_service' => true, 'penalties.enabled' => true, 'cancel.late_fee_percent' => 50, 'cancel.window_hours' => 24, 'cancel.late_online' => true, 'noshow.keep_deposit' => true]);
    $this->servicio = $this->servicePriced($this->co->tenant, 80, 'Manicure');
    $this->ana = $this->professional($this->co, 'Ana Torres');
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    $this->numero = 0;

    $this->paquete = (string) Str::uuid();
    DB::table('customer_packages')->insert([
        'id' => $this->paquete, 'tenant_id' => $this->co->tenant->id, 'code' => 'PQ-0001', 'customer_id' => $this->clienta->id, 'name' => 'Pack manos',
        'price' => 200, 'conditions' => json_encode(['late_policy' => 'return']), 'expires_at' => now()->addYear(),
    ]);

    $this->cita = function (string $inicio, string $estado, array $extra = []): string {
        $id = (string) Str::uuid();
        $desde = now()->copy()->modify($inicio);
        DB::table('appointments')->insert($extra + [
            'id' => $id, 'tenant_id' => $this->co->tenant->id, 'code' => 'C-' . str_pad((string) ++$this->numero, 4, '0', STR_PAD_LEFT), 'branch_id' => $this->co->branch->id,
            'customer_id' => $this->clienta->id, 'service_id' => $this->servicio->id, 'professional_id' => $this->ana->id,
            'starts_at' => $desde, 'ends_at' => $desde->copy()->addMinutes(30), 'status' => $estado, 'source' => 'online', 'price' => 80, 'currency' => 'PEN',
        ]);

        return $id;
    };

    $this->venta = function (string $cita, string $estado, float $adelanto = 0): string {
        $id = (string) Str::uuid();
        DB::table('sales')->insert([
            'id' => $id, 'tenant_id' => $this->co->tenant->id, 'branch_id' => $this->co->branch->id, 'customer_id' => $this->clienta->id, 'appointment_id' => $cita,
            'code' => 'V-' . Str::upper(Str::random(8)), 'status' => $estado, 'subtotal' => 80, 'total' => 80, 'paid' => $estado === 'paid' ? 80 : $adelanto, 'balance' => $estado === 'paid' ? 0 : 80 - $adelanto,
        ]);
        DB::table('sale_items')->insert(['tenant_id' => $this->co->tenant->id, 'sale_id' => $id, 'item_type' => 'service', 'description' => 'Manicure', 'quantity' => 1, 'unit_price' => 80, 'total' => 80, 'appointment_id' => $cita]);
        if ($adelanto > 0) {
            DB::table('payments')->insert(['tenant_id' => $this->co->tenant->id, 'branch_id' => $this->co->branch->id, 'sale_id' => $id, 'method' => 'deposit', 'status' => 'confirmed', 'amount' => $adelanto]);
        }

        return $id;
    };

    $this->encuesta = fn (string $cita, array $extra) => DB::table('surveys')->insert($extra + [
        'tenant_id' => $this->co->tenant->id, 'appointment_id' => $cita, 'customer_id' => $this->clienta->id, 'token' => 'encuesta-' . Str::random(20), 'send_at' => now(), 'expires_at' => now()->addDays(5),
    ]);

    $this->grupo = function (int $n): array {
        $porPagar = ($this->cita)("+" . (3 + $n) . " days", 'confirmed');
        $adelanto = ($this->cita)("+" . (4 + $n) . " days +1 hour", 'pending');
        ($this->venta)($adelanto, 'partial', 24);
        $pagada = ($this->cita)("+" . (5 + $n) . " days +2 hours", 'confirmed');
        ($this->venta)($pagada, 'paid');
        $tarde = ($this->cita)("+" . (60 + $n * 31) . " minutes", 'confirmed');
        ($this->venta)($tarde, 'partial', 10);
        $paquete = ($this->cita)("+" . (6 + $n) . " days +3 hours", 'confirmed', ['customer_package_id' => $this->paquete]);
        $calificada = ($this->cita)("-" . (2 + $n) . " days", 'completed');
        ($this->encuesta)($calificada, ['status' => 'answered', 'score' => 8, 'comment' => 'Muy bien', 'photo_path' => 'surveys/foto.jpg']);
        $porCalificar = ($this->cita)("-" . (2 + $n) . " days +2 hours", 'completed');
        ($this->encuesta)($porCalificar, ['status' => 'sent']);
        $sinEncuesta = ($this->cita)("-" . (2 + $n) . " days +4 hours", 'cancelled', ['source' => 'staff']);

        return compact('porPagar', 'adelanto', 'pagada', 'tarde', 'paquete', 'calificada', 'porCalificar', 'sinEncuesta');
    };

    $this->contar = function (string $ruta): int {
        $this->as($this->clienta)->getJson($ruta)->assertOk();
        $this->as($this->clienta);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($ruta)->assertOk();
        $total = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $total;
    };
});

it('el portal hace las mismas consultas con 8 citas que con 48', function () {
    ($this->grupo)(0);
    $pocas = ($this->contar)('/api/portal/overview');

    foreach (range(1, 5) as $n) {
        ($this->grupo)($n);
    }

    $muchas = ($this->contar)('/api/portal/overview');
    expect($this->getJson('/api/portal/overview')->json('appointments'))->toHaveCount(48)
        ->and($muchas)->toBeLessThanOrEqual($pocas)
        ->and($muchas)->toBeLessThanOrEqual(50);
});

it('ver citas más antiguas tampoco consulta cita por cita', function () {
    foreach (range(0, 5) as $n) {
        $ultimo = ($this->grupo)($n);
    }

    $reciente = ($this->cita)('-1 hour', 'completed');
    expect(($this->contar)("/api/portal/appointments/older?before={$reciente}"))->toBeLessThan(30);
});

it('cada cita conserva su adelanto, su paquete, su encuesta y lo que falta pagar', function () {
    $c = ($this->grupo)(0);
    $filas = collect($this->as($this->clienta)->getJson('/api/portal/overview')->assertOk()->json('appointments'))->keyBy('id');

    expect($filas[$c['porPagar']]['pay_on_arrival'])->toBeTrue()
        ->and($filas[$c['porPagar']]['deposit'])->toBeNull()
        ->and($filas[$c['pagada']]['pay_on_arrival'])->toBeFalse()
        ->and($filas[$c['adelanto']]['deposit']['amount'])->toEqual(24)
        ->and($filas[$c['adelanto']]['deposit']['balance'])->toEqual(56)
        ->and($filas[$c['tarde']]['late_cancel']['fee'])->toEqual(30)
        ->and($filas[$c['tarde']]['late_cancel']['deposit_kept'])->toBeTrue()
        ->and($filas[$c['paquete']]['package']['code'])->toBe('PQ-0001')
        ->and($filas[$c['paquete']]['package']['late_policy'])->toBe('return')
        ->and($filas[$c['paquete']]['pay_on_arrival'])->toBeFalse()
        ->and($filas[$c['calificada']]['review']['stars'])->toBe(4)
        ->and($filas[$c['calificada']]['review']['photo'])->toBeTrue()
        ->and($filas[$c['porCalificar']]['review']['url'])->toStartWith('/encuesta/')
        ->and($filas[$c['sinEncuesta']]['review'])->toBeNull();
});
