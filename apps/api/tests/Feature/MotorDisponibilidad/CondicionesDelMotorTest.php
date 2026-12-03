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
    $this->servicioFila = $this->servicePriced($this->co->tenant, 80, 'Servicio del motor');
    DB::table('services')->where('id', $this->servicioFila->id)->update(['duration_minutes' => 60, 'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0, 'online_booking' => true, 'requires_deposit' => false]);
    $this->proFila = $this->professional($this->co, 'Carla Motor');
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Motor');

    $this->servicio = fn () => Service::with('status')->find($this->servicioFila->id);
    $this->pro = fn () => Professional::with('status')->find($this->proFila->id);
    $this->sede = fn () => Branch::find($this->co->branch->id);
    $this->hora = fn (string $cuando, ?Branch $sede = null) => Carbon::parse($cuando, ($sede ?? ($this->sede)())->timezone ?: 'America/Lima');
    $this->revisar = fn (string $cuando, bool $enLinea = false, ?string $ignorar = null) => (new AppointmentScheduler($this->co->tenant->fresh(), $enLinea))
        ->check(($this->servicio)(), ($this->pro)(), ($this->sede)(), ($this->hora)($cuando), 60, $ignorar);
    $this->codigos = fn (array $resultado) => collect($resultado['reasons'])->pluck('code')->all();
});

it('un horario dentro del horario del profesional, sin nada que choque, está libre', function () {
    expect(($this->revisar)('2027-03-24 10:00'))->toMatchArray(['ok' => true, 'reasons' => []]);
});

it('horario: fuera del horario del profesional no está libre', function () {
    DB::table('professional_schedules')->where('professional_id', $this->proFila->id)->update(['starts_local' => '09:00', 'ends_local' => '13:00']);

    expect(($this->codigos)(($this->revisar)('2027-03-24 08:00')))->toContain('OUT_OF_SCHEDULE')
        ->and(($this->codigos)(($this->revisar)('2027-03-24 12:30')))->toContain('OUT_OF_SCHEDULE')
        ->and(($this->revisar)('2027-03-24 12:00')['ok'])->toBeTrue();
});

it('sede: si la sede está cerrada a esa hora no está libre', function () {
    DB::table('branch_hours')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'branch_id' => $this->co->branch->id, 'weekday' => 3, 'opens_local' => '14:00', 'closes_local' => '20:00']);

    expect(($this->codigos)(($this->revisar)('2027-03-24 10:00')))->toContain('BRANCH_CLOSED')
        ->and(($this->revisar)('2027-03-24 15:00')['ok'])->toBeTrue();
});

it('sede: un servicio que no se da en esa sede no se ofrece', function () {
    $otra = $this->branch($this->co, 'Sede Norte');
    DB::table('service_branches')->insert(['tenant_id' => $this->co->tenant->id, 'service_id' => $this->servicioFila->id, 'branch_id' => $otra->id]);
    Service::forgetBranchMap($this->co->tenant->id);

    expect(($this->codigos)(($this->revisar)('2027-03-24 10:00')))->toContain('SERVICE_NOT_BRANCH');
})->skip(fn () => !\Illuminate\Support\Facades\Schema::hasTable('service_branches'), 'Sin servicios por sede');

it('feriado: un feriado cerrado bloquea todo el día', function () {
    DB::table('holidays')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'date' => '2027-03-24', 'name' => 'Feriado de prueba', 'closed' => true, 'created_at' => now(), 'updated_at' => now()]);

    $resultado = ($this->revisar)('2027-03-24 10:00');

    expect(($this->codigos)($resultado))->toContain('HOLIDAY')
        ->and(collect($resultado['reasons'])->firstWhere('code', 'HOLIDAY')['detail'])->toBe('Feriado de prueba')
        ->and(($this->revisar)('2027-03-25 10:00')['ok'])->toBeTrue();
});

