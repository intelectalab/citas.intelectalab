<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->servicio = $this->servicePriced($this->co->tenant, 150, 'Masaje relajante');
    DB::table('services')->where('id', $this->servicio->id)->update(['duration_minutes' => 60, 'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0, 'online_booking' => true, 'requires_deposit' => false]);
    $this->ana = $this->professional($this->co, 'Ana Torres');
    $this->beto = $this->professional($this->co, 'Beto Ríos');
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    $this->otra = $this->customer($this->co->tenant, 'Marta', 'Quispe');
    $this->dia = fn (string $hora) => $this->at($this->co->tenant, $hora);
    $this->fecha = fn () => substr(($this->dia)('10:00'), 0, 10);

    $this->sala = function (string $nombre, array $extra = []) {
        $id = (string) Str::uuid();
        DB::table('rooms')->insert($extra + [
            'id' => $id, 'tenant_id' => $this->co->tenant->id, 'branch_id' => $this->co->branch->id, 'name' => $nombre,
            'kind' => 'room', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    };

    $this->marcar = function (string ...$salas) {
        foreach ($salas as $sala) {
            DB::table('service_rooms')->insert(['tenant_id' => $this->co->tenant->id, 'service_id' => $this->servicio->id, 'room_id' => $sala]);
        }
    };

    $this->bloquear = fn (string $sala, string $desde, string $hasta, string $motivo = 'Mantenimiento') => $this->as($this->co->owner)
        ->postJson('/api/availability-blocks', [
            'room_id' => $sala, 'starts_at' => ($this->fecha)() . "T{$desde}", 'ends_at' => ($this->fecha)() . "T{$hasta}", 'reason' => $motivo,
        ])->assertCreated()->json('id');

    $this->horarios = fn ($pro) => collect($this->as($this->co->owner)->getJson('/api/appointments/availability?' . http_build_query([
        'service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'professional_id' => $pro->id, 'date' => ($this->fecha)(),
    ]))->assertOk()->json('professionals.0.slots'));
});

it('con una sala bloqueada la cita toma la otra sala libre', function () {
    $salaA = ($this->sala)('Sala de masajes A');
    $salaB = ($this->sala)('Sala de masajes B');
    ($this->marcar)($salaA, $salaB);
    ($this->bloquear)($salaA, '09:00', '12:00', 'Cambio de camilla');

    $cita = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, ($this->dia)('10:00'))->assertCreated()->json();
    expect($cita['room']['name'])->toBe('Sala de masajes B');

    $this->book($this->co, $this->otra, $this->servicio, $this->beto, ($this->dia)('10:00'))
        ->assertStatus(409)->assertJsonPath('reasons.0.code', 'ROOM_BUSY');

    $despues = $this->book($this->co, $this->otra, $this->servicio, $this->beto, ($this->dia)('12:00'))->assertCreated()->json();
    expect($despues['room']['name'])->toBe('Sala de masajes A');
});

it('bloquear un equipo deja fuera de uso la sala donde está', function () {
    $salaA = ($this->sala)('Sala de masajes A');
    $equipo = ($this->sala)('Equipo de piedras', ['kind' => 'equipment', 'parent_id' => $salaA]);
    ($this->marcar)($salaA);

    ($this->bloquear)($equipo, '09:00', '12:00', 'Piedras en reparación');

    $this->book($this->co, $this->clienta, $this->servicio, $this->ana, ($this->dia)('10:00'))
        ->assertStatus(409)->assertJsonPath('reasons.0.code', 'ROOM_BUSY');
    expect(($this->horarios)($this->ana))->not->toContain('10:00')->and(($this->horarios)($this->ana))->toContain('12:00');
});

it('los horarios libres no ofrecen la hora en que todas las salas están bloqueadas', function () {
    $salaA = ($this->sala)('Sala de masajes A');
    $salaB = ($this->sala)('Sala de masajes B');
    ($this->marcar)($salaA, $salaB);
    ($this->bloquear)($salaA, '14:00', '16:00');

    expect(($this->horarios)($this->ana))->toContain('14:00');

    ($this->bloquear)($salaB, '14:00', '15:00');

    $libres = ($this->horarios)($this->ana);
    expect($libres)->not->toContain('14:00')->and($libres)->not->toContain('14:30')->and($libres)->toContain('16:00');
});

it('no deja pasar a mano una cita a una sala bloqueada ni moverla a esa hora sin otra libre', function () {
    $salaA = ($this->sala)('Sala de masajes A');
    $salaB = ($this->sala)('Sala de masajes B');
    ($this->marcar)($salaA, $salaB);

    $cita = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, ($this->dia)('10:00'))->assertCreated()->json();
    expect($cita['room']['name'])->toBe('Sala de masajes A');

    ($this->bloquear)($salaB, '09:00', '12:00');

    $this->as($this->co->owner)->postJson("/api/appointments/{$cita['id']}/room", ['room_id' => $salaB])
        ->assertStatus(422)->assertJsonPath('errors.room_id.0', 'La sala Sala de masajes B ya está ocupada a esa hora.');

    $opciones = collect($this->as($this->co->owner)->getJson("/api/appointments/{$cita['id']}")->assertOk()->json('room_options'));
    expect($opciones->firstWhere('name', 'Sala de masajes B')['free'])->toBeFalse();

    ($this->bloquear)($salaA, '15:00', '17:00');
    ($this->bloquear)($salaB, '15:00', '17:00');

    $this->as($this->co->owner)->postJson("/api/appointments/{$cita['id']}/reschedule", ['starts_at' => ($this->dia)('15:00')])
        ->assertStatus(409);
    expect(DB::table('appointments')->where('id', $cita['id'])->value('room_id'))->toBe($salaA);
});

