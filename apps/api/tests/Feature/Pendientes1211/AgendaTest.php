<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->servicio = $this->servicePriced($this->co->tenant, 80, 'Manicure');
    DB::table('services')->where('id', $this->servicio->id)->update(['duration_minutes' => 60, 'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0, 'online_booking' => true, 'requires_deposit' => false]);
    $this->ana = $this->professional($this->co, 'Ana Torres');
    $this->beto = $this->professional($this->co, 'Beto Ríos');
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    $this->otra = $this->customer($this->co->tenant, 'Marta', 'Quispe');
});

describe('lista de espera de uno en uno', function () {
    it('la tarea que avanza la lista corre sola cada 5 minutos', function () {
        $tareas = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->filter(fn ($e) => str_contains((string) $e->command, 'waitlist:advance'));

        expect($tareas)->toHaveCount(1)
            ->and($tareas->first()->expression)->toBe('*/5 * * * *');

        $this->artisan('waitlist:advance')->assertExitCode(0);
    });

    it('la tarea borra los horarios apartados que vencieron hace rato', function () {
        DB::table('slot_holds')->insert([
            'tenant_id' => $this->co->tenant->id, 'branch_id' => $this->co->branch->id, 'service_id' => $this->servicio->id,
            'professional_id' => $this->ana->id, 'token' => Str::random(40), 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour(),
            'held_until' => now()->subHours(3), 'created_at' => now()->subHours(3),
        ]);

        $this->artisan('waitlist:advance')->assertExitCode(0);

        expect(DB::table('slot_holds')->count())->toBe(0);
    });
});

describe('apartar el horario mientras se reserva, sin adelanto', function () {
    beforeEach(function () {
        $this->slug = DB::table('tenants')->where('id', $this->co->tenant->id)->value('slug');
        RateLimiter::clear('write|' . $this->slug . '|127.0.0.1');
        $this->hora = $this->at($this->co->tenant, '10:00');
        $this->apartar = fn (array $extra = []) => $this->postJson("/api/public/booking/{$this->slug}/hold", $extra + [
            'service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'professional_id' => $this->ana->id, 'starts_at' => $this->hora,
        ]);
        $this->horarios = fn (array $extra = []) => collect($this->getJson("/api/public/booking/{$this->slug}/availability?" . http_build_query($extra + [
            'service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'professional_id' => $this->ana->id, 'date' => substr($this->hora, 0, 10),
        ]))->assertOk()->json('times'))->all();
    });

    it('de fábrica aparta 10 minutos y nadie más puede tomar ese horario', function () {
        $hold = ($this->apartar)()->assertOk()->json('hold');

        expect($hold['minutes'])->toBe(10)
            ->and(Carbon::parse($hold['held_until'])->diffInMinutes(now(), true))->toBeGreaterThan(9.0);

        ($this->apartar)()->assertStatus(409)->assertJsonPath('code', 'SLOT_UNAVAILABLE');

        expect(($this->horarios)())->not->toContain('10:00')
            ->and(($this->horarios)(['hold_token' => $hold['token']]))->toContain('10:00');

        $this->book($this->co, $this->otra, $this->servicio, $this->ana, $this->hora)->assertStatus(409);
    });

    it('quien lo apartó reserva con su horario y el apartado se libera', function () {
        $hold = ($this->apartar)()->assertOk()->json('hold');

        $this->postJson("/api/public/booking/{$this->slug}/appointments", [
            'service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'professional_id' => $this->ana->id, 'starts_at' => $this->hora,
            'first_name' => 'Rosa', 'last_name' => 'Huamán', 'document_number' => '45678912', 'phone' => '987 654 321',
            'email' => 'rosa.huaman@cliente.test', 'accept_privacy' => true, 'request_key' => (string) Str::uuid(), 'hold_token' => $hold['token'],
        ])->assertCreated();

        expect(DB::table('slot_holds')->where('token', $hold['token'])->exists())->toBeFalse();
    });

    it('vencido el plazo, el horario vuelve a estar libre', function () {
        ($this->apartar)()->assertOk();

        $this->travel(11)->minutes();

        expect(($this->horarios)())->toContain('10:00');
    });

    it('con la regla en 0 no se aparta nada', function () {
        $this->setRules($this->co->tenant, ['booking.hold_minutes' => 0]);

        ($this->apartar)()->assertOk()->assertJsonPath('hold', null);

        expect(DB::table('slot_holds')->count())->toBe(0);
    });

    it('desde el portal también se aparta y la regla aparece en Reglas del negocio', function () {
        $this->as($this->clienta)->postJson('/api/portal/holds', [
            'service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'professional_id' => $this->ana->id, 'starts_at' => $this->hora,
        ])->assertOk()->assertJsonPath('hold.minutes', 10);

        $this->book($this->co, $this->otra, $this->servicio, $this->ana, $this->hora)->assertStatus(409);

        $reglas = collect(\App\Support\RuleCatalog::all($this->co->tenant->fresh()))->keyBy('key');
        expect($reglas['booking.hold_minutes']['value'])->toBe(10)
            ->and($reglas['cancel.late_online']['value'])->toBeFalse()
            ->and($reglas['noshow.undo_hours']['value'])->toBe(48);
    });
});

