<?php

use App\Support\AppointmentFlow;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->co = $this->company();
    $this->servicio = $this->servicePriced($this->co->tenant, 80, 'Limpieza facial');
    DB::table('services')->where('id', $this->servicio->id)->update(['duration_minutes' => 60, 'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0]);
    $this->ana = $this->professional($this->co, 'Ana Torres');
    $this->beto = $this->professional($this->co, 'Beto Ríos');
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    $this->otra = $this->customer($this->co->tenant, 'Rosa', 'Quispe');
    DB::table('customers')->whereIn('id', [$this->clienta->id, $this->otra->id])->update(['email' => DB::raw("lower(first_name) || '@correo.test'")]);
});

describe('cambiar la duración estirando la cita', function () {
    it('cambia solo el fin, no la cuenta como reprogramada y no avisa al cliente', function () {
        $id = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '10:00'))->assertCreated()->json('id');

        $cita = $this->as($this->co->owner)->postJson("/api/appointments/{$id}/reschedule", [
            'starts_at' => $this->at($this->co->tenant, '10:00'), 'professional_id' => $this->ana->id, 'duration_minutes' => 90,
        ])->assertOk()->json();

        expect($cita['duration_minutes'])->toBe(90)
            ->and(substr($cita['ends_at'], 11, 5))->toBe('11:30')
            ->and($cita['reschedule_count'])->toBe(0);
        expect(DB::table('messages')->where('kind', 'appointment_rescheduled')->count())->toBe(0);
        expect(DB::table('appointment_status_history')->where('appointment_id', $id)->where('reason', 'like', '%Duración cambiada de 60 a 90 min%')->exists())->toBeTrue();
    });

    it('no deja estirarla encima de otra cita del mismo profesional', function () {
        $id = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '10:00'))->assertCreated()->json('id');
        $this->book($this->co, $this->otra, $this->servicio, $this->ana, $this->at($this->co->tenant, '11:00'))->assertCreated();

        $this->as($this->co->owner)->postJson("/api/appointments/{$id}/reschedule", [
            'starts_at' => $this->at($this->co->tenant, '10:00'), 'professional_id' => $this->ana->id, 'duration_minutes' => 90,
        ])->assertStatus(409)->assertJsonPath('code', 'SLOT_UNAVAILABLE');
    });
});

describe('atención que se alarga', function () {
    beforeEach(function () {
        $this->actual = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '08:00'))->assertCreated()->json('id');
        $this->siguiente = $this->book($this->co, $this->otra, $this->servicio, $this->ana, $this->at($this->co->tenant, '10:00'))->assertCreated()->json('id');
        $this->travelTo($this->at($this->co->tenant, '08:50'));
        $base = now()->startOfMinute();
        DB::table('appointments')->where('id', $this->actual)->update([
            'status' => AppointmentFlow::IN_PROGRESS, 'starts_at' => $base->copy()->subMinutes(50), 'ends_at' => $base->copy()->addMinutes(10),
            'checked_in_at' => $base->copy()->subMinutes(55), 'started_at' => $base->copy()->subMinutes(50),
        ]);
        DB::table('appointments')->where('id', $this->siguiente)->update([
            'status' => AppointmentFlow::CONFIRMED, 'starts_at' => $base->copy()->addMinutes(15), 'ends_at' => $base->copy()->addMinutes(75),
        ]);
        $this->inicioSiguiente = $base->copy()->addMinutes(15);
    });

    it('muestra qué cita se retrasa y cuánto', function () {
        $vista = $this->as($this->co->owner)->getJson("/api/appointments/{$this->actual}/running-late?minutes=30")->assertOk()->json();

        expect($vista['affected'])->toHaveCount(1)
            ->and($vista['affected'][0]['id'])->toBe($this->siguiente)
            ->and($vista['affected'][0]['delay_minutes'])->toBeGreaterThanOrEqual(15);
        $this->assertContrato($vista, 'agenda', 'RunningLate');

        $nada = $this->getJson("/api/appointments/{$this->actual}/running-late?minutes=5")->assertOk()->json();
        expect($nada['affected'])->toBe([]);
    });

    it('corre la cita siguiente y avisa al cliente', function () {
        $respuesta = $this->as($this->co->owner)->postJson("/api/appointments/{$this->actual}/running-late", ['minutes' => 30, 'move' => true])->assertOk()->json();

        $nueva = Carbon::parse(DB::table('appointments')->where('id', $this->siguiente)->value('starts_at'));
        expect($nueva->gt($this->inicioSiguiente))->toBeTrue()
            ->and($respuesta['message'])->toContain('Se corrió 1 cita');
        $mensaje = DB::table('messages')->where('kind', 'appointment_delayed')->where('entity_id', $this->siguiente)->first();
        expect($mensaje)->not->toBeNull()
            ->and($mensaje->subject)->toBe('Tu cita empezará un poco más tarde');
    });

    it('solo avisa sin mover la cita si así se pide', function () {
        $this->as($this->co->owner)->postJson("/api/appointments/{$this->actual}/running-late", ['minutes' => 30, 'move' => false])->assertOk();

        expect(Carbon::parse(DB::table('appointments')->where('id', $this->siguiente)->value('starts_at'))->eq($this->inicioSiguiente))->toBeTrue();
        expect(DB::table('messages')->where('kind', 'appointment_delayed')->count())->toBe(1);
    });

    it('no se usa si la cita no está en atención', function () {
        $this->as($this->co->owner)->postJson("/api/appointments/{$this->siguiente}/running-late", ['minutes' => 30])->assertStatus(422);
    });
});

