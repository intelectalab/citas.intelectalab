<?php

use App\Models\Branch;
use App\Models\Professional;
use App\Models\Service;
use App\Support\AppointmentScheduler;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2027-03-22 08:00', 'America/Lima'));
    $this->co = $this->company(['modules_off' => []]);
    $this->servicio = $this->servicePriced($this->co->tenant, 80, 'Limpieza dental');
    DB::table('services')->where('id', $this->servicio->id)->update(['duration_minutes' => 60, 'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0, 'requires_deposit' => false]);
    $this->pro = $this->professional($this->co, 'Carla Bloqueos');
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Bloqueos');
    $this->otra = $this->customer($this->co->tenant, 'Marta', 'Bloqueos');
    $this->local = fn (string $id) => Carbon::parse(DB::table('appointments')->where('id', $id)->value('starts_at'))->setTimezone('America/Lima')->format('Y-m-d H:i');
});

describe('177 y 590: resolver varias citas a la vez', function () {
    it('reprograma todas las citas de un bloqueo al horario libre más cercano desde otro día', function () {
        $a = $this->book($this->co, $this->clienta, $this->servicio, $this->pro, '2027-03-30T10:00')->assertCreated()->json('id');
        $b = $this->book($this->co, $this->otra, $this->servicio, $this->pro, '2027-03-30T15:00')->assertCreated()->json('id');
        $this->book($this->co, $this->otra, $this->servicio, $this->pro, '2027-03-31T10:00')->assertCreated();

        $res = $this->as($this->co->owner)->postJson('/api/appointments/bulk-reschedule', ['ids' => [$a, $b], 'mode' => 'first_free', 'date' => '2027-03-31', 'reason' => 'El doctor se enfermó'])
            ->assertOk()->json();

        expect($res['done'])->toBe(2)
            ->and($res['failed'])->toBe([])
            ->and(($this->local)($a))->toBe('2027-03-31 11:00')
            ->and(($this->local)($b))->toBe('2027-03-31 15:00')
            ->and(DB::table('audit_events')->where('action', 'appointment.bulk_rescheduled')->exists())->toBeTrue();
    });

    it('a la misma hora: la que choca se queda y se informa', function () {
        $a = $this->book($this->co, $this->clienta, $this->servicio, $this->pro, '2027-03-30T10:00')->assertCreated()->json('id');
        $b = $this->book($this->co, $this->otra, $this->servicio, $this->pro, '2027-03-30T12:00')->assertCreated()->json('id');
        $this->book($this->co, $this->otra, $this->servicio, $this->pro, '2027-04-01T12:00')->assertCreated();

        $res = $this->as($this->co->owner)->postJson('/api/appointments/bulk-reschedule', ['ids' => [$a, $b], 'mode' => 'same_time', 'date' => '2027-04-01'])->assertOk()->json();

        expect($res['done'])->toBe(1)
            ->and($res['failed'])->toHaveCount(1)
            ->and(($this->local)($a))->toBe('2027-04-01 10:00')
            ->and(($this->local)($b))->toBe('2027-03-30 12:00');
    });

    it('sin permiso de editar la agenda no se puede', function () {
        $a = $this->book($this->co, $this->clienta, $this->servicio, $this->pro, '2027-03-30T10:00')->assertCreated()->json('id');

        $this->as($this->staff($this->co, 'marketing'))->postJson('/api/appointments/bulk-reschedule', ['ids' => [$a], 'mode' => 'same_time', 'date' => '2027-04-01'])->assertForbidden();
    });
});

