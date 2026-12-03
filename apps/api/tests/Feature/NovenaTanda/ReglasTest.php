<?php

use App\Support\Access;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

describe('agenda.check_resources: validar salas al agendar', function () {
    beforeEach(function () {
        $this->co = $this->company(['modules_off' => []]);
        $this->servicio = $this->servicePriced($this->co->tenant, 150, 'Masaje relajante');
        DB::table('services')->where('id', $this->servicio->id)->update(['duration_minutes' => 60, 'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0]);
        $this->ana = $this->professional($this->co, 'Ana Torres');
        $this->beto = $this->professional($this->co, 'Beto Ríos');
        $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
        $this->otra = $this->customer($this->co->tenant, 'Marta', 'Quispe');

        $this->sala = (string) Str::uuid();
        DB::table('rooms')->insert([
            'id' => $this->sala, 'tenant_id' => $this->co->tenant->id, 'branch_id' => $this->co->branch->id, 'name' => 'Sala de masajes',
            'kind' => 'room', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('service_rooms')->insert(['tenant_id' => $this->co->tenant->id, 'service_id' => $this->servicio->id, 'room_id' => $this->sala]);
    });

    it('de fábrica, con la única sala ocupada no se agenda otra cita a esa hora', function () {
        $primera = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '10:00'))->assertCreated()->json();

        expect($primera['room']['name'])->toBe('Sala de masajes');
        $this->book($this->co, $this->otra, $this->servicio, $this->beto, $this->at($this->co->tenant, '10:00'))
            ->assertStatus(409)->assertJsonPath('reasons.0.code', 'ROOM_BUSY');
    });

    it('con la regla apagada, la cita se agenda igual y queda sin sala si no hay una libre', function () {
        $this->setRules($this->co->tenant, ['agenda.check_resources' => false]);

        $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '10:00'))->assertCreated();
        $segunda = $this->book($this->co, $this->otra, $this->servicio, $this->beto, $this->at($this->co->tenant, '10:00'))->assertCreated()->json();

        expect(DB::table('appointments')->where('id', $segunda['id'])->value('room_id'))->toBeNull();
    });

    it('con la regla apagada, igual se le pone la sala si está libre', function () {
        $this->setRules($this->co->tenant, ['agenda.check_resources' => false]);

        $cita = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '10:00'))->assertCreated()->json();

        expect(DB::table('appointments')->where('id', $cita['id'])->value('room_id'))->toBe($this->sala);
    });
});

describe('booking.dedupe_clients: reconocer al cliente en la reserva pública', function () {
    beforeEach(function () {
        $this->co = $this->company();
        $this->slug = DB::table('tenants')->where('id', $this->co->tenant->id)->value('slug');
        $this->servicio = $this->servicePriced($this->co->tenant, 80, 'Manicure');
        DB::table('services')->where('id', $this->servicio->id)->update(['duration_minutes' => 60, 'online_booking' => true, 'requires_deposit' => false]);
        $this->ana = $this->professional($this->co, 'Ana Torres');
        RateLimiter::clear('write|' . $this->slug . '|127.0.0.1');

        $this->mama = $this->customer($this->co->tenant, 'Rosa', 'Huamán');
        DB::table('customers')->where('id', $this->mama->id)->update(['phone' => '+51 987 654 321', 'document_number' => '11111111']);

        $this->reservar = fn (array $extra = []) => $this->postJson("/api/public/booking/{$this->slug}/appointments", $extra + [
            'service_id'      => $this->servicio->id,
            'branch_id'       => $this->co->branch->id,
            'professional_id' => $this->ana->id,
            'starts_at'       => $this->at($this->co->tenant, '10:00'),
            'first_name'      => 'Diego',
            'last_name'       => 'Huamán',
            'document_number' => '22222222',
            'phone'           => '987 654 321',
            'email'           => 'diego.huaman@cliente.test',
            'accept_privacy'  => true,
            'request_key'     => (string) Str::uuid(),
        ]);
        $this->fichas = fn () => DB::table('customers')->where('tenant_id', $this->co->tenant->id)->count();
    });

    it('de fábrica, el mismo celular reconoce la ficha que ya existe', function () {
        $antes = ($this->fichas)();

        ($this->reservar)()->assertSuccessful();

        expect(($this->fichas)())->toBe($antes)
            ->and(DB::table('appointments')->where('tenant_id', $this->co->tenant->id)->value('customer_id'))->toBe($this->mama->id);
    });

    it('con la regla apagada, el mismo celular con otro documento crea una ficha nueva', function () {
        $this->setRules($this->co->tenant, ['booking.dedupe_clients' => false]);
        $antes = ($this->fichas)();

        ($this->reservar)()->assertSuccessful();

        $cita = DB::table('appointments')->where('tenant_id', $this->co->tenant->id)->first();
        expect(($this->fichas)())->toBe($antes + 1)
            ->and($cita->customer_id)->not->toBe($this->mama->id)
            ->and(DB::table('customers')->where('id', $cita->customer_id)->value('document_number'))->toBe('22222222');
    });

    it('con la regla apagada, el mismo documento sigue siendo la misma ficha', function () {
        $this->setRules($this->co->tenant, ['booking.dedupe_clients' => false]);
        $antes = ($this->fichas)();

        ($this->reservar)(['document_number' => '11111111', 'first_name' => 'Rosa'])->assertSuccessful();

        expect(($this->fichas)())->toBe($antes)
            ->and(DB::table('appointments')->where('tenant_id', $this->co->tenant->id)->value('customer_id'))->toBe($this->mama->id);
    });
});

