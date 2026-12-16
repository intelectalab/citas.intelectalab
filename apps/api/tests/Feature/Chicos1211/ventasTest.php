<?php

use App\Models\Appointment;
use App\Models\WaitlistEntry;
use App\Support\AppointmentEvents;
use App\Support\Notifier;
use App\Support\PaymentLinks;
use App\Support\Waitlist;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->setRules($this->co->tenant, ['pos.pay_before_service' => false]);
    $this->clienta = $this->customer($this->co->tenant);
    $this->servicio = $this->servicePriced($this->co->tenant, 80, 'Corte de prueba');
    $this->ana = $this->professional($this->co, 'Ana Estilista');
    $this->cita = fn (int $dias = 3, string $hora = '10:00') => $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, $hora, $dias))->assertCreated()->json();
    $this->pasar = fn (string $id, string $estado, array $extra = []) => $this->as($this->co->owner)->postJson("/api/appointments/{$id}/status", ['status' => $estado] + $extra);
    $this->atender = function (string $id) {
        foreach (['confirmed', 'checked_in', 'in_progress', 'completed'] as $estado) {
            ($this->pasar)($id, $estado);
        }
    };
});

it('el código de un producto eliminado se puede volver a usar', function () {
    $this->as($this->co->owner)->postJson('/api/products', ['name' => 'Champú viejo', 'sku' => 'CH-01', 'price' => 20, 'kind' => 'both'])->assertCreated();
    $viejo = DB::table('products')->where('tenant_id', $this->co->tenant->id)->where('sku', 'CH-01')->first();
    $this->openCash($this->co);
    $venta = $this->sell($this->co, [['type' => 'product', 'id' => $viejo->id, 'quantity' => 1]]);
    $this->pay($this->co, $venta['id'], ['method' => 'cash', 'amount' => $venta['total']])->assertOk();

    $this->as($this->co->owner)->deleteJson("/api/products/{$viejo->id}")->assertOk();
    expect(DB::table('products')->where('id', $viejo->id)->value('deleted_at'))->not->toBeNull();

    $this->as($this->co->owner)->postJson('/api/products', ['name' => 'Champú nuevo', 'sku' => 'CH-01', 'price' => 25, 'kind' => 'both'])->assertCreated();
    $this->as($this->co->owner)->postJson('/api/products', ['name' => 'Otro', 'sku' => 'CH-01', 'price' => 25, 'kind' => 'both'])->assertStatus(422);
});

it('el inicio muestra lo cobrado en 30 días, no el valor de lo atendido', function () {
    $this->openCash($this->co);
    $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->servicio->id]]);
    $this->pay($this->co, $venta['id'], ['method' => 'cash', 'amount' => 80])->assertOk();

    expect(money($this->as($this->co->owner)->getJson('/api/dashboard')->assertOk()->json('month.value')))->toBe(80.0);
});

it('la agenda y la tabla de citas marcan lo pagado y lo que usa paquete', function () {
    $cita = ($this->cita)();
    $this->as($this->co->owner)->postJson("/api/appointments/{$cita['id']}/charge", ['method' => 'card', 'amount' => 80, 'reference' => 'V-1'])->assertOk();
    $dia = substr($cita['starts_at'], 0, 10);

    $agenda = $this->as($this->co->owner)->getJson("/api/appointments/day?date={$dia}&branch_id={$this->co->branch->id}")->assertOk()->json('appointments');
    $lista = $this->as($this->co->owner)->getJson("/api/appointments?date={$dia}&with_paid=1")->assertOk()->json();

    expect(collect($agenda)->firstWhere('id', $cita['id'])['paid'])->toBeTrue()
        ->and(collect($agenda)->firstWhere('id', $cita['id'])['with_package'])->toBeFalse()
        ->and(collect($lista)->firstWhere('id', $cita['id'])['paid'])->toBeTrue();
});

it('las atendidas sin cobrar siguen listadas al encender cobrar antes de atender', function () {
    $cita = ($this->cita)();
    $this->travelTo(\Illuminate\Support\Carbon::parse($this->at($this->co->tenant, '10:30'), 'America/Lima'));
    ($this->atender)($cita['id']);
    expect(Appointment::find($cita['id'])->status)->toBe(\App\Enums\AppointmentStatus::Completed);

    $this->setRules($this->co->tenant, ['pos.pay_before_service' => true]);

    $sinCobrar = $this->as($this->co->owner)->getJson('/api/sales')->assertOk()->json('unbilled');
    expect(collect($sinCobrar)->pluck('appointment_id')->all())->toContain($cita['id']);
});