describe('tiempos de atención con más filtros', function () {
    it('filtra por profesional y servicio y trae el detalle de cada atención', function () {
        foreach ([[$this->ana, 1], [$this->beto, 2]] as [$pro, $dias]) {
            $id = $this->book($this->co, $this->clienta, $this->servicio, $pro, $this->at($this->co->tenant, '10:00', $dias))->assertCreated()->json('id');
            $inicio = now()->subDays($dias)->setTime(10, 0);
            DB::table('appointments')->where('id', $id)->update([
                'status' => AppointmentFlow::COMPLETED, 'starts_at' => $inicio, 'ends_at' => $inicio->copy()->addMinutes(60),
                'started_at' => $inicio, 'completed_at' => $inicio->copy()->addMinutes(75),
            ]);
        }

        $todo = $this->as($this->co->owner)->getJson('/api/appointments/metrics')->assertOk()->json();
        expect($todo['summary']['completed'])->toBe(2)
            ->and($todo['detail'])->toBe([])
            ->and(collect($todo['options']['professionals'])->pluck('name')->all())->toContain('Ana Torres', 'Beto Ríos');
        $this->assertContrato($todo, 'agenda', 'AttentionMetrics');

        $ana = $this->getJson("/api/appointments/metrics?professional_id={$this->ana->id}&branch_id={$this->co->branch->id}")->assertOk()->json();
        expect($ana['summary']['completed'])->toBe(1)
            ->and($ana['detail'])->toHaveCount(1)
            ->and($ana['detail'][0]['professional']['name'])->toBe('Ana Torres')
            ->and($ana['detail'][0]['diff_minutes'])->toEqual(15);
        $this->assertContrato($ana, 'agenda', 'AttentionMetrics');

        $desde = now()->subDays(1)->format('Y-m-d');
        $rango = $this->getJson("/api/appointments/metrics?from={$desde}&to=" . now()->format('Y-m-d'))->assertOk()->json();
        expect($rango['summary']['completed'])->toBe(1);
    });
});

describe('horarios: estirar y mover tramos en la grilla', function () {
    it('cambia un tramo desde la grilla y no deja que se cruce con otro', function () {
        $equipo = $this->as($this->co->owner)->getJson('/api/schedules')->assertOk()->json();
        $ana = collect($equipo['branches'][0]['professionals'])->firstWhere('id', $this->ana->id);
        $lunes = collect($ana['ranges'])->firstWhere('weekday', 1);
        expect($lunes['id'])->not->toBeEmpty();

        $this->patchJson("/api/schedules/{$lunes['id']}", ['weekday' => 1, 'starts' => '09:00', 'ends' => '14:00'])->assertOk()->assertJsonStructure(['outside', 'branch_closed']);
        $fila = DB::table('professional_schedules')->where('id', $lunes['id'])->first();
        expect(substr($fila->starts_local, 0, 5))->toBe('09:00')->and(substr($fila->ends_local, 0, 5))->toBe('14:00');

        DB::table('professional_schedules')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'professional_id' => $this->ana->id,
            'branch_id' => $this->co->branch->id, 'weekday' => 1, 'starts_local' => '15:00', 'ends_local' => '18:00',
        ]);
        $this->patchJson("/api/schedules/{$lunes['id']}", ['weekday' => 1, 'starts' => '09:00', 'ends' => '16:00'])->assertStatus(422)->assertJsonValidationErrors('starts');
        $this->patchJson("/api/schedules/{$lunes['id']}", ['weekday' => 1, 'starts' => '14:00', 'ends' => '13:00'])->assertStatus(422);
    });

    it('quien no puede cambiar horarios no puede mover tramos', function () {
        $id = DB::table('professional_schedules')->where('professional_id', $this->ana->id)->value('id');
        $this->as($this->ana->user)->patchJson("/api/schedules/{$id}", ['weekday' => 1, 'starts' => '09:00', 'ends' => '14:00'])->assertForbidden();
    });
});

describe('paquete con profesional distinto según el día', function () {
    it('arma las fechas con quien atiende cada día', function () {
        $plan = $this->as($this->co->owner)->postJson('/api/package-plans', [
            'name' => 'Dos por semana', 'price' => 300, 'validity_days' => 90,
            'booking_mode' => 'scheduled', 'frequency' => 'custom', 'custom_days' => [['weekday' => 2, 'time' => '10:00'], ['weekday' => 6, 'time' => '11:00']],
            'professional_mode' => 'any', 'late_policy' => 'lose', 'refund_policy' => 'unused_normal',
            'items' => [['service_id' => $this->servicio->id, 'sessions' => 4]],
        ])->assertCreated()->json();

        $revision = $this->postJson('/api/packages/schedule/preview', [
            'branch_id' => $this->co->branch->id, 'customer_id' => $this->clienta->id, 'plan_id' => $plan['id'],
            'first_date' => $this->workday($this->co->tenant)->format('Y-m-d'), 'frequency' => 'custom',
            'custom_days' => [['weekday' => 2, 'time' => '10:00', 'professional_id' => $this->ana->id], ['weekday' => 6, 'time' => '11:00', 'professional_id' => $this->beto->id]],
        ])->assertOk()->json();

        expect($revision['slots'])->toHaveCount(4);
        foreach ($revision['slots'] as $slot) {
            $esperado = Carbon::parse($slot['date'])->dayOfWeek === 2 ? 'Ana Torres' : 'Beto Ríos';
            expect($slot['professional']['name'] ?? null)->toBe($esperado);
        }
    });
});
