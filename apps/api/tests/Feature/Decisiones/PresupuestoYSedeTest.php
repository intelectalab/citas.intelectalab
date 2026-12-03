<?php

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->clienta = $this->customer($this->co->tenant, 'Paciente', 'Tope');
    $this->servicio = $this->servicePriced($this->co->tenant, 100, 'Limpieza profunda');
    $this->recepcion = $this->staff($this->co, 'reception', null, 'Recepción Prueba');
    $this->setRules($this->co->tenant, ['pos.max_discount' => 10]);

    $this->presupuesto = fn (float $descuento, array $extra = []) => $extra + [
        'customer_id' => $this->clienta->id, 'branch_id' => $this->co->branch->id, 'title' => 'Plan con descuento',
        'items' => [['item_type' => 'service', 'reference_id' => $this->servicio->id, 'description' => 'Limpieza', 'quantity' => 1, 'unit_price' => 100, 'discount' => $descuento]],
    ];

    $this->gerente = function () {
        $gerente = $this->staff($this->co, 'manager', null, 'Gerente Clave');
        DB::table('users')->where('id', $gerente->id)->update(['password_hash' => bcrypt('Clave-Segura-1')]);

        return $gerente;
    };
});

describe('descuento sobre el tope en presupuestos', function () {
    it('bloquea al guardar si quien lo arma no tiene el permiso', function () {
        $res = $this->as($this->recepcion)->postJson('/api/quotes', ($this->presupuesto)(30))
            ->assertStatus(422)->assertJsonPath('code', 'DISCOUNT_LIMIT')->assertJsonValidationErrors('discount_approval');

        expect($res->json('message'))->toContain('10 %')->toContain('Descuento alto')
            ->and(DB::table('quotes')->where('tenant_id', $this->co->tenant->id)->count())->toBe(0);
    });

    it('deja guardar descuentos dentro del tope y a quien tiene el permiso', function () {
        $this->as($this->recepcion)->postJson('/api/quotes', ($this->presupuesto)(10))->assertOk();
        $this->as($this->co->owner)->postJson('/api/quotes', ($this->presupuesto)(40))->assertOk();
        $this->as(($this->gerente)())->postJson('/api/quotes', ($this->presupuesto)(40))->assertOk();

        expect(DB::table('quotes')->where('tenant_id', $this->co->tenant->id)->count())->toBe(3);
    });

    it('guarda con la autorización del gerente y lo deja en el historial', function () {
        $gerente = ($this->gerente)();

        $this->as($this->recepcion)->postJson('/api/quotes/discount-approval', ['email' => $gerente->email, 'password' => 'mala'])
            ->assertStatus(422)->assertJsonValidationErrors('password');
        $this->as($this->recepcion)->postJson('/api/quotes/discount-approval', ['email' => $this->recepcion->email, 'password' => 'clave-de-prueba-123'])
            ->assertStatus(422)->assertJsonValidationErrors('email');

        $token = $this->as($this->recepcion)->postJson('/api/quotes/discount-approval', ['email' => $gerente->email, 'password' => 'Clave-Segura-1'])
            ->assertOk()->json('token');

        $this->as($this->recepcion)->postJson('/api/quotes', ($this->presupuesto)(30, ['discount_approval' => $token]))->assertOk();

        $quote = DB::table('quotes')->where('tenant_id', $this->co->tenant->id)->first();
        expect(round((float) $quote->discount, 2))->toBe(30.0)
            ->and(DB::table('quote_status_history')->where('quote_id', $quote->id)->pluck('note')->implode(' '))->toContain('autorizado por Gerente Clave');
    });

    it('no acepta la autorización de otra empresa', function () {
        $gerente = ($this->gerente)();
        $token = $this->as($this->recepcion)->postJson('/api/quotes/discount-approval', ['email' => $gerente->email, 'password' => 'Clave-Segura-1'])->json('token');

        $otra = $this->company(['modules_off' => []]);
        $this->setRules($otra->tenant, ['pos.max_discount' => 10]);
        $ajena = $this->staff($otra, 'reception', null, 'Recepción Ajena');
        $cliente = $this->customer($otra->tenant);

        $this->as($ajena)->postJson('/api/quotes', [
            'customer_id' => $cliente->id, 'branch_id' => $otra->branch->id, 'title' => 'Plan ajeno', 'discount_approval' => $token,
            'items' => [['item_type' => 'other', 'description' => 'Algo', 'quantity' => 1, 'unit_price' => 100, 'discount' => 50]],
        ])->assertStatus(422)->assertJsonPath('code', 'DISCOUNT_LIMIT');
    });

    it('al editar solo pide autorización si cambia una línea con descuento alto', function () {
        $this->as($this->co->owner)->postJson('/api/quotes', ($this->presupuesto)(40))->assertOk();
        $quote = DB::table('quotes')->where('tenant_id', $this->co->tenant->id)->first();

        $this->as($this->recepcion)->putJson("/api/quotes/{$quote->id}", ($this->presupuesto)(40, ['title' => 'Otro título']))->assertOk();
        $this->as($this->recepcion)->putJson("/api/quotes/{$quote->id}", ($this->presupuesto)(50))
            ->assertStatus(422)->assertJsonPath('code', 'DISCOUNT_LIMIT');

        expect(DB::table('quotes')->where('id', $quote->id)->value('title'))->toBe('Otro título');
    });
});