describe('179: bloqueos que se repiten', function () {
    it('crea una fecha por cada lunes hasta la fecha final y borra las siguientes de la serie', function () {
        $res = $this->as($this->co->owner)->postJson('/api/availability-blocks', [
            'professional_id' => $this->pro->id, 'kind' => 'other', 'reason' => 'Reunión de equipo',
            'starts_at' => '2027-03-29T08:00', 'ends_at' => '2027-03-29T09:00',
            'repeat_until' => '2027-04-26', 'repeat_days' => [1],
        ])->assertCreated()->json();

        expect($res['created_count'])->toBe(5)
            ->and($res['repeat_label'])->toBe('Cada lunes hasta el 26/04/2027');

        $serie = DB::table('availability_blocks')->where('series_id', $res['series_id'])->orderBy('starts_at')->get();
        expect($serie)->toHaveCount(5)
            ->and(Carbon::parse($serie[1]->starts_at)->setTimezone('America/Lima')->format('Y-m-d H:i'))->toBe('2027-04-05 08:00');

        $check = (new AppointmentScheduler($this->co->tenant->fresh()))->check(Service::with('status')->find($this->servicio->id), Professional::with('status')->find($this->pro->id), Branch::find($this->co->branch->id), Carbon::parse('2027-04-12 08:00', 'America/Lima'), 60);
        expect(collect($check['reasons'])->pluck('code')->all())->toContain('BLOCKED_SOFT');

        $this->as($this->co->owner)->deleteJson("/api/availability-blocks/{$serie[2]->id}?scope=following")->assertOk();
        expect(DB::table('availability_blocks')->where('series_id', $res['series_id'])->count())->toBe(2);
    });

    it('cada dos semanas, lunes y miércoles', function () {
        $res = $this->as($this->co->owner)->postJson('/api/availability-blocks', [
            'professional_id' => $this->pro->id, 'kind' => 'other', 'reason' => 'Capacitación',
            'starts_at' => '2027-03-29T13:00', 'ends_at' => '2027-03-29T14:00',
            'repeat_until' => '2027-04-25', 'repeat_days' => [1, 3], 'repeat_every' => 2,
        ])->assertCreated()->json();

        $dias = DB::table('availability_blocks')->where('series_id', $res['series_id'])->orderBy('starts_at')->pluck('starts_at')
            ->map(fn ($v) => Carbon::parse($v)->setTimezone('America/Lima')->format('m-d'))->all();
        expect($dias)->toBe(['03-29', '03-31', '04-12', '04-14']);
    });

    it('no deja repetir si alguna fecha choca con otro bloqueo', function () {
        $this->as($this->co->owner)->postJson('/api/availability-blocks', [
            'professional_id' => $this->pro->id, 'kind' => 'vacation', 'reason' => 'Viaje',
            'starts_at' => '2027-04-12T00:00', 'ends_at' => '2027-04-13T00:00',
        ])->assertCreated();

        $this->as($this->co->owner)->postJson('/api/availability-blocks', [
            'professional_id' => $this->pro->id, 'kind' => 'other', 'reason' => 'Reunión',
            'starts_at' => '2027-03-29T08:00', 'ends_at' => '2027-03-29T09:00', 'repeat_until' => '2027-04-26',
        ])->assertStatus(422)->assertJsonValidationErrors('starts_at');

        expect(DB::table('availability_blocks')->where('reason', 'Reunión')->count())->toBe(0);
    });
});

describe('226: feriado de medio día', function () {
    it('solo deja agendar dentro de las horas de atención y lista como afectadas las de fuera', function () {
        $tarde = $this->book($this->co, $this->clienta, $this->servicio, $this->pro, '2027-03-24T15:00')->assertCreated()->json('id');
        $this->book($this->co, $this->otra, $this->servicio, $this->pro, '2027-03-24T09:00')->assertCreated();

        $feriado = $this->as($this->co->owner)->postJson('/api/holidays', ['name' => 'Nochebuena', 'date' => '2027-03-24', 'closed' => true, 'open_from' => '08:00', 'open_until' => '13:00'])
            ->assertCreated()->json();

        expect($feriado['open_from'])->toBe('08:00')->and($feriado['affected_count'])->toBe(1);
        $detalle = $this->as($this->co->owner)->getJson("/api/holidays/{$feriado['id']}")->assertOk()->json('affected');
        expect(collect($detalle)->pluck('id')->all())->toBe([$tarde]);

        $revisar = fn (string $hora) => (new AppointmentScheduler($this->co->tenant->fresh()))->check(Service::with('status')->find($this->servicio->id), Professional::with('status')->find($this->pro->id), Branch::find($this->co->branch->id), Carbon::parse("2027-03-24 {$hora}", 'America/Lima'), 60);

        expect($revisar('11:00')['ok'])->toBeTrue()
            ->and(collect($revisar('12:30')['reasons'])->pluck('code')->all())->toContain('HOLIDAY')
            ->and(collect($revisar('16:00')['reasons'])->firstWhere('code', 'HOLIDAY')['detail'])->toBe('Nochebuena: solo se atiende de 08:00 a 13:00');

        $dia = $this->as($this->co->owner)->getJson('/api/appointments/day?date=2027-03-24&branch_id=' . $this->co->branch->id)->assertOk()->json();
        expect($dia['holidays'][0]['open_until'])->toBe('13:00');
    });

    it('pide las dos horas y que el cierre sea después de la apertura', function () {
        $this->as($this->co->owner)->postJson('/api/holidays', ['name' => 'X', 'date' => '2027-03-24', 'closed' => true, 'open_from' => '08:00'])->assertStatus(422)->assertJsonValidationErrors('open_until');
        $this->as($this->co->owner)->postJson('/api/holidays', ['name' => 'X', 'date' => '2027-03-24', 'closed' => true, 'open_from' => '13:00', 'open_until' => '08:00'])->assertStatus(422)->assertJsonValidationErrors('open_until');
    });
});