describe('noshow.keep_deposit: el adelanto cuando no asiste', function () {
    beforeEach(function () {
        $this->co = $this->company();
        $this->servicio = $this->servicePriced($this->co->tenant, 80, 'Manicure');
        DB::table('services')->where('id', $this->servicio->id)->update([
            'duration_minutes' => 60, 'online_booking' => true, 'requires_deposit' => true, 'deposit_type' => 'percent', 'deposit_value' => 30,
        ]);
        $this->ana = $this->professional($this->co, 'Ana Torres');
        $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');

        $this->reservarYPagar = function () {
            $token = $this->as($this->clienta)->postJson('/api/portal/appointments', [
                'service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'professional_id' => $this->ana->id,
                'starts_at' => $this->at($this->co->tenant, '10:00'),
            ])->assertStatus(202)->json('deposit.token');
            $this->postJson("/api/pay/{$token}/simulate", ['result' => 'approved'])->assertOk();

            return DB::table('appointments')->where('tenant_id', $this->co->tenant->id)->where('customer_id', $this->clienta->id)->latest('created_at')->first();
        };
        $this->noAsistio = function ($cita) {
            $this->travelTo(Carbon::parse($cita->starts_at)->addHours(2));

            return $this->as($this->co->owner)->postJson("/api/appointments/{$cita->id}/status", ['status' => 'no_show'])->assertOk();
        };
        $this->ventaDe = fn ($cita) => DB::table('sales')->where('appointment_id', $cita->id)->first();
        $this->saldo = fn () => \App\Support\CustomerCredit::balance($this->co->tenant->id, $this->clienta->id);
    });

    it('de fábrica, el adelanto queda para la empresa', function () {
        $cita = ($this->reservarYPagar)();

        ($this->noAsistio)($cita);

        expect(($this->ventaDe)($cita)->deposit_outcome)->toBe('retained')
            ->and(($this->saldo)())->toBe(0.0);
    });

    it('con la regla apagada, el adelanto queda como saldo a favor y no se puede deshacer «No asistió» desde la agenda', function () {
        $this->setRules($this->co->tenant, ['noshow.keep_deposit' => false]);
        $cita = ($this->reservarYPagar)();

        ($this->noAsistio)($cita);

        $venta = ($this->ventaDe)($cita);
        expect($venta->deposit_outcome)->toBe('credited')
            ->and(($this->saldo)())->toBe(24.0)
            ->and(DB::table('sale_items')->where('sale_id', $venta->id)->value('description'))->toContain('no asistió');

        $this->as($this->co->owner)->postJson("/api/appointments/{$cita->id}/undo-no-show")->assertStatus(422);
    });

    it('con la regla apagada y «se le devuelve el dinero», queda como adelanto por devolver', function () {
        $this->as($this->co->owner)->putJson('/api/tenant-settings', ['payment_rules' => [
            'require_deposit' => true, 'deposit_minutes' => 30, 'deposit_refund_hours' => 24, 'link_hours' => 24, 'deposit_on_cancel' => 'refund',
        ]])->assertOk();
        $this->setRules($this->co->tenant, ['noshow.keep_deposit' => false]);
        $cita = ($this->reservarYPagar)();

        ($this->noAsistio)($cita);

        expect(($this->ventaDe)($cita)->deposit_outcome)->toBe('refund_due')
            ->and(DB::table('user_notifications')->where('type', 'payment.deposit_refund_due')->value('body'))->toContain('no asistió');
    });

    it('con penalidad, el adelanto devuelto ya no se le resta al cargo', function () {
        $this->setRules($this->co->tenant, ['penalties.enabled' => true, 'noshow.fee_percent' => 100]);
        $cita = ($this->reservarYPagar)();
        $modelo = \App\Models\Appointment::find($cita->id);

        expect(\App\Support\Penalties::amount($this->co->tenant->fresh(), $modelo, \App\Support\Penalties::NO_SHOW))->toBe(56.0);

        $this->setRules($this->co->tenant, ['noshow.keep_deposit' => false]);
        expect(\App\Support\Penalties::amount($this->co->tenant->fresh(), $modelo, \App\Support\Penalties::NO_SHOW))->toBe(80.0);
    });
});

