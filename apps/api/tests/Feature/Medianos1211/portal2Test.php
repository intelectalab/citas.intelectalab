<?php

use App\Models\CareRecord;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

describe('fichas, historia y portal', function () {
    beforeEach(function () {
        $this->co = $this->company(['business' => 'medical', 'modules_off' => []]);
        $this->servicio = $this->servicePriced($this->co->tenant, 120, 'Consulta');
        $this->doctora = $this->professional($this->co, 'Elena Ruiz');
        $this->paciente = $this->customer($this->co->tenant, 'Mario', 'Salas');
        $this->plantilla = (string) Str::uuid();
        DB::table('record_templates')->insert([
            'id' => $this->plantilla, 'tenant_id' => $this->co->tenant->id, 'name' => 'Consulta general',
            'fields' => json_encode([
                ['key' => 'motivo', 'label' => 'Motivo', 'type' => 'textarea', 'required' => false],
                ['key' => 'indicaciones', 'label' => 'Indicaciones', 'type' => 'textarea', 'required' => false, 'for_customer' => true],
            ]),
        ]);
        DB::table('record_template_services')->insert(['tenant_id' => $this->co->tenant->id, 'record_template_id' => $this->plantilla, 'service_id' => $this->servicio->id]);
        $this->firmar = function (string $hora = '09:00') {
            $cita = $this->book($this->co, $this->paciente, $this->servicio, $this->doctora, $this->at($this->co->tenant, $hora))->assertCreated()->json('id');

            return $this->as($this->doctora->user)->putJson("/api/appointments/{$cita}/record", [
                'data' => ['motivo' => 'Dolor de espalda', 'indicaciones' => 'Reposo tres días y paracetamol cada 8 horas'], 'sign' => true,
            ])->assertOk()->json('id');
        };
    });

    it('la plantilla guarda qué campos ve el cliente', function () {
        $this->as($this->co->owner)->putJson("/api/record-templates/{$this->plantilla}", [
            'name' => 'Consulta general', 'service_ids' => [$this->servicio->id],
            'fields' => [['key' => 'indicaciones', 'label' => 'Indicaciones', 'type' => 'textarea', 'for_customer' => true], ['key' => 'motivo', 'label' => 'Motivo', 'type' => 'text']],
        ])->assertOk();

        $campos = json_decode(DB::table('record_templates')->where('id', $this->plantilla)->value('fields'), true);
        expect($campos[0]['for_customer'] ?? false)->toBeTrue()->and(array_key_exists('for_customer', $campos[1]))->toBeFalse();
    });

    it('166: el portal muestra solo las indicaciones hasta que la ficha se comparte entera', function () {
        $id = ($this->firmar)();

        $lista = $this->as($this->paciente)->getJson('/api/portal/records')->assertOk()->json('records');
        expect($lista)->toHaveCount(1)
            ->and($lista[0]['shared'])->toBeFalse()
            ->and($lista[0]['indications'][0]['value'])->toContain('Reposo')
            ->and($lista[0]['details'])->toBe([]);
        $this->as($this->paciente)->get("/api/portal/records/{$id}/pdf")->assertNotFound();

        $this->as($this->doctora->user)->postJson("/api/care-records/{$id}/share", ['shared' => true])->assertOk()->assertJsonPath('shared_with_customer', true);

        $lista = $this->as($this->paciente)->getJson('/api/portal/records')->assertOk()->json('records');
        expect($lista[0]['shared'])->toBeTrue()->and($lista[0]['details'][0]['value'])->toBe('Dolor de espalda');
        $pdf = $this->as($this->paciente)->get("/api/portal/records/{$id}/pdf")->assertOk();
        expect($pdf->headers->get('Content-Type'))->toBe('application/pdf');

        $otra = $this->customer($this->co->tenant, 'Otra', 'Persona');
        expect($this->as($otra)->getJson('/api/portal/records')->assertOk()->json('records'))->toBe([]);
        $this->as($otra)->get("/api/portal/records/{$id}/pdf")->assertNotFound();
    });

    it('166: un borrador no se comparte y una ficha privada sin compartir no sale en el portal', function () {
        $cita = $this->book($this->co, $this->paciente, $this->servicio, $this->doctora, $this->at($this->co->tenant, '11:00'))->assertCreated()->json('id');
        $id = $this->as($this->doctora->user)->putJson("/api/appointments/{$cita}/record", ['data' => ['indicaciones' => 'Algo']])->assertOk()->json('id');

        $this->as($this->doctora->user)->postJson("/api/care-records/{$id}/share", ['shared' => true])->assertStatus(422);
        expect($this->as($this->paciente)->getJson('/api/portal/records')->json('records'))->toBe([]);

        $firmada = ($this->firmar)('15:00');
        DB::table('care_records')->where('id', $firmada)->update(['is_private' => true]);
        expect($this->as($this->paciente)->getJson('/api/portal/records')->json('records'))->toBe([]);
    });

    it('155: descarga la historia completa en un solo PDF y lo deja en la bitácora', function () {
        ($this->firmar)('09:00');
        ($this->firmar)('11:00');

        $respuesta = $this->as($this->co->owner)->get("/api/customers/{$this->paciente->id}/history-pdf")->assertOk();
        expect($respuesta->headers->get('Content-Type'))->toBe('application/pdf')
            ->and($respuesta->headers->get('Content-Disposition'))->toContain('Historia')
            ->and(DB::table('audit_events')->where('action', 'customer.history_downloaded')->where('entity_id', $this->paciente->id)->value('after_data'))->toContain('2');

        $sinFichas = $this->customer($this->co->tenant, 'Sin', 'Fichas');
        $this->as($this->co->owner)->get("/api/customers/{$sinFichas->id}/history-pdf")->assertNotFound();
    });

    it('881: el archivo con todos los datos trae las fichas firmadas con su contenido', function () {
        ($this->firmar)();
        $cita = $this->book($this->co, $this->paciente, $this->servicio, $this->doctora, $this->at($this->co->tenant, '16:00'))->assertCreated()->json('id');
        $this->as($this->doctora->user)->putJson("/api/appointments/{$cita}/record", ['data' => ['motivo' => 'Borrador sin firmar']])->assertOk();

        $hoja = collect(\App\Support\DataBackup::sheets($this->co->tenant))->firstWhere('sheet', 'Fichas firmadas');
        expect($hoja)->not->toBeNull()->and($hoja['rows'])->toHaveCount(1)
            ->and($hoja['rows'][0][2])->toBe('Mario Salas')
            ->and($hoja['rows'][0][8])->toContain('Motivo: Dolor de espalda')
            ->and($hoja['rows'][0][8])->toContain('Indicaciones: Reposo');
    });

    it('207: al borrar los datos del cliente también se borran sus controles', function () {
        $this->as($this->co->owner)->postJson('/api/recalls', ['customer_id' => $this->paciente->id, 'label' => 'Control de 6 meses', 'due_date' => now()->addMonths(6)->format('Y-m-d')])->assertCreated();
        $otro = $this->customer($this->co->tenant, 'Se', 'Queda');
        $this->as($this->co->owner)->postJson('/api/recalls', ['customer_id' => $otro->id, 'label' => 'Control', 'due_date' => now()->addMonth()->format('Y-m-d')])->assertCreated();

        \App\Support\CustomerRecords::anonymize($this->paciente->fresh());

        expect(DB::table('recalls')->where('customer_id', $this->paciente->id)->count())->toBe(0)
            ->and(DB::table('recalls')->where('customer_id', $otro->id)->count())->toBe(1);
    });
});