it('bloqueo: una ausencia bloquea solo el tramo que cubre', function () {
    DB::table('availability_blocks')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'professional_id' => $this->proFila->id,
        'starts_at' => ($this->hora)('2027-03-24 11:00')->toIso8601String(), 'ends_at' => ($this->hora)('2027-03-24 13:00')->toIso8601String(), 'reason' => 'Médico', 'kind' => 'leave',
    ]);

    expect(($this->codigos)(($this->revisar)('2027-03-24 10:30')))->toContain('BLOCKED')
        ->and(($this->codigos)(($this->revisar)('2027-03-24 12:00')))->toContain('BLOCKED')
        ->and(($this->revisar)('2027-03-24 10:00')['ok'])->toBeTrue()
        ->and(($this->revisar)('2027-03-24 13:00')['ok'])->toBeTrue();
});

it('citas activas: no deja dos citas a la vez, pero una cancelada libera el horario', function () {
    $cita = $this->book($this->co, $this->clienta, $this->servicioFila, $this->proFila, '2027-03-24T10:00')->assertCreated()->json('id');

    expect(($this->codigos)(($this->revisar)('2027-03-24 10:30')))->toContain('DOUBLE_BOOKING')
        ->and(($this->revisar)('2027-03-24 10:30', false, $cita)['ok'])->toBeTrue();

    $this->as($this->co->owner)->postJson("/api/appointments/{$cita}/status", ['status' => 'cancelled', 'reason' => 'Viaje'])->assertOk();

    expect(($this->revisar)('2027-03-24 10:30')['ok'])->toBeTrue();
});

it('tiempos de preparación: respeta el buffer de otra cita y se puede apagar con la regla', function () {
    DB::table('services')->where('id', $this->servicioFila->id)->update(['buffer_after_minutes' => 30]);
    $this->book($this->co, $this->clienta, $this->servicioFila, $this->proFila, '2027-03-24T10:00')->assertCreated();

    expect(($this->codigos)(($this->revisar)('2027-03-24 11:00')))->toContain('BUFFER')
        ->and(($this->revisar)('2027-03-24 11:30')['ok'])->toBeTrue();

    $this->setRules($this->co->tenant, ['agenda.respect_buffers' => false]);

    expect(($this->revisar)('2027-03-24 11:00')['ok'])->toBeTrue();
});