describe('invoice.auto_issue: comprobante al cobrar', function () {
    beforeEach(function () {
        $this->co = $this->company();
        $this->servicio = $this->servicePriced($this->co->tenant, 80, 'Manicure');
        $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
        $this->comprobantes = fn (string $venta) => DB::table('invoices')->where('sale_id', $venta)->count();
    });

    it('de fábrica, al pagar el total sale el comprobante', function () {
        $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->servicio->id]], ['customer_id' => $this->clienta->id]);

        $this->pay($this->co, $venta['id'], ['method' => 'card', 'amount' => 80])->assertOk();

        expect(($this->comprobantes)($venta['id']))->toBe(1)
            ->and($this->as($this->co->owner)->getJson("/api/sales/{$venta['id']}/charge")->json('auto_issue'))->toBeTrue();
    });

    it('con la regla apagada, la venta queda pagada sin comprobante y se emite después', function () {
        $this->setRules($this->co->tenant, ['invoice.auto_issue' => false]);
        $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->servicio->id]], ['customer_id' => $this->clienta->id]);

        expect($this->as($this->co->owner)->getJson("/api/sales/{$venta['id']}/charge")->json('auto_issue'))->toBeFalse();
        $this->pay($this->co, $venta['id'], ['method' => 'card', 'amount' => 80, 'doc_type' => 'factura'])->assertOk();

        expect(DB::table('sales')->where('id', $venta['id'])->value('status'))->toBe('paid')
            ->and(($this->comprobantes)($venta['id']))->toBe(0);

        $this->as($this->co->owner)->postJson("/api/sales/{$venta['id']}/invoice", ['doc_type' => 'boleta'])->assertOk();
        expect(($this->comprobantes)($venta['id']))->toBe(1);
    });
});

describe('reglas de seguridad desde Reglas del negocio', function () {
    it('el administrador cambia el bloqueo por intentos y queda igual en Configuración', function () {
        $co = $this->company();

        $this->as($co->owner)->putJson('/api/settings/rules/security.lock_attempts', ['value' => 4])->assertOk()->assertJsonPath('rule.value', 4);

        expect($co->tenant->fresh()->rules()['security.lock_attempts'])->toBe(4)
            ->and($this->as($co->owner)->getJson('/api/tenant-settings')->json('lock_attempts'))->toBe(4);
        $this->as($co->owner)->putJson('/api/settings/rules/security.lock_attempts', ['value' => 20])->assertStatus(422);
    });

    it('el administrador enciende el código al entrar', function () {
        $co = $this->company();

        $this->as($co->owner)->putJson('/api/settings/rules/security.mfa_admin', ['value' => true])->assertOk()->assertJsonPath('rule.value', true);

        expect(\App\Support\AccountSecurity::adminRule($co->tenant->fresh()))->toBeTrue();
    });

    it('quien no es administrador no cambia las reglas de seguridad aunque pueda editar la configuración', function () {
        $co = $this->company();
        $gerente = $this->staff($co, 'manager');
        DB::table('user_permissions')->insert(['tenant_id' => $co->tenant->id, 'user_id' => $gerente->id, 'permission_id' => Access::permissionIds()['settings.edit'], 'granted' => true, 'created_at' => now()]);

        DB::table('user_permissions')->insert(['tenant_id' => $co->tenant->id, 'user_id' => $gerente->id, 'permission_id' => Access::permissionIds()['settings.view'], 'granted' => true, 'created_at' => now()]);

        $this->as($gerente)->putJson('/api/settings/rules/booking.deposit_percent', ['value' => 20])->assertOk();
        $this->as($gerente)->putJson('/api/settings/rules/security.lock_attempts', ['value' => 4])->assertStatus(422);
        expect($co->tenant->fresh()->rules())->not->toHaveKey('security.lock_attempts');
    });

    it('en la lista se marcan como solo del administrador y ya no dicen que se cambian en otro lado', function () {
        $co = $this->company();

        $rules = collect($this->as($co->owner)->getJson('/api/settings/rules')->assertOk()->json('rules'))->keyBy('key');

        expect($rules['security.lock_attempts']['managed_in'])->toBeNull()
            ->and($rules['security.lock_attempts']['admin_only'])->toBeTrue()
            ->and($rules['agenda.check_resources']['admin_only'])->toBeFalse();
    });
});
