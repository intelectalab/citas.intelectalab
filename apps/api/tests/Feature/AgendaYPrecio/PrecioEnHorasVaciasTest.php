<?php

use App\Support\Assistant\Tools;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company();
    $this->pro = $this->professional($this->co, 'Ana Torres');
    $this->servicio = $this->servicePriced($this->co->tenant, 80, 'Masaje');
    DB::table('services')->where('id', $this->servicio->id)->update(['duration_minutes' => 60]);
    $this->dia = $this->workday($this->co->tenant);
    $this->regla = fn (array $mas = []) => $this->as($this->co->owner)->postJson('/api/off-peak-prices', $mas + [
        'name' => 'Mañanas', 'weekdays' => [$this->dia->dayOfWeek], 'starts_local' => '10:00', 'ends_local' => '13:00', 'percent' => 25,
    ]);
    $this->cita = fn (string $hora, array $mas = []) => $this->book($this->co, $this->customer($this->co->tenant), $this->servicio, $this->pro, $this->at($this->co->tenant, $hora), $mas);
    $this->slug = DB::table('tenants')->where('id', $this->co->tenant->id)->value('slug');
});

it('se aplica por la hora de inicio: a las 12:00 sí y a las 13:00 no', function () {
    ($this->regla)()->assertCreated();
    $dentro = ($this->cita)('12:00')->assertCreated()->json();
    $fuera = ($this->cita)('13:00')->assertCreated()->json();

    expect((float) $dentro['price'])->toBe(60.0)->and((float) $dentro['list_price'])->toBe(80.0)->and($dentro['off_peak_percent'])->toBe(25)
        ->and((float) $fuera['price'])->toBe(80.0)->and($fuera['off_peak_percent'])->toBeNull();
});

it('si dos descuentos coinciden vale el mayor y no se suman', function () {
    ($this->regla)()->assertCreated();
    ($this->regla)(['percent' => 40, 'service_ids' => [$this->servicio->id]])->assertCreated();
    expect((float) ($this->cita)('10:00')->assertCreated()->json('price'))->toBe(48.0);
});

it('no cuenta si está apagado, vencido, es de otro servicio o de otra sede', function () {
    $otro = $this->servicePriced($this->co->tenant, 30, 'Otro');
    $sede = $this->branch($this->co);
    ($this->regla)(['active' => false])->assertCreated();
    ($this->regla)(['service_ids' => [$otro->id]])->assertCreated();
    ($this->regla)(['branch_id' => $sede->id])->assertCreated();
    ($this->regla)(['ends_on' => now('America/Lima')->toDateString()])->assertCreated();
    expect((float) ($this->cita)('10:00')->assertCreated()->json('price'))->toBe(80.0);
});