it('recursos: sin sala libre no hay horario', function () {
    $sala = (string) Str::uuid();
    DB::table('rooms')->insert(['id' => $sala, 'tenant_id' => $this->co->tenant->id, 'branch_id' => $this->co->branch->id, 'name' => 'Cabina única', 'kind' => 'room', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('service_rooms')->insert(['tenant_id' => $this->co->tenant->id, 'service_id' => $this->servicioFila->id, 'room_id' => $sala]);
    $otro = $this->professional($this->co, 'Beto Motor');
    $this->book($this->co, $this->clienta, $this->servicioFila, $otro, '2027-03-24T10:00')->assertCreated();

    expect(($this->codigos)(($this->revisar)('2027-03-24 10:00')))->toContain('ROOM_BUSY')
        ->and(($this->revisar)('2027-03-24 11:00')['ok'])->toBeTrue();
});

it('capacidad: el profesional atiende una cita a la vez y una clase grupal ocupa su horario', function () {
    $otra = $this->customer($this->co->tenant, 'Marta', 'Motor');
    $this->book($this->co, $this->clienta, $this->servicioFila, $this->proFila, '2027-03-24T15:00')->assertCreated();

    $this->book($this->co, $otra, $this->servicioFila, $this->proFila, '2027-03-24T15:00')->assertStatus(409)->assertJsonPath('reasons.0.code', 'DOUBLE_BOOKING');
});

it('intervalo: los horarios ofrecidos siguen el intervalo de la regla', function () {
    $dia = Carbon::parse('2027-03-24', 'America/Lima');
    $cada = fn (int $min) => (new AppointmentScheduler($this->co->tenant->fresh()))->slots(($this->servicio)(), ($this->sede)(), $dia, ($this->pro)(), null, $min)[0]['slots'];

    expect(array_slice($cada(30), 0, 3))->toBe(['08:00', '08:30', '09:00'])
        ->and(array_slice($cada(15), 0, 3))->toBe(['08:00', '08:15', '08:30']);

    $this->setRules($this->co->tenant, ['agenda.slot_interval' => 20]);

    expect(array_slice((new AppointmentScheduler($this->co->tenant->fresh()))->slots(($this->servicio)(), ($this->sede)(), $dia, ($this->pro)())[0]['slots'], 0, 3))->toBe(['08:00', '08:20', '08:40']);
});

it('anticipación mínima: en línea no deja reservar muy cerca, en recepción sí', function () {
    $this->setRules($this->co->tenant, ['booking.min_lead_minutes' => 180]);

    expect(($this->codigos)(($this->revisar)('2027-03-22 10:00', true)))->toContain('LEAD_TIME')
        ->and(($this->revisar)('2027-03-22 10:00', false)['ok'])->toBeTrue()
        ->and(($this->revisar)('2027-03-22 11:00', true)['ok'])->toBeTrue();
});

it('días máximos: en línea no deja reservar más allá de lo permitido', function () {
    $this->setRules($this->co->tenant, ['booking.max_days_ahead' => 10]);

    expect(($this->codigos)(($this->revisar)('2027-04-05 10:00', true)))->toContain('TOO_FAR')
        ->and(($this->revisar)('2027-03-30 10:00', true)['ok'])->toBeTrue()
        ->and(($this->revisar)('2027-04-05 10:00', false)['ok'])->toBeTrue();
});

it('no ofrece horarios que ya pasaron', function () {
    expect(($this->codigos)(($this->revisar)('2027-03-22 07:00')))->toContain('PAST');
});

it('zona horaria: una sede en otro país usa su hora local, también al cambiar de horario de verano', function () {
    $madrid = $this->branch($this->co, 'Sede Madrid');
    $madrid->update(['timezone' => 'Europe/Madrid']);
    foreach (range(0, 6) as $weekday) {
        DB::table('professional_schedules')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'professional_id' => $this->proFila->id,
            'branch_id' => $madrid->id, 'weekday' => $weekday, 'starts_local' => '09:00', 'ends_local' => '18:00',
        ]);
    }
    $sede = Branch::find($madrid->id);
    $motor = fn () => new AppointmentScheduler($this->co->tenant->fresh());
    $local = fn (string $cuando) => Carbon::parse($cuando, 'Europe/Madrid');

    expect($motor()->check(($this->servicio)(), ($this->pro)(), $sede, $local('2027-03-26 09:00'), 60)['ok'])->toBeTrue()
        ->and($motor()->check(($this->servicio)(), ($this->pro)(), $sede, $local('2027-03-26 08:00'), 60)['ok'])->toBeFalse()
        ->and($motor()->check(($this->servicio)(), ($this->pro)(), $sede, $local('2027-03-29 09:00'), 60)['ok'])->toBeTrue()
        ->and($local('2027-03-26 09:00')->utc()->format('H:i'))->toBe('08:00')
        ->and($local('2027-03-29 09:00')->utc()->format('H:i'))->toBe('07:00');

    $antes = $motor()->slots(($this->servicio)(), $sede, $local('2027-03-27 00:00'), ($this->pro)())[0]['slots'];
    $despues = $motor()->slots(($this->servicio)(), $sede, $local('2027-03-29 00:00'), ($this->pro)())[0]['slots'];

    expect($antes[0])->toBe('09:00')->and($despues[0])->toBe('09:00')
        ->and(end($antes))->toBe('17:00')->and(end($despues))->toBe('17:00');
});

it('zona horaria: una cita en Lima no choca con la misma hora escrita en Madrid', function () {
    $madrid = $this->branch($this->co, 'Sede Madrid');
    $madrid->update(['timezone' => 'Europe/Madrid']);
    DB::table('professional_schedules')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'professional_id' => $this->proFila->id,
        'branch_id' => $madrid->id, 'weekday' => 3, 'starts_local' => '00:00', 'ends_local' => '23:59',
    ]);
    $this->book($this->co, $this->clienta, $this->servicioFila, $this->proFila, '2027-03-24T10:00')->assertCreated();
    $sede = Branch::find($madrid->id);
    $motor = new AppointmentScheduler($this->co->tenant->fresh());

    expect($motor->check(($this->servicio)(), ($this->pro)(), $sede, Carbon::parse('2027-03-24 10:00', 'Europe/Madrid'), 60)['ok'])->toBeTrue()
        ->and(collect($motor->check(($this->servicio)(), ($this->pro)(), $sede, Carbon::parse('2027-03-24 16:00', 'Europe/Madrid'), 60)['reasons'])->pluck('code')->all())->toContain('DOUBLE_BOOKING');
});