describe('capacidad de la sala', function () {
    beforeEach(function () {
        $this->sala = function (int $capacidad) {
            $id = (string) Str::uuid();
            DB::table('rooms')->insert([
                'id' => $id, 'tenant_id' => $this->co->tenant->id, 'branch_id' => $this->co->branch->id, 'name' => 'Sala grupal',
                'kind' => 'room', 'status' => 'active', 'capacity' => $capacidad, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('service_rooms')->insert(['tenant_id' => $this->co->tenant->id, 'service_id' => $this->servicio->id, 'room_id' => $id]);

            return $id;
        };
        $this->carla = $this->professional($this->co, 'Carla Soto');
        $this->tercera = $this->customer($this->co->tenant, 'Sara', 'Lima');
    });

    it('una sala con capacidad 2 admite dos citas a la vez y no una tercera', function () {
        $sala = ($this->sala)(2);
        $hora = $this->at($this->co->tenant, '10:00');

        $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $hora)->assertCreated()->assertJsonPath('room.id', $sala);
        $this->book($this->co, $this->otra, $this->servicio, $this->beto, $this->at($this->co->tenant, '10:30'))->assertCreated()->assertJsonPath('room.id', $sala);
        $this->book($this->co, $this->tercera, $this->servicio, $this->carla, $hora, ['override_reason' => 'Urgente'])
            ->assertStatus(409)
            ->assertJsonPath('reasons.0.code', 'ROOM_BUSY')
            ->assertJsonPath('reasons.0.message', 'La sala Sala grupal ya tiene sus 2 lugares ocupados a esa hora');
    });

    it('de fábrica (capacidad 1) sigue siendo una cita a la vez', function () {
        ($this->sala)(1);

        $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '10:00'))->assertCreated();
        $this->book($this->co, $this->otra, $this->servicio, $this->beto, $this->at($this->co->tenant, '10:30'), ['override_reason' => 'Urgente'])
            ->assertStatus(409)->assertJsonPath('reasons.0.code', 'ROOM_BUSY');
    });

    it('un bloqueo de la sala la cierra entera aunque tenga capacidad', function () {
        $sala = ($this->sala)(3);
        $inicio = Carbon::createFromFormat('Y-m-d\TH:i', $this->at($this->co->tenant, '09:00'), 'America/Lima');
        DB::table('room_blocks')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'room_id' => $sala,
            'starts_at' => $inicio->copy()->utc(), 'ends_at' => $inicio->copy()->addHours(4)->utc(), 'reason' => 'Pintura', 'created_at' => now(),
        ]);

        $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '10:00'), ['override_reason' => 'Urgente'])
            ->assertStatus(409)->assertJsonPath('reasons.0.code', 'ROOM_BUSY');
    });

    it('la lista de salas muestra el mantenimiento con fechas que está en curso', function () {
        $sala = ($this->sala)(1);
        DB::table('room_blocks')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'room_id' => $sala,
            'starts_at' => now()->subHour(), 'ends_at' => now()->addDays(2), 'reason' => 'Cambio de camilla', 'created_at' => now(),
        ]);

        $fila = collect($this->as($this->co->owner)->getJson('/api/rooms')->assertOk()->json('rooms'))->firstWhere('id', $sala);

        expect($fila['block_now']['reason'])->toBe('Cambio de camilla')
            ->and($fila['block_now']['ends_at'])->toStartWith(now('America/Lima')->addDays(2)->format('Y-m-d'));
    });
});