describe('240: zona horaria de la sede en ausencias y feriados', function () {
    it('el cierre de una sede en otro país se escribe en su hora y el feriado cuenta su día local', function () {
        $madrid = $this->branch($this->co, 'Sede Madrid');
        $madrid->update(['timezone' => 'Europe/Madrid']);

        $bloqueo = $this->as($this->co->owner)->postJson('/api/availability-blocks', [
            'branch_id' => $madrid->id, 'kind' => 'closure', 'reason' => 'Fumigación',
            'starts_at' => '2027-03-24T09:00', 'ends_at' => '2027-03-24T12:00',
        ])->assertCreated()->json();

        $fila = DB::table('availability_blocks')->where('id', $bloqueo['id'])->first();
        expect(Carbon::parse($fila->starts_at)->utc()->format('H:i'))->toBe('08:00')
            ->and($bloqueo['starts_at'])->toBe('2027-03-24T09:00')
            ->and($bloqueo['timezone'])->toBe('Europe/Madrid');

        $proMadrid = $this->professional($this->co, 'Pablo Madrid', 0, Branch::find($madrid->id));
        DB::table('appointments')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'code' => 'CITA-MAD-1', 'branch_id' => $madrid->id,
            'customer_id' => $this->clienta->id, 'service_id' => $this->servicio->id, 'professional_id' => $proMadrid->id,
            'starts_at' => Carbon::parse('2027-03-25 00:30', 'Europe/Madrid')->toIso8601String(), 'ends_at' => Carbon::parse('2027-03-25 01:30', 'Europe/Madrid')->toIso8601String(),
            'status' => 'confirmed', 'source' => 'staff', 'price' => 80, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $feriado = $this->as($this->co->owner)->postJson('/api/holidays', ['name' => 'Fiesta local', 'date' => '2027-03-25', 'branch_id' => $madrid->id, 'closed' => true])->assertCreated()->json();
        expect($feriado['affected_count'])->toBe(1);
    });
});

describe('304: horarios de una semana concreta', function () {
    it('con una semana elegida muestra feriados y ausencias de esos días', function () {
        DB::table('holidays')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'date' => '2027-03-24', 'name' => 'Feriado de prueba', 'closed' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->as($this->co->owner)->postJson('/api/availability-blocks', [
            'professional_id' => $this->pro->id, 'kind' => 'leave', 'reason' => 'Cita médica',
            'starts_at' => '2027-03-26T09:00', 'ends_at' => '2027-03-26T11:00',
        ])->assertCreated();

        $sede = collect($this->as($this->co->owner)->getJson('/api/schedules?week=2027-03-24')->assertOk()->json('branches'))->firstWhere('id', $this->co->branch->id);

        expect($sede['week']['start'])->toBe('2027-03-22')
            ->and(collect($sede['week']['days'])->firstWhere('date', '2027-03-24')['holiday']['name'])->toBe('Feriado de prueba')
            ->and($sede['week']['absences'])->toHaveCount(1)
            ->and($sede['week']['absences'][0])->toMatchArray(['professional_id' => $this->pro->id, 'weekday' => 5, 'starts' => '09:00', 'ends' => '11:00']);

        $tipo = collect($this->as($this->co->owner)->getJson('/api/schedules')->json('branches'))->firstWhere('id', $this->co->branch->id);
        expect($tipo['week'])->toBeNull();
    });
});