describe('lista de espera por días', function () {
    beforeEach(function () {
        $this->co = $this->company(['modules_off' => []]);
        $this->servicio = $this->servicePriced($this->co->tenant, 60, 'Limpieza facial');
        DB::table('services')->where('id', $this->servicio->id)->update(['duration_minutes' => 60, 'online_booking' => true, 'requires_deposit' => false]);
        $this->ana = $this->professional($this->co, 'Ana Torres');
        $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
        DB::table('holidays')->where('tenant_id', $this->co->tenant->id)->delete();
    });

    it('215: el personal anota lunes en la mañana y jueves en la tarde y solo calzan esos huecos', function () {
        $entrada = $this->as($this->co->owner)->postJson('/api/waitlist', [
            'customer_id' => $this->clienta->id, 'service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id,
            'date_from' => now('America/Lima')->format('Y-m-d'),
            'time_from' => '08:00', 'time_to' => '20:00',
            'windows' => [['day' => 4, 'from' => '13:00', 'to' => null], ['day' => 1, 'from' => null, 'to' => '13:00']],
        ])->assertCreated()->json();

        expect($entrada['windows'])->toBe([['day' => 1, 'from' => null, 'to' => '13:00'], ['day' => 4, 'from' => '13:00', 'to' => null]])
            ->and($entrada['time_from'])->toBeNull();

        $fila = \App\Models\WaitlistEntry::find($entrada['id']);
        $lunes = Carbon::parse('next monday', 'America/Lima');
        $jueves = Carbon::parse('next thursday', 'America/Lima');
        expect(\App\Support\Waitlist::fits($fila, $lunes, '09:00', '10:00'))->toBeTrue()
            ->and(\App\Support\Waitlist::fits($fila, $lunes, '15:00', '16:00'))->toBeFalse()
            ->and(\App\Support\Waitlist::fits($fila, $jueves, '15:00', '16:00'))->toBeTrue()
            ->and(\App\Support\Waitlist::fits($fila, $jueves, '09:00', '10:00'))->toBeFalse();

        $huecos = $this->as($this->co->owner)->getJson("/api/waitlist/{$entrada['id']}/slots")->assertOk()->json('days');
        foreach ($huecos as $dia) {
            expect(in_array(Carbon::parse($dia['date'])->dayOfWeek, [1, 4], true))->toBeTrue();
        }

        $cita = new \App\Models\Appointment([
            'tenant_id' => $this->co->tenant->id, 'branch_id' => $this->co->branch->id, 'service_id' => $this->servicio->id,
            'customer_id' => $this->customer($this->co->tenant)->id, 'professional_id' => $this->ana->id,
            'starts_at' => $jueves->copy()->setTime(15, 0)->utc(), 'ends_at' => $jueves->copy()->setTime(16, 0)->utc(),
        ]);
        $cita->setRelation('branch', $this->co->branch);
        expect(\App\Support\Waitlist::matching($this->co->tenant, $cita)->count())->toBe(1);
        $cita->starts_at = $lunes->copy()->setTime(15, 0)->utc();
        $cita->ends_at = $lunes->copy()->setTime(16, 0)->utc();
        expect(\App\Support\Waitlist::matching($this->co->tenant, $cita)->count())->toBe(0);
    });

    it('397: el cliente elige días concretos de la semana desde el portal', function () {
        $this->as($this->clienta)->postJson('/api/portal/waitlist', [
            'service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'time_of_day' => 'days', 'windows' => [],
        ])->assertStatus(422)->assertJsonValidationErrors('windows');

        $entrada = $this->as($this->clienta)->postJson('/api/portal/waitlist', [
            'service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'time_of_day' => 'days',
            'windows' => [['day' => 2, 'from' => null, 'to' => '13:00'], ['day' => 6, 'from' => null, 'to' => null]],
        ])->assertCreated()->json();

        expect($entrada['windows'])->toHaveCount(2)->and($entrada['windows'][0]['day'])->toBe(2);
        foreach ($entrada['days'] as $dia) {
            expect(in_array(Carbon::parse($dia['date'])->dayOfWeek, [2, 6], true))->toBeTrue();
        }
    });
});