it('la lista de ventas dice qué venta tiene adelanto por devolver', function () {
    $this->openCash($this->co);
    $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->servicio->id]]);
    DB::table('sales')->where('id', $venta['id'])->update(['deposit_outcome' => 'refund_due']);

    $fila = collect($this->as($this->co->owner)->getJson('/api/sales')->assertOk()->json('sales'))->firstWhere('id', $venta['id']);
    expect($fila['deposit_outcome'])->toBe('refund_due');
});

it('el punto de venta trae el código de barras para usar el lector', function () {
    $this->as($this->co->owner)->postJson('/api/products', ['name' => 'Cera', 'price' => 15, 'kind' => 'both', 'barcode' => '7750000000017'])->assertCreated();
    $productos = $this->as($this->co->owner)->getJson("/api/pos?branch_id={$this->co->branch->id}")->assertOk()->json('products');

    expect(collect($productos)->firstWhere('name', 'Cera')['barcode'])->toBe('7750000000017');
});

describe('faltas a reservas en línea', function () {
    beforeEach(function () {
        $this->setRules($this->co->tenant, ['booking.miss_action' => 'block', 'booking.miss_limit' => 1, 'booking.block_days' => 30, 'waitlist.enabled' => true]);
        $this->enLinea = function () {
            $cita = ($this->cita)();
            DB::table('appointments')->where('id', $cita['id'])->update(['source' => 'online', 'starts_at' => now()->subDay(), 'ends_at' => now()->subDay()->addHour()]);

            return Appointment::find($cita['id']);
        };
    });

    it('al llegar al límite avisa a la administración en la campana y le escribe al cliente', function () {
        $cita = ($this->enLinea)();
        $cita->update(['status' => 'no_show']);
        AppointmentEvents::record($cita, 'confirmed', 'no_show', $this->co->owner, null);

        $aviso = DB::table('user_notifications')->where('user_id', $this->co->owner->id)->where('type', 'customer.booking_blocked')->first();
        expect($aviso)->not->toBeNull()
            ->and($aviso->title)->toContain('ya no puede reservar en línea')
            ->and($aviso->link)->toBe("/customers/{$this->clienta->id}");
    });

    it('con el veto tampoco se anota en la lista de espera', function () {
        $cita = ($this->enLinea)();
        $cita->update(['status' => 'no_show']);

        $this->as($this->clienta)->postJson('/api/portal/waitlist', ['service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id])
            ->assertStatus(403)->assertJsonPath('code', 'BOOKING_BLOCKED');
    });
});

it('avisa al personal cuando a un paquete le queda 1 sesión', function () {
    $paquete = (object) ['id' => (string) Str::uuid(), 'name' => 'Paquete 5 cortes', 'customer_id' => $this->clienta->id, 'branch_id' => $this->co->branch->id];

    Notifier::packageAlert($this->co->tenant, $paquete, 'low', 1);

    expect(DB::table('user_notifications')->where('user_id', $this->co->owner->id)->where('type', 'package.low')->value('title'))->toContain('le queda 1 sesión');
});

it('avisa al crear una sucursal que quedó sin caja', function () {
    $this->setRules($this->co->tenant, ['cash.auto_register' => false]);

    $nueva = $this->as($this->co->owner)->postJson('/api/branches', ['name' => 'Sede Norte', 'timezone' => 'America/Lima'])->assertCreated()->json();
    expect($nueva['without_cash'])->toBeTrue();

    $this->setRules($this->co->tenant, ['cash.auto_register' => true]);
    expect($this->as($this->co->owner)->postJson('/api/branches', ['name' => 'Sede Sur', 'timezone' => 'America/Lima'])->assertCreated()->json('without_cash'))->toBeFalse();
});

describe('devolver por el mismo medio', function () {
    beforeEach(function () {
        $this->openCash($this->co, 500);
        $this->venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->servicio->id]]);
        $this->pay($this->co, $this->venta['id'], ['method' => 'card', 'amount' => 80])->assertOk();
    });

    it('sugiere la tarjeta y no deja devolver en efectivo lo cobrado con tarjeta', function () {
        $ficha = $this->as($this->co->owner)->getJson("/api/sales/{$this->venta['id']}")->assertOk()->json();

        expect($ficha['refund_suggested'])->toBe('card')
            ->and(collect($ficha['refund_methods'])->pluck('value')->all())->not->toContain('cash');

        $this->as($this->co->owner)->postJson("/api/sales/{$this->venta['id']}/refunds", ['amount' => 20, 'method' => 'cash', 'reason' => 'Prueba'])
            ->assertStatus(422)->assertJsonValidationErrors('method');
        $this->as($this->co->owner)->postJson("/api/sales/{$this->venta['id']}/refunds", ['amount' => 20, 'method' => 'card', 'reason' => 'Prueba'])->assertOk();
    });

    it('si la empresa apaga la regla, sí deja devolver en efectivo', function () {
        $this->setRules($this->co->tenant, ['pos.refund_same_method' => false]);

        $this->as($this->co->owner)->postJson("/api/sales/{$this->venta['id']}/refunds", ['amount' => 20, 'method' => 'cash', 'reason' => 'Prueba'])->assertOk();
    });
});