describe('cita que pasa a otra sede', function () {
    beforeEach(function () {
        $this->sede2 = $this->branch($this->co, 'Sede Norte');
        $this->pro = $this->professional($this->co, 'Pro Dos Sedes');

        foreach (range(0, 6) as $weekday) {
            DB::table('professional_schedules')->insert([
                'id' => (string) \Illuminate\Support\Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'professional_id' => $this->pro->id,
                'branch_id' => $this->sede2->id, 'weekday' => $weekday, 'starts_local' => '08:00', 'ends_local' => '20:00',
            ]);
        }

        DB::table('service_branch_prices')->insert(['tenant_id' => $this->co->tenant->id, 'service_id' => $this->servicio->id, 'branch_id' => $this->sede2->id, 'price' => 150]);
        $this->cita = $this->book($this->co, $this->clienta, $this->servicio, $this->pro, $this->at($this->co->tenant, '10:00'))->assertCreated()->json();
        $this->mover = fn (string $hora = '12:00') => $this->as($this->co->owner)->postJson("/api/appointments/{$this->cita['id']}/reschedule", [
            'starts_at' => $this->at($this->co->tenant, $hora), 'professional_id' => $this->pro->id, 'branch_id' => $this->sede2->id,
        ]);
    });

    it('sin cobro toma el precio de la sede nueva', function () {
        $res = ($this->mover)()->assertOk();

        expect(round((float) DB::table('appointments')->where('id', $this->cita['id'])->value('price'), 2))->toBe(150.0)
            ->and($res->json('price_change.kept'))->toBeFalse()
            ->and($res->json('price_change.message'))->toContain('150');
    });

    it('con un cobro conserva el precio y avisa cuánto cuesta en la sede nueva', function () {
        $this->openCash($this->co);
        $venta = $this->sell($this->co, [['type' => 'appointment', 'id' => $this->cita['id']]]);
        $this->pay($this->co, $venta['id'], ['amount' => 100, 'method' => 'cash'])->assertSuccessful();

        $res = ($this->mover)()->assertOk();

        expect(round((float) DB::table('appointments')->where('id', $this->cita['id'])->value('price'), 2))->toBe(100.0)
            ->and($res->json('price_change.kept'))->toBeTrue()
            ->and($res->json('price_change.message'))->toContain('se mantuvo')->toContain('ya hay un cobro')->toContain('150');
    });

    it('con una venta abierta sin pagar también conserva el precio', function () {
        $venta = $this->sell($this->co, [['type' => 'appointment', 'id' => $this->cita['id']]]);

        $res = ($this->mover)()->assertOk();

        expect(round((float) DB::table('appointments')->where('id', $this->cita['id'])->value('price'), 2))->toBe(100.0)
            ->and($res->json('price_change.kept'))->toBeTrue()
            ->and($res->json('price_change.message'))->toContain($venta['code']);
    });

    it('si no cambia de sede no toca el precio ni avisa', function () {
        $res = $this->as($this->co->owner)->postJson("/api/appointments/{$this->cita['id']}/reschedule", [
            'starts_at' => $this->at($this->co->tenant, '12:00'), 'professional_id' => $this->pro->id,
        ])->assertOk();

        expect($res->json('price_change'))->toBeNull()
            ->and(round((float) DB::table('appointments')->where('id', $this->cita['id'])->value('price'), 2))->toBe(100.0);
    });
});
