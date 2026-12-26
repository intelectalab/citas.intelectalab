<?php

use App\Support\NextVisit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->co = $this->company();
    $this->pro = $this->professional($this->co, 'Ana Torres');
    $this->servicio = $this->servicePriced($this->co->tenant, 80, 'Masaje');
    DB::table('services')->where('id', $this->servicio->id)->update(['recall_days' => 21, 'recall_label' => 'Control']);
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    $this->openCash($this->co);
    $this->cita = $this->book($this->co, $this->clienta, $this->servicio, $this->pro, $this->at($this->co->tenant, '10:00'))->assertCreated()->json();
    $inicio = now('America/Lima')->subDay()->setTime(10, 0);
    DB::table('appointments')->where('id', $this->cita['id'])->update(['starts_at' => $inicio->toIso8601String(), 'ends_at' => $inicio->copy()->addHour()->toIso8601String(), 'status' => 'completed']);
    $this->venta = $this->sell($this->co, [['type' => 'appointment', 'id' => $this->cita['id']]]);
    $this->pay($this->co, $this->venta['id'], ['method' => 'cash', 'amount' => 80])->assertOk();
    $this->proxima = fn ($quien = null) => $this->as($quien ?? $this->co->owner)->getJson("/api/sales/{$this->venta['id']}/next-visit");
});

it('ofrece hasta tres horarios cerca del día que toca, a su hora y con su profesional, y se agendan con un toque', function () {
    $res = ($this->proxima)()->assertOk()->json();

    expect($res['existing'])->toBeNull()->and($res['options'])->toHaveCount(3);
    $primera = Carbon::parse($res['options'][0]['starts_local']);
    expect((int) round(now('America/Lima')->subDay()->startOfDay()->diffInDays(Carbon::parse($primera->format('Y-m-d'), 'America/Lima'))))->toBeGreaterThanOrEqual(21)->toBeLessThan(26)
        ->and($primera->format('H:i'))->toBe('10:00')
        ->and($res['options'][0]['professional_id'])->toBe($this->pro->id);

    $op = $res['options'][0];
    $this->postJson('/api/appointments', ['customer_id' => $res['customer_id'], 'service_id' => $res['service_id'], 'professional_id' => $op['professional_id'], 'branch_id' => $op['branch_id'], 'starts_at' => $op['starts_local']])->assertCreated();

    $luego = ($this->proxima)()->assertOk()->json();
    expect($luego['options'])->toBe([])->and($luego['existing']['starts_local'])->toBe($op['starts_local']);
});

it('no ofrece nada en ventas anuladas, sin cliente o sin cita', function () {
    DB::table('sales')->where('id', $this->venta['id'])->update(['status' => 'void']);
    expect(($this->proxima)()->assertOk()->json('options'))->toBe([]);

    $suelta = $this->sell($this->co, [['type' => 'service', 'id' => $this->servicio->id]]);
    expect($this->as($this->co->owner)->getJson("/api/sales/{$suelta['id']}/next-visit")->assertOk()->json('options'))->toBe([]);
});

it('quien no puede crear citas no la ve', function () {
    $recepcion = $this->staff($this->co, 'reception');
    ($this->proxima)($recepcion)->assertOk();
    $rol = DB::table('user_roles')->where('user_id', $recepcion->id)->value('role_id');
    DB::table('role_permissions')->where('role_id', $rol)->whereIn('permission_id', DB::table('permissions')->where('name', 'agenda.create')->select('id'))->delete();
    ($this->proxima)(\App\Models\User::find($recepcion->id))->assertForbidden();
});

it('sin días de control usa la mitad de sus visitas o 30 días', function () {
    $d = fn (string $f) => Carbon::parse($f);
    expect(NextVisit::usualDays([$d('2026-06-30'), $d('2026-06-10'), $d('2026-05-21'), $d('2026-04-01')]))->toBe(20)
        ->and(NextVisit::usualDays([$d('2026-06-30'), $d('2026-06-10')]))->toBe(30)
        ->and(NextVisit::usualDays([]))->toBe(30);
});

it('si se cobra antes de atender, la cita cobrada no cuenta como la próxima', function () {
    $otra = $this->customer($this->co->tenant, 'Rosa', 'Medina');
    $cita = $this->book($this->co, $otra, $this->servicio, $this->pro, $this->at($this->co->tenant, '15:00'))->assertCreated()->json();
    $venta = $this->sell($this->co, [['type' => 'appointment', 'id' => $cita['id']]]);
    $this->pay($this->co, $venta['id'], ['method' => 'cash', 'amount' => 80])->assertOk();

    $res = $this->as($this->co->owner)->getJson("/api/sales/{$venta['id']}/next-visit")->assertOk()->json();
    expect($res['existing'])->toBeNull()->and($res['options'])->toHaveCount(3)
        ->and(substr($res['options'][0]['starts_local'], 0, 10))->toBeGreaterThan(substr($cita['starts_local'] ?? $this->at($this->co->tenant, '15:00'), 0, 10));
});