it('al devolver toda la venta el cupón recupera su uso', function () {
    $id = (string) Str::uuid();
    DB::table('coupons')->insert([
        'id' => $id, 'tenant_id' => $this->co->tenant->id, 'code' => 'VUELVE', 'discount_type' => 'amount', 'discount_value' => 10,
        'max_uses' => 5, 'used_count' => 0, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->openCash($this->co, 500);
    $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->servicio->id]], ['coupon_code' => 'VUELVE']);
    $this->pay($this->co, $venta['id'], ['method' => 'cash', 'amount' => $venta['total']])->assertOk();
    expect((int) DB::table('coupons')->where('id', $id)->value('used_count'))->toBe(1);

    $this->as($this->co->owner)->postJson("/api/sales/{$venta['id']}/refunds", ['amount' => $venta['total'], 'method' => 'cash', 'reason' => 'No quedó conforme'])->assertOk();

    expect((int) DB::table('coupons')->where('id', $id)->value('used_count'))->toBe(0);
});

describe('atender sin pago por excepción', function () {
    beforeEach(function () {
        $this->setRules($this->co->tenant, ['pos.pay_before_service' => true]);
        $this->c = ($this->cita)();
        $this->travelTo(\Illuminate\Support\Carbon::parse($this->at($this->co->tenant, '10:05'), 'America/Lima'));
        ($this->pasar)($this->c['id'], 'confirmed');
        ($this->pasar)($this->c['id'], 'checked_in');
    });

    it('sin motivo lo frena y ofrece la excepción a quien puede aprobar', function () {
        ($this->pasar)($this->c['id'], 'in_progress')->assertStatus(422)->assertJsonPath('code', 'PAYMENT_REQUIRED')->assertJsonPath('can_skip', true);
    });

    it('con motivo deja atender y lo registra', function () {
        ($this->pasar)($this->c['id'], 'in_progress', ['pay_later_reason' => 'Urgencia, paga al salir'])->assertOk();

        expect(Appointment::find($this->c['id'])->status)->toBe(\App\Enums\AppointmentStatus::InProgress)
            ->and(DB::table('audit_events')->where('action', 'appointment.pay_later')->exists())->toBeTrue();
    });

    it('quien no aprueba ventas no puede saltarse el pago', function () {
        $this->as($this->ana->user)->postJson("/api/appointments/{$this->c['id']}/status", ['status' => 'in_progress', 'pay_later_reason' => 'Urgencia'])
            ->assertStatus(422)->assertJsonPath('can_skip', false);
    });
});

it('se puede reabrir el último turno de caja cerrado', function () {
    $turno = $this->openCash($this->co, 50);
    $this->as($this->co->owner)->postJson("/api/cash/sessions/{$turno['id']}/close", ['counted_amount' => 50])->assertOk();

    expect($this->as($this->co->owner)->getJson("/api/cash/sessions/{$turno['id']}")->assertOk()->json('can_reopen'))->toBeTrue();

    $this->as($this->co->owner)->postJson("/api/cash/sessions/{$turno['id']}/reopen", [])->assertStatus(422);
    $this->as($this->co->owner)->postJson("/api/cash/sessions/{$turno['id']}/reopen", ['reason' => 'Faltó registrar un gasto'])->assertOk()->assertJsonPath('status', 'open');
    $this->as($this->co->owner)->postJson("/api/cash/sessions/{$turno['id']}/reopen", ['reason' => 'Otra vez'])->assertStatus(409);

    expect(DB::table('audit_events')->where('action', 'cash.reopened')->exists())->toBeTrue();
});