describe('desactivar a un profesional pasando sus citas a otro', function () {
    beforeEach(function () {
        $this->inactivo = DB::table('statuses')->join('status_modules', 'status_modules.id', '=', 'statuses.module_id')
            ->where('status_modules.name', 'professionals')->where('statuses.slug', 'inactive')->value('statuses.id');
        $this->c1 = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '10:00'))->assertCreated()->json('id');
        $this->c2 = $this->book($this->co, $this->otra, $this->servicio, $this->ana, $this->at($this->co->tenant, '12:00'))->assertCreated()->json('id');
        $this->book($this->co, $this->customer($this->co->tenant, 'Sara', 'Lima'), $this->servicio, $this->beto, $this->at($this->co->tenant, '12:00'))->assertCreated();
        $this->desactivar = fn (array $extra = []) => $this->as($this->co->owner)->putJson("/api/professionals/{$this->ana->id}", $extra + ['status_id' => $this->inactivo]);
    });

    it('ofrece a quién pasarlas y muestra antes cuáles no se pueden y por qué', function () {
        ($this->desactivar)()->assertStatus(422)->assertJsonPath('code', 'HAS_FUTURE')->assertJsonPath('transfer_options.0.id', $this->beto->id);

        $vista = $this->as($this->co->owner)->getJson("/api/professionals/{$this->ana->id}/transfer-preview?to={$this->beto->id}")->assertOk()->json();

        expect(collect($vista['moved'])->pluck('id')->all())->toBe([$this->c1])
            ->and(collect($vista['blocked'])->pluck('id')->all())->toBe([$this->c2])
            ->and($vista['blocked'][0]['reason'])->toContain('ya tiene una cita')
            ->and(DB::table('appointments')->where('id', $this->c1)->value('professional_id'))->toBe($this->ana->id);
    });

    it('al confirmar, pasa las que puede, deja las otras y desactiva', function () {
        $respuesta = ($this->desactivar)(['future_action' => 'transfer', 'transfer_to' => $this->beto->id])->assertOk()->json();

        expect(DB::table('appointments')->where('id', $this->c1)->value('professional_id'))->toBe($this->beto->id)
            ->and(DB::table('appointments')->where('id', $this->c2)->value('professional_id'))->toBe($this->ana->id)
            ->and(DB::table('professionals')->where('id', $this->ana->id)->value('status_id'))->toBe($this->inactivo)
            ->and($respuesta['future_appointments'])->toBe(1)
            ->and($respuesta['notice'])->toContain('Se pasó 1 cita a Beto Ríos')
            ->and($respuesta['notice'])->toContain(DB::table('appointments')->where('id', $this->c2)->value('code'))
            ->and(DB::table('appointment_status_history')->where('appointment_id', $this->c1)->where('reason', 'like', 'Se pasó de Ana Torres a Beto Ríos%')->exists())->toBeTrue();

        $bitacora = json_decode((string) DB::table('audit_events')->where('action', 'professional.updated')->where('entity_id', $this->ana->id)->latest('created_at')->value('after_data'), true);

        expect($bitacora['future_moved'] ?? null)->toBe('1 a Beto Ríos')
            ->and($bitacora['future_kept'] ?? null)->toBe(1);
    });
});

describe('cancelar tarde desde el portal', function () {
    beforeEach(function () {
        $this->setRules($this->co->tenant, ['penalties.enabled' => true, 'cancel.late_fee_percent' => 25, 'cancel.window_hours' => 24]);
        $this->cita = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '10:00'))->assertCreated()->json('id');
        $this->travelTo(Carbon::parse(DB::table('appointments')->where('id', $this->cita)->value('starts_at'))->subHours(5));
        $this->enPortal = fn () => collect($this->as($this->clienta)->getJson('/api/portal/overview')->assertOk()->json('appointments'))->firstWhere('id', $this->cita);
    });

    it('de fábrica pide llamar a la sede', function () {
        expect(($this->enPortal)()['can_cancel'])->toBeFalse()
            ->and(($this->enPortal)()['late_cancel'])->toBeNull();

        $this->as($this->clienta)->postJson("/api/portal/appointments/{$this->cita}/cancel")->assertForbidden();
    });

    it('encendida, muestra el cargo, cancela y deja el cobro de la penalidad', function () {
        $this->setRules($this->co->tenant, ['cancel.late_online' => true]);

        $vista = ($this->enPortal)();
        expect($vista['can_cancel'])->toBeTrue()
            ->and($vista['late_cancel']['fee'])->toEqual(20);

        $this->as($this->clienta)->postJson("/api/portal/appointments/{$this->cita}/cancel", ['reason' => 'Viaje'])->assertOk();

        expect(DB::table('appointments')->where('id', $this->cita)->value('status'))->toBe('cancelled')
            ->and((float) DB::table('sale_items')->where('appointment_id', $this->cita)->where('item_type', 'penalty')->value('total'))->toBe(20.0);
    });
});

