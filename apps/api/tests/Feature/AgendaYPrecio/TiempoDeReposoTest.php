<?php

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->co = $this->company();
    $this->pro = $this->professional($this->co, 'Ana Torres');
    $nuevo = function (string $nombre, int $minutos, int $desde = 0, int $reposo = 0) {
        $s = $this->servicePriced($this->co->tenant, 60, $nombre);
        DB::table('services')->where('id', $s->id)->update(['duration_minutes' => $minutos, 'rest_start_minutes' => $desde, 'rest_minutes' => $reposo, 'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0]);

        return DB::table('services')->where('id', $s->id)->first();
    };
    $this->tinte = $nuevo('Tinte', 100, 30, 40);
    $this->corto = $nuevo('Corte', 30);
    $this->largo = $nuevo('Peinado', 45);
    $this->cita = fn (object $servicio, string $hora, array $extra = []) => $this->book($this->co, $this->customer($this->co->tenant), $servicio, $this->pro, $this->at($this->co->tenant, $hora), $extra);
});

it('una cita de 30 minutos entra en un reposo de 40 y una de 45 no', function () {
    $tinte = ($this->cita)($this->tinte, '10:00')->assertCreated()->json('id');
    $fila = DB::table('appointments')->where('id', $tinte)->first();

    expect(\Illuminate\Support\Carbon::parse($fila->rest_starts_at)->setTimezone('America/Lima')->format('H:i'))->toBe('10:30')
        ->and(\Illuminate\Support\Carbon::parse($fila->rest_ends_at)->setTimezone('America/Lima')->format('H:i'))->toBe('11:10');

    ($this->cita)($this->largo, '10:30')->assertStatus(409);
    ($this->cita)($this->corto, '10:20')->assertStatus(409);
    ($this->cita)($this->corto, '10:45')->assertStatus(409);
    ($this->cita)($this->corto, '10:35')->assertCreated();
});

it('los horarios libres ofrecen el reposo solo a lo que cabe', function () {
    ($this->cita)($this->tinte, '10:00')->assertCreated();
    $horas = fn (object $s) => collect($this->as($this->co->owner)->getJson('/api/appointments/availability?' . http_build_query([
        'service_id' => $s->id, 'branch_id' => $this->co->branch->id, 'professional_id' => $this->pro->id, 'date' => $this->workday($this->co->tenant)->format('Y-m-d'),
    ]))->assertOk()->json('professionals.0.slots'));

    expect($horas($this->corto))->toContain('10:30')->not->toContain('10:00')->not->toContain('11:15')
        ->and($horas($this->largo))->not->toContain('10:30');
});

it('otro servicio con reposo se puede cruzar con el primero', function () {
    ($this->cita)($this->tinte, '10:00')->assertCreated();
    ($this->cita)($this->corto, '10:30')->assertCreated();
    ($this->cita)($this->tinte, '10:30')->assertStatus(409);
});

it('al mover la cita se mueve su reposo', function () {
    $id = ($this->cita)($this->tinte, '10:00')->assertCreated()->json('id');
    $this->as($this->co->owner)->postJson("/api/appointments/{$id}/reschedule", ['starts_at' => $this->at($this->co->tenant, '15:00')])->assertOk();
    $fila = DB::table('appointments')->where('id', $id)->first();

    expect(\Illuminate\Support\Carbon::parse($fila->rest_starts_at)->setTimezone('America/Lima')->format('H:i'))->toBe('15:30');
    ($this->cita)($this->corto, '15:30')->assertCreated();
    ($this->cita)($this->corto, '10:30')->assertCreated();
});

it('la base no deja pisar la parte ocupada aunque se salte la revisión', function () {
    ($this->cita)($this->tinte, '10:00')->assertCreated();
    $id = ($this->cita)($this->corto, '15:00')->assertCreated()->json('id');
    $a = fn (string $h) => \Illuminate\Support\Carbon::parse($this->at($this->co->tenant, $h), 'America/Lima')->toIso8601String();

    DB::table('appointments')->where('id', $id)->update(['starts_at' => $a('10:35'), 'ends_at' => $a('11:05')]);
    expect(fn () => DB::table('appointments')->where('id', $id)->update(['starts_at' => $a('10:55'), 'ends_at' => $a('11:25')]))
        ->toThrow(\Illuminate\Database\QueryException::class);
});

it('el reposo libera al profesional pero la sala sigue ocupada', function () {
    $sala = (string) \Illuminate\Support\Str::uuid();
    DB::table('rooms')->insert(['id' => $sala, 'tenant_id' => $this->co->tenant->id, 'branch_id' => $this->co->branch->id, 'name' => 'Sala única', 'kind' => 'room', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

    foreach ([$this->tinte, $this->corto] as $servicio) {
        DB::table('service_rooms')->insert(['tenant_id' => $this->co->tenant->id, 'service_id' => $servicio->id, 'room_id' => $sala]);
    }

    $beto = $this->professional($this->co, 'Beto Ríos');
    ($this->cita)($this->tinte, '10:00')->assertCreated()->assertJsonPath('room.name', 'Sala única');
    ($this->cita)($this->corto, '10:35')->assertStatus(409);
    $this->book($this->co, $this->customer($this->co->tenant), $this->corto, $beto, $this->at($this->co->tenant, '10:35'))->assertStatus(409);
    DB::table('service_rooms')->where('service_id', $this->corto->id)->delete();
    ($this->cita)($this->corto, '10:35')->assertCreated();
});

it('el servicio valida el reposo con palabras', function () {
    $this->as($this->co->owner);
    $datos = fn (array $mas) => $mas + ['status_id' => $this->tinte->status_id, 'name' => 'Tinte', 'duration_minutes' => 100, 'price' => 60];

    $this->putJson("/api/services/{$this->tinte->id}", $datos(['rest_start_minutes' => 60, 'rest_minutes' => 40]))->assertUnprocessable()->assertJsonValidationErrors('rest_minutes');
    $this->putJson("/api/services/{$this->tinte->id}", $datos(['rest_start_minutes' => 0, 'rest_minutes' => 40]))->assertUnprocessable()->assertJsonValidationErrors('rest_start_minutes');
    $this->putJson("/api/services/{$this->tinte->id}", $datos(['rest_start_minutes' => 20, 'rest_minutes' => 50]))->assertOk();
    expect((int) DB::table('services')->where('id', $this->tinte->id)->value('rest_minutes'))->toBe(50);
});