it('el precio es el mismo en el panel, la reserva pública, la IA, el enlace de pago y el cobro', function () {
    ($this->regla)()->assertCreated();
    $this->openCash($this->co);
    DB::table('services')->where('id', $this->servicio->id)->update(['online_booking' => true, 'requires_deposit' => true, 'deposit_type' => 'percent', 'deposit_value' => 50]);
    $fecha = $this->dia->format('Y-m-d');
    $ia = (new Tools($this->co->tenant, null, (object) ['id' => null, 'channel' => 'whatsapp']))->run('buscar_horarios', ['service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'date' => $fecha]);

    $panel = $this->as($this->co->owner)->getJson('/api/appointments/availability?' . http_build_query(['service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'date' => $fecha]))->assertOk()->json('offers');
    $publica = $this->getJson("/api/public/booking/{$this->slug}/availability?" . http_build_query(['service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'date' => $fecha]))->assertOk()->json('offers');

    expect((float) $panel['10:00']['price'])->toBe(60.0)
        ->and((float) $publica['10:00']['price'])->toBe(60.0)
        ->and((float) $publica['10:00']['deposit_amount'])->toBe(30.0)
        ->and($publica)->not->toHaveKey('13:00')
        ->and(json_encode($ia['horas_con_descuento'] ?? null))->toContain('60');

    $cita = ($this->cita)('10:00')->assertCreated()->json();
    $venta = $this->sell($this->co, [['type' => 'appointment', 'id' => $cita['id']]]);
    expect((float) $venta['total'])->toBe(60.0);
});

it('el enlace de pago respeta el precio que se mostró aunque después cambie el descuento', function () {
    $regla = ($this->regla)()->assertCreated()->json('id');
    DB::table('services')->where('id', $this->servicio->id)->update(['online_booking' => true, 'requires_deposit' => true, 'deposit_type' => 'percent', 'deposit_value' => 50]);
    $clienta = $this->customer($this->co->tenant);
    $token = $this->as($clienta)->postJson('/api/portal/appointments', [
        'service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'professional_id' => $this->pro->id, 'starts_at' => $this->at($this->co->tenant, '10:00'), 'price' => 1,
    ])->assertStatus(202)->json('deposit.token');
    $this->as($this->co->owner)->deleteJson("/api/off-peak-prices/{$regla}")->assertNoContent();

    $enlace = $this->getJson("/api/pay/{$token}")->assertOk()->json();
    expect(json_encode($enlace))->toContain('"off_peak_percent":25');
    $this->postJson("/api/pay/{$token}/simulate", ['result' => 'approved'])->assertOk();
    $cita = DB::table('appointments')->where('customer_id', $clienta->id)->first();

    expect((float) $cita->price)->toBe(60.0)->and((float) $cita->list_price)->toBe(80.0)
        ->and((float) DB::table('payments')->where('tenant_id', $this->co->tenant->id)->sum('amount'))->toBe(30.0);
});

it('un adelanto fijo no baja, pero nunca pasa del precio final', function () {
    ($this->regla)(['percent' => 90])->assertCreated();
    DB::table('services')->where('id', $this->servicio->id)->update(['online_booking' => true, 'requires_deposit' => true, 'deposit_type' => 'amount', 'deposit_value' => 20]);
    $oferta = $this->getJson("/api/public/booking/{$this->slug}/availability?" . http_build_query(['service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'date' => $this->dia->format('Y-m-d')]))->assertOk()->json('offers')['10:00'];
    expect((float) $oferta['price'])->toBe(8.0)->and((float) $oferta['deposit_amount'])->toBe(8.0);
});

it('al mover la cita se recalcula, salvo que ya tenga un cobro', function () {
    ($this->regla)()->assertCreated();
    $id = ($this->cita)('10:00')->assertCreated()->json('id');
    $mover = fn (string $hora) => $this->as($this->co->owner)->postJson("/api/appointments/{$id}/reschedule", ['starts_at' => $this->at($this->co->tenant, $hora)])->assertOk()->json();

    expect((float) $mover('15:00')['price'])->toBe(80.0)
        ->and((float) $mover('11:00')['price'])->toBe(60.0);

    $this->openCash($this->co);
    $venta = $this->sell($this->co, [['type' => 'appointment', 'id' => $id]]);
    $this->pay($this->co, $venta['id'], ['method' => 'cash', 'amount' => 60])->assertOk();
    $movida = $mover('16:00');
    expect((float) $movida['price'])->toBe(60.0)->and($movida['price_change']['kept'])->toBeTrue();
});

it('un precio puesto a mano no cambia al mover la cita', function () {
    ($this->regla)()->assertCreated();
    $id = ($this->cita)('15:00')->assertCreated()->json('id');
    DB::table('appointments')->where('id', $id)->update(['price' => 70]);
    $res = $this->as($this->co->owner)->postJson("/api/appointments/{$id}/reschedule", ['starts_at' => $this->at($this->co->tenant, '10:00')])->assertOk()->json();
    expect((float) $res['price'])->toBe(70.0);
});

it('nadie puede enviar su propio precio al agendar', function () {
    ($this->regla)()->assertCreated();
    $res = ($this->cita)('10:00', ['price' => 1, 'list_price' => 1, 'off_peak_percent' => 90])->assertCreated()->json();
    expect((float) $res['price'])->toBe(60.0)->and($res['off_peak_percent'])->toBe(25);
});

it('valida los datos y cuida permisos y empresas', function () {
    ($this->regla)(['percent' => 91])->assertUnprocessable();
    ($this->regla)(['weekdays' => []])->assertUnprocessable();
    ($this->regla)(['ends_local' => '09:00'])->assertUnprocessable();
    $id = ($this->regla)()->assertCreated()->json('id');

    $recepcion = $this->staff($this->co, 'reception');
    $this->as($recepcion)->deleteJson("/api/off-peak-prices/{$id}")->assertForbidden();

    $otra = $this->company();
    $this->as($otra->owner)->getJson('/api/off-peak-prices')->assertOk()->assertJsonCount(0, 'items');
    $this->as($otra->owner)->deleteJson("/api/off-peak-prices/{$id}")->assertNotFound();

    $this->as($this->co->owner)->putJson("/api/off-peak-prices/{$id}", ['name' => 'Tardes', 'weekdays' => [1], 'starts_local' => '15:00', 'ends_local' => '18:00', 'percent' => 10])->assertOk();
    $this->as($this->co->owner)->deleteJson("/api/off-peak-prices/{$id}")->assertNoContent();
    expect(DB::table('audit_events')->where('tenant_id', $this->co->tenant->id)->whereIn('action', ['off_peak.created', 'off_peak.updated', 'off_peak.deleted'])->count())->toBe(3);
});

it('sugiere las horas más flojas y deja de sugerir las que ya tienen descuento', function () {
    DB::table('tenants')->where('id', $this->co->tenant->id)->update(['created_at' => now()->subDays(100)]);
    DB::table('professional_schedules')->where('professional_id', $this->pro->id)->where('weekday', '!=', 2)->delete();
    DB::table('professional_schedules')->where('professional_id', $this->pro->id)->update(['starts_local' => '08:00', 'ends_local' => '14:00']);
    DB::table('holidays')->where('tenant_id', $this->co->tenant->id)->delete();
    $martes = now('America/Lima')->startOfDay()->previous(2);

    foreach (range(0, 6) as $i) {
        $inicio = $martes->copy()->subWeeks($i)->setTime(8, 0);
        DB::table('appointments')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'code' => "CIT-V{$i}", 'branch_id' => $this->co->branch->id, 'customer_id' => $this->customer($this->co->tenant)->id,
            'service_id' => $this->servicio->id, 'professional_id' => $this->pro->id, 'starts_at' => $inicio->toIso8601String(), 'ends_at' => $inicio->copy()->addHours(3)->toIso8601String(), 'status' => 'completed',
            'price' => 80, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    $sugeridas = fn () => $this->as($this->co->owner)->getJson('/api/off-peak-prices')->assertOk()->json('suggestions');
    expect($sugeridas())->toBe([['weekday' => 2, 'starts_local' => '11:00', 'ends_local' => '14:00', 'occupancy' => 0]]);

    DB::table('tenants')->where('id', $this->co->tenant->id)->update(['created_at' => now()]);
    expect($sugeridas())->toHaveCount(1);

    ($this->regla)(['weekdays' => [2], 'starts_local' => '11:00', 'ends_local' => '14:00'])->assertCreated();
    expect($sugeridas())->toBe([]);
});