describe('cuotas y compras en el portal', function () {
    beforeEach(function () {
        $this->co = $this->company(['modules_off' => []]);
        $this->clienta = $this->customer($this->co->tenant, 'Paciente', 'Cuotas');
        $this->servicio = $this->servicePriced($this->co->tenant, 100, 'Ortodoncia');
    });

    it('800: la clienta paga su siguiente cuota con la pasarela y queda marcada', function () {
        $this->as($this->co->owner)->postJson('/api/quotes', [
            'customer_id' => $this->clienta->id, 'branch_id' => $this->co->branch->id, 'title' => 'Plan en cuotas',
            'items' => [['item_type' => 'service', 'reference_id' => $this->servicio->id, 'description' => 'Control', 'quantity' => 3, 'unit_price' => 100]],
            'installments' => [['due_date' => now()->addDays(5)->toDateString(), 'amount' => 150], ['due_date' => now()->addDays(35)->toDateString(), 'amount' => 150]],
        ])->assertOk();
        $q = DB::table('quotes')->where('tenant_id', $this->co->tenant->id)->first();
        $this->as($this->co->owner)->postJson("/api/quotes/{$q->id}/status", ['status' => 'accepted'])->assertOk();

        $lista = $this->as($this->clienta)->getJson('/api/portal/quotes')->assertOk()->json('quotes');
        expect($lista[0]['next_installment']['number'])->toBe(1)->and((float) $lista[0]['next_installment']['amount'])->toBe(150.0);

        $token = $this->as($this->clienta)->postJson("/api/portal/quotes/{$q->id}/installments/pay")->assertOk()->json('token');
        expect($this->as($this->clienta)->postJson("/api/portal/quotes/{$q->id}/installments/pay")->json('token'))->toBe($token)
            ->and((float) DB::table('payment_links')->where('token', $token)->value('amount'))->toBe(150.0);

        $this->postJson("/api/pay/{$token}/simulate", ['result' => 'approved'])->assertOk();

        expect(DB::table('quote_installments')->where('quote_id', $q->id)->orderBy('number')->pluck('status')->all())->toBe(['paid', 'pending']);
        $lista = $this->as($this->clienta)->getJson('/api/portal/quotes')->assertOk()->json('quotes');
        expect($lista[0]['next_installment']['number'])->toBe(2);
    });

    it('799: el presupuesto del portal dice qué líneas son productos', function () {
        $producto = (string) Str::uuid();
        $this->as($this->co->owner)->postJson('/api/quotes', [
            'customer_id' => $this->clienta->id, 'branch_id' => $this->co->branch->id, 'title' => 'Plan', 'status' => 'sent',
            'items' => [
                ['item_type' => 'service', 'reference_id' => $this->servicio->id, 'description' => 'Control', 'quantity' => 1, 'unit_price' => 100],
                ['item_type' => 'other', 'description' => 'Férula', 'quantity' => 1, 'unit_price' => 50],
            ],
        ])->assertOk();

        $items = $this->as($this->clienta)->getJson('/api/portal/quotes')->assertOk()->json('quotes.0.items');
        expect(collect($items)->pluck('type')->all())->toBe(['service', 'other']);
    });

    describe('tienda', function () {
        beforeEach(function () {
            $this->professional($this->co, 'Ana Torres');
            $this->paquete = $this->as($this->co->owner)->postJson('/api/package-plans', [
                'name' => 'Cuatro controles', 'price' => 200, 'validity_days' => 90,
                'booking_mode' => 'free', 'frequency' => 'weekly', 'professional_mode' => 'any',
                'late_policy' => 'lose', 'refund_policy' => 'unused_normal', 'sell_online' => true,
                'items' => [['service_id' => $this->servicio->id, 'sessions' => 4]],
            ])->assertCreated()->json();
            $this->comprar = fn (array $datos = []) => $this->as($this->clienta)->postJson("/api/portal/shop/packages/{$this->paquete['id']}", $datos + ['branch_id' => $this->co->branch->id]);
        });

        it('798: un cupón baja el precio y queda canjeado en la venta', function () {
            $this->as($this->co->owner)->postJson('/api/coupons', ['code' => 'PORTAL10', 'discount_type' => 'percent', 'discount_value' => 10])->assertCreated();

            $this->as($this->clienta)->postJson("/api/portal/shop/packages/{$this->paquete['id']}/coupon", ['branch_id' => $this->co->branch->id, 'coupon_code' => 'nada'])->assertStatus(422);
            $this->as($this->clienta)->postJson("/api/portal/shop/packages/{$this->paquete['id']}/coupon", ['branch_id' => $this->co->branch->id, 'coupon_code' => 'portal10'])
                ->assertOk()->assertJsonPath('total', 180);

            $token = ($this->comprar)(['coupon_code' => 'portal10'])->assertCreated()->json('token');
            $link = DB::table('payment_links')->where('token', $token)->first();
            expect((float) $link->amount)->toBe(180.0)
                ->and(DB::table('coupon_redemptions')->where('sale_id', $link->sale_id)->count())->toBe(1);
        });

        it('798: los puntos pagan una parte, el resto va por link, y si no paga se le devuelven', function () {
            $this->setRules($this->co->tenant, ['loyalty.points_enabled' => true, 'loyalty.point_value' => 1, 'loyalty.min_redeem_points' => 10]);
            $this->as($this->co->owner)->postJson('/api/loyalty/points/adjust', ['customer_id' => $this->clienta->id, 'type' => 'earn', 'points' => 50, 'reason' => 'Bienvenida'])->assertOk();

            $tienda = $this->as($this->clienta)->getJson('/api/portal/shop')->assertOk()->json();
            expect($tienda['points']['balance'])->toBe(50)->and($tienda['points']['can_redeem'])->toBeTrue();

            $token = ($this->comprar)(['use_points' => true])->assertCreated()->json('token');
            $link = DB::table('payment_links')->where('token', $token)->first();
            expect((float) $link->amount)->toBe(150.0)
                ->and(\App\Support\Loyalty::customerPoints($this->co->tenant->id, $this->clienta->id))->toBe(0);

            $this->as($this->clienta)->postJson("/api/portal/payment-links/{$link->id}/cancel")->assertOk();

            expect(DB::table('sales')->where('id', $link->sale_id)->value('status'))->toBe('void')
                ->and(\App\Support\Loyalty::customerPoints($this->co->tenant->id, $this->clienta->id))->toBe(50);
        });

        it('798: si los puntos alcanzan, el paquete queda pagado sin pasar por la pasarela', function () {
            $this->setRules($this->co->tenant, ['loyalty.points_enabled' => true, 'loyalty.point_value' => 1, 'loyalty.min_redeem_points' => 10]);
            $this->as($this->co->owner)->postJson('/api/loyalty/points/adjust', ['customer_id' => $this->clienta->id, 'type' => 'earn', 'points' => 300, 'reason' => 'Bienvenida'])->assertOk();

            ($this->comprar)(['use_points' => true])->assertCreated()->assertJsonPath('paid', true)->assertJsonPath('token', null);

            expect(DB::table('customer_packages')->where('customer_id', $this->clienta->id)->where('status', 'active')->count())->toBe(1)
                ->and(\App\Support\Loyalty::customerPoints($this->co->tenant->id, $this->clienta->id))->toBeLessThanOrEqual(100);
        });
    });
});