it('agendar para ahora deja forzar el horario con un motivo', function () {
    DB::table('professional_schedules')->where('professional_id', $this->ana->id)->delete();

    $this->as($this->co->owner)->postJson('/api/pos/walk-in', [
        'customer_id' => $this->clienta->id, 'service_id' => $this->servicio->id, 'professional_id' => $this->ana->id,
        'branch_id' => $this->co->branch->id, 'at' => 'now',
    ])->assertStatus(409);

    $hecha = $this->as($this->co->owner)->postJson('/api/pos/walk-in', [
        'customer_id' => $this->clienta->id, 'service_id' => $this->servicio->id, 'professional_id' => $this->ana->id,
        'branch_id' => $this->co->branch->id, 'at' => 'now', 'override_reason' => 'Se queda 10 minutos más',
    ])->assertCreated()->json();

    expect(Appointment::find($hecha['id'])->override_reason)->toBe('Se queda 10 minutos más');
});

it('al cancelar una cita ya pagada el panel avisa que la venta no cambia sola', function () {
    $cita = ($this->cita)();
    $this->as($this->co->owner)->postJson("/api/appointments/{$cita['id']}/charge", ['method' => 'card', 'amount' => 80, 'reference' => 'V-2'])->assertOk();

    $aviso = $this->as($this->co->owner)->getJson("/api/appointments/{$cita['id']}")->assertOk()->json('release_notice');

    expect($aviso['cancel'])->toContain('ya tiene pagado')->toContain('Ventas');
});

it('reservar con adelanto lo esperado marca la lista de espera como tomada', function () {
    $cita = ($this->cita)();
    $entrada = WaitlistEntry::create([
        'tenant_id' => $this->co->tenant->id, 'customer_id' => $this->clienta->id, 'service_id' => $this->servicio->id,
        'branch_id' => $this->co->branch->id, 'status' => WaitlistEntry::OPEN[0], 'date_from' => now()->toDateString(),
    ]);

    Waitlist::bookMatching(Appointment::find($cita['id']));

    expect($entrada->fresh()->status)->toBe(WaitlistEntry::BOOKED)
        ->and($entrada->fresh()->appointment_id)->toBe($cita['id']);
});

it('el personal puede mandar un link solo por el adelanto', function () {
    DB::table('services')->where('id', $this->servicio->id)->update(['requires_deposit' => true, 'deposit_type' => 'percent', 'deposit_value' => 30]);
    $cita = ($this->cita)();

    expect(money($this->as($this->co->owner)->getJson("/api/appointments/{$cita['id']}/sale")->assertOk()->json('deposit_link')))->toBe(24.0);

    $this->as($this->co->owner)->postJson("/api/appointments/{$cita['id']}/link", ['deposit' => true])->assertCreated();

    expect(money(DB::table('payment_links')->where('tenant_id', $this->co->tenant->id)->orderByDesc('created_at')->value('amount')))->toBe(24.0);
});

it('el inicio avisa de las ventas que quedaron por cobrar', function () {
    $this->openCash($this->co);
    $vieja = $this->sell($this->co, [['type' => 'service', 'id' => $this->servicio->id]]);
    $nueva = $this->sell($this->co, [['type' => 'service', 'id' => $this->servicio->id]]);
    DB::table('sales')->where('id', $vieja['id'])->update(['created_at' => now()->subDays(10)]);
    DB::table('sales')->where('id', $nueva['id'])->update(['created_at' => now()->subHours(2)]);

    $pendientes = collect($this->as($this->co->owner)->getJson('/api/dashboard')->assertOk()->json('pending'))->keyBy('key');

    expect($pendientes['sales_old']['count'])->toBe(1)
        ->and($pendientes['sales_open']['count'])->toBe(1);
});

it('cobrado por profesional ya descuenta una devolución posterior', function () {
    $cita = ($this->cita)();
    DB::table('appointments')->where('id', $cita['id'])->update(['status' => 'completed', 'starts_at' => now()->subDays(2), 'ends_at' => now()->subDays(2)->addHour()]);
    $this->openCash($this->co, 500);
    $this->as($this->co->owner)->postJson("/api/appointments/{$cita['id']}/charge", ['method' => 'cash', 'amount' => 80])->assertOk();
    $venta = DB::table('sales')->where('appointment_id', $cita['id'])->first();

    $this->as($this->co->owner)->postJson("/api/sales/{$venta->id}/refunds", ['amount' => 30, 'method' => 'cash', 'reason' => 'Retoque'])->assertOk();

    $reportes = new \App\Support\Reports($this->co->tenant->fresh(), null, now()->subDays(5), now()->addDay());
    expect(money(collect($reportes->professionals())->firstWhere('id', $this->ana->id)['collected']))->toBe(50.0);
});