describe('816: el candado cuenta los tiempos de preparación', function () {
    it('la base no deja guardar una cita dentro de la limpieza de otra, salvo sobre-agenda', function () {
        DB::table('services')->where('id', $this->servicio->id)->update(['buffer_after_minutes' => 30]);
        $this->book($this->co, $this->clienta, $this->servicio, $this->pro, '2027-03-24T10:00')->assertCreated();

        $base = [
            'tenant_id' => $this->co->tenant->id, 'branch_id' => $this->co->branch->id, 'customer_id' => $this->otra->id,
            'service_id' => $this->servicio->id, 'professional_id' => $this->pro->id, 'status' => 'confirmed', 'source' => 'staff', 'price' => 80,
            'starts_at' => Carbon::parse('2027-03-24 11:10', 'America/Lima'), 'ends_at' => Carbon::parse('2027-03-24 12:10', 'America/Lima'),
        ];

        expect(fn () => DB::transaction(fn () => \App\Models\Appointment::create($base + ['code' => 'CITA-X1'])))->toThrow(\Illuminate\Database\QueryException::class, 'appointments_buffer_overlap');

        $forzada = \App\Models\Appointment::create($base + ['code' => 'CITA-X2', 'override_reason' => 'La clienta llegó antes']);
        expect($forzada->exists)->toBeTrue();
    });

    it('si la empresa apaga los tiempos de preparación, la base tampoco los exige', function () {
        DB::table('services')->where('id', $this->servicio->id)->update(['buffer_after_minutes' => 30]);
        $this->setRules($this->co->tenant, ['agenda.respect_buffers' => false]);
        $this->book($this->co, $this->clienta, $this->servicio, $this->pro, '2027-03-24T10:00')->assertCreated();
        $this->book($this->co, $this->otra, $this->servicio, $this->pro, '2027-03-24T11:00')->assertCreated();
    });

    it('cambiar el estado de una cita vieja no vuelve a revisar la limpieza', function () {
        $cita = $this->book($this->co, $this->clienta, $this->servicio, $this->pro, '2027-03-24T10:00')->assertCreated()->json('id');
        DB::table('services')->where('id', $this->servicio->id)->update(['buffer_before_minutes' => 30]);
        $this->book($this->co, $this->otra, $this->servicio, $this->pro, '2027-03-24T11:00', ['override_reason' => 'Urgencia'])->assertCreated();

        $this->as($this->co->owner)->postJson("/api/appointments/{$cita}/status", ['status' => 'cancelled', 'reason' => 'Viaje'])->assertOk();
    });
});

describe('566: al reprogramar una cita con adelanto el plazo se mide con la fecha nueva', function () {
    it('cancelar a tiempo respecto de la fecha nueva deja el adelanto como saldo a favor', function () {
        DB::table('services')->where('id', $this->servicio->id)->update(['online_booking' => true, 'requires_deposit' => true, 'deposit_type' => 'percent', 'deposit_value' => 30]);

        $token = $this->as($this->clienta)->postJson('/api/portal/appointments', [
            'service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'professional_id' => $this->pro->id,
            'starts_at' => '2027-03-24T10:00',
        ])->assertStatus(202)->json('deposit.token');
        $this->postJson("/api/pay/{$token}/simulate", ['result' => 'approved'])->assertOk();
        $cita = DB::table('appointments')->where('customer_id', $this->clienta->id)->latest('created_at')->first();

        $this->as($this->co->owner)->postJson("/api/appointments/{$cita->id}/reschedule", ['starts_at' => '2027-03-30T10:00'])->assertOk();

        $this->travelTo(Carbon::parse('2027-03-24 09:00', 'America/Lima'));
        $this->as($this->co->owner)->postJson("/api/appointments/{$cita->id}/status", ['status' => 'cancelled', 'reason' => 'Ya no puede'])->assertOk();

        expect(DB::table('sales')->where('appointment_id', $cita->id)->value('deposit_outcome'))->toBe('credited');
    });
});