it('al mover una cita a la hora en que su sala está bloqueada pasa a otra libre', function () {
    $salaA = ($this->sala)('Sala de masajes A');
    $salaB = ($this->sala)('Sala de masajes B');
    ($this->marcar)($salaA, $salaB);

    $cita = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, ($this->dia)('10:00'))->assertCreated()->json('id');
    ($this->bloquear)($salaA, '15:00', '17:00');

    $this->as($this->co->owner)->postJson("/api/appointments/{$cita}/reschedule", ['starts_at' => ($this->dia)('15:00')])
        ->assertOk()->assertJsonPath('room.name', 'Sala de masajes B');
});

it('la agenda del día por sala trae cada sala con sus bloqueos y la sala de cada cita', function () {
    $salaA = ($this->sala)('Sala de masajes A');
    $salaB = ($this->sala)('Sala de masajes B');
    ($this->sala)('Sala de masajes C', ['status' => 'inactive']);
    ($this->marcar)($salaA, $salaB);
    ($this->bloquear)($salaA, '09:00', '11:00', 'Pintura');

    $cita = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, ($this->dia)('10:00'))->assertCreated()->json('id');

    $agenda = $this->as($this->co->owner)->getJson('/api/appointments/day?date=' . ($this->fecha)() . "&branch_id={$this->co->branch->id}")->assertOk();
    $salas = collect($agenda->json('rooms'))->keyBy('name');

    expect($salas->keys()->all())->toBe(['Sala de masajes A', 'Sala de masajes B', 'Sala de masajes C'])
        ->and($salas['Sala de masajes A']['blocks'][0]['reason'])->toBe('Pintura')
        ->and($salas['Sala de masajes A']['blocks'][0]['starts'])->toBe('09:00')
        ->and($salas['Sala de masajes B']['blocks'])->toBe([])
        ->and($salas['Sala de masajes C']['active'])->toBeFalse()
        ->and($salas['Sala de masajes C']['blocks'][0]['reason'])->toBe('Fuera de uso')
        ->and(collect($agenda->json('appointments'))->firstWhere('id', $cita)['room']['id'])->toBe($salaB);

    $this->as($this->ana->user)->getJson('/api/appointments/day?date=' . ($this->fecha)() . "&branch_id={$this->co->branch->id}")
        ->assertOk()->assertJsonPath('rooms', []);
});

it('editar el bloqueo de una sala mueve el horario que queda libre', function () {
    $salaA = ($this->sala)('Sala de masajes A');
    ($this->marcar)($salaA);
    $id = ($this->bloquear)($salaA, '09:00', '12:00');

    $this->book($this->co, $this->clienta, $this->servicio, $this->ana, ($this->dia)('10:00'))->assertStatus(409);

    $this->as($this->co->owner)->putJson("/api/availability-blocks/{$id}", [
        'room_id' => $salaA, 'starts_at' => ($this->fecha)() . 'T15:00', 'ends_at' => ($this->fecha)() . 'T17:00', 'reason' => 'Mantenimiento',
    ])->assertOk();

    $this->book($this->co, $this->clienta, $this->servicio, $this->ana, ($this->dia)('10:00'))->assertCreated();
    $this->book($this->co, $this->otra, $this->servicio, $this->beto, ($this->dia)('15:00'))->assertStatus(409);
});

it('el bloqueo de una sala de otra empresa no se puede crear', function () {
    $otra = $this->company(['modules_off' => []]);
    $ajena = (string) Str::uuid();
    DB::table('rooms')->insert([
        'id' => $ajena, 'tenant_id' => $otra->tenant->id, 'branch_id' => $otra->branch->id, 'name' => 'Ajena',
        'kind' => 'room', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->as($this->co->owner)->postJson('/api/availability-blocks', [
        'room_id' => $ajena, 'starts_at' => ($this->fecha)() . 'T09:00', 'ends_at' => ($this->fecha)() . 'T10:00', 'reason' => 'x',
    ])->assertNotFound();
    expect(DB::table('room_blocks')->count())->toBe(0);
});