describe('el adelanto al cancelar tarde', function () {
    beforeEach(function () {
        DB::table('services')->where('id', $this->servicio->id)->update(['requires_deposit' => true, 'deposit_type' => 'percent', 'deposit_value' => 30]);
        $this->setRules($this->co->tenant, ['cancel.window_hours' => 12]);
        $this->reservarYPagar = function () {
            $token = $this->as($this->clienta)->postJson('/api/portal/appointments', [
                'service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'professional_id' => $this->ana->id,
                'starts_at' => $this->at($this->co->tenant, '10:00'),
            ])->assertStatus(202)->json('deposit.token');
            $this->postJson("/api/pay/{$token}/simulate", ['result' => 'approved'])->assertOk();

            return DB::table('appointments')->where('tenant_id', $this->co->tenant->id)->where('customer_id', $this->clienta->id)->latest('created_at')->first();
        };
        $this->cancelarTarde = function ($cita) {
            $this->travelTo(Carbon::parse($cita->starts_at)->subHours(2));
            $this->as($this->co->owner)->postJson("/api/appointments/{$cita->id}/status", ['status' => 'cancelled', 'reason' => 'Avisó tarde'])->assertOk();
        };
        $this->ventaDe = fn ($cita) => DB::table('sales')->where('appointment_id', $cita->id)->first();
    });

    it('de fábrica el adelanto queda para la empresa', function () {
        $cita = ($this->reservarYPagar)();
        ($this->cancelarTarde)($cita);

        expect(($this->ventaDe)($cita)->deposit_outcome)->toBe('retained');
    });

    it('si no se queda con el adelanto de quien falta, cancelar tarde tampoco lo pierde', function () {
        $this->setRules($this->co->tenant, ['noshow.keep_deposit' => false]);
        $cita = ($this->reservarYPagar)();
        ($this->cancelarTarde)($cita);

        $venta = ($this->ventaDe)($cita);
        expect($venta->deposit_outcome)->toBe('credited')
            ->and(\App\Support\CustomerCredit::balance($this->co->tenant->id, $this->clienta->id))->toBe(24.0)
            ->and(DB::table('sale_items')->where('sale_id', $venta->id)->value('description'))->toContain('canceló tarde');
    });
});

describe('«No asistió» en lote y deshacerlo', function () {
    beforeEach(function () {
        $this->pasada = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '10:00'))->assertCreated()->json('id');
        $this->futura = $this->book($this->co, $this->otra, $this->servicio, $this->ana, $this->at($this->co->tenant, '10:00', 6))->assertCreated()->json('id');
        $this->travelTo(Carbon::parse(DB::table('appointments')->where('id', $this->pasada)->value('starts_at'))->addHours(2));
        $this->recepcion = $this->staff($this->co, 'reception');
    });

    it('marca en lote solo las que ya pasaron', function () {
        $r = $this->as($this->co->owner)->postJson('/api/appointments/bulk-status', ['ids' => [$this->pasada, $this->futura], 'status' => 'no_show'])->assertOk()->json();

        expect($r['done'])->toBe(1)
            ->and($r['failed'][0]['id'])->toBe($this->futura)
            ->and(DB::table('appointments')->where('id', $this->pasada)->value('status'))->toBe('no_show')
            ->and(DB::table('appointments')->where('id', $this->futura)->value('status'))->toBe('pending');
    });

    it('quien solo puede marcar «No asistió» lo hace en lote sin poder confirmar ni cancelar', function () {
        $ids = App\Support\Access::permissionIds();
        foreach (['agenda.confirm', 'agenda.cancel'] as $perm) {
            DB::table('user_permissions')->insert(['tenant_id' => $this->co->tenant->id, 'user_id' => $this->recepcion->id, 'permission_id' => $ids[$perm], 'granted' => false, 'created_at' => now()]);
        }

        $this->as($this->recepcion)->postJson('/api/appointments/bulk-status', ['ids' => [$this->pasada], 'status' => 'no_show'])->assertOk()->assertJsonPath('done', 1);
        $r = $this->as($this->recepcion)->postJson('/api/appointments/bulk-status', ['ids' => [$this->futura], 'status' => 'confirmed'])->assertOk()->json();

        expect($r['done'])->toBe(0)
            ->and(DB::table('appointments')->where('id', $this->futura)->value('status'))->toBe('pending');
    });

    it('recepción puede deshacerlo dentro de 48 horas; después solo el administrador', function () {
        $this->as($this->co->owner)->postJson("/api/appointments/{$this->pasada}/status", ['status' => 'no_show'])->assertOk();
        $this->travel(47)->hours();
        $this->as($this->recepcion)->getJson("/api/appointments/{$this->pasada}")->assertOk()->assertJsonPath('can_undo_no_show', true);

        $this->travel(2)->hours();
        $this->as($this->recepcion)->getJson("/api/appointments/{$this->pasada}")->assertOk()->assertJsonPath('can_undo_no_show', false);
        $this->as($this->recepcion)->postJson("/api/appointments/{$this->pasada}/undo-no-show")->assertStatus(422)->assertJsonPath('code', 'POLICY');

        $this->as($this->co->owner)->postJson("/api/appointments/{$this->pasada}/undo-no-show")->assertOk();
        expect(DB::table('appointments')->where('id', $this->pasada)->value('status'))->not->toBe('no_show');
    });
});
