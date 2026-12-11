<?php

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->ana = $this->professional($this->co, 'Ana Torres');
    $this->as($this->co->owner);
});

it('la lista, el detalle, crear, cambiar y el horario de una sede siguen el contrato', function () {
    $creada = $this->postJson('/api/branches', ['name' => 'Sede Miraflores', 'address' => 'Av. Larco 123', 'district' => 'Miraflores'])->assertCreated()->json();
    $this->assertContrato($creada, 'sedes', 'Branch');
    $this->assertContrato($this->putJson("/api/branches/{$creada['id']}", ['name' => 'Sede Larco', 'phone' => '987654321'])->assertOk()->json(), 'sedes', 'Branch');

    $todos = collect(range(1, 6))->map(fn (int $dia) => ['weekday' => $dia, 'opens' => '09:00', 'closes' => '18:00'])->all();
    $horario = $this->putJson("/api/branches/{$this->co->branch->id}/hours", ['ranges' => $todos])->assertOk()->json();
    $this->assertContrato($horario, 'sedes', 'HoursSaved');

    $lista = $this->getJson('/api/branches')->assertOk()->json();
    expect($lista['branches'])->toHaveCount(2);
    $this->assertContrato($lista, 'sedes', 'BranchList');

    $detalle = $this->getJson("/api/branches/{$this->co->branch->id}")->assertOk()->json();
    expect($detalle['hours']['1'][0]['opens'])->toBe('09:00');
    $this->assertContrato($detalle, 'sedes', 'BranchDetailData');

    $this->assertContrato($this->postJson("/api/branches/{$creada['id']}/status", ['status' => 'inactive'])->assertOk()->json(), 'sedes', 'Branch');
});

it('el horario de la sede llega como objeto por día aunque abra toda la semana', function () {
    $todos = collect(range(0, 6))->map(fn (int $dia) => ['weekday' => $dia, 'opens' => '09:00', 'closes' => '18:00'])->all();
    $respuesta = $this->putJson("/api/branches/{$this->co->branch->id}/hours", ['ranges' => $todos])->assertOk();

    expect($respuesta->getContent())->toContain('"hours":{"0":')
        ->and($this->getJson("/api/branches/{$this->co->branch->id}")->assertOk()->getContent())->toContain('"hours":{"0":');
});

it('salas y equipos siguen el contrato al listar, crear, cambiar, poner en mantenimiento y eliminar', function () {
    $sala = $this->postJson("/api/branches/{$this->co->branch->id}/rooms", ['name' => 'Cabina 1', 'kind' => 'room'])->assertCreated()->json();
    $this->assertContrato($sala, 'sedes', 'RoomSaved');
    $equipo = $this->postJson("/api/branches/{$this->co->branch->id}/rooms", ['name' => 'Láser', 'kind' => 'equipment', 'parent_id' => $sala['id']])->assertCreated()->json();
    $this->assertContrato($this->putJson("/api/rooms/{$equipo['id']}", ['name' => 'Láser diodo', 'kind' => 'equipment', 'parent_id' => $sala['id']])->assertOk()->json(), 'sedes', 'RoomSaved');
    $this->assertContrato($this->postJson("/api/rooms/{$equipo['id']}/maintenance", ['action' => 'start', 'reason' => 'Calibración'])->assertOk()->json(), 'sedes', 'RoomSaved');

    $lista = $this->getJson('/api/rooms')->assertOk()->json();
    expect($lista['rooms'])->toHaveCount(2);
    $this->assertContrato($lista, 'sedes', 'RoomList');
    $this->assertContrato($this->getJson("/api/branches/{$this->co->branch->id}")->assertOk()->json(), 'sedes', 'BranchDetailData');

    $this->assertContrato($this->deleteJson("/api/rooms/{$equipo['id']}")->assertOk()->json(), 'sedes', 'RoomDeleted');
});

it('bloqueos de profesional, de sede y de sala siguen el contrato', function () {
    $servicio = $this->servicePriced($this->co->tenant, 50, 'Corte');
    $cliente = $this->customer($this->co->tenant);
    $inicio = $this->at($this->co->tenant, '10:00');
    $this->book($this->co, $cliente, $servicio, $this->ana, $inicio)->assertCreated();
    $dia = substr($inicio, 0, 10);

    $this->assertContrato($this->getJson('/api/availability-blocks/options')->assertOk()->json(), 'sedes', 'BlockOptions');

    $afectadas = $this->getJson('/api/availability-blocks/affected?' . http_build_query(['professional_id' => $this->ana->id, 'starts_at' => "{$dia}T08:00", 'ends_at' => "{$dia}T18:00"]))->assertOk()->json();
    expect($afectadas)->toHaveCount(1);
    foreach ($afectadas as $cita) {
        $this->assertContrato($cita, 'sedes', 'AffectedAppointment');
    }

    $bloqueo = $this->postJson('/api/availability-blocks', ['professional_id' => $this->ana->id, 'kind' => 'leave', 'starts_at' => "{$dia}T08:00", 'ends_at' => "{$dia}T18:00", 'reason' => 'Trámite'])->assertCreated()->json();
    $this->assertContrato($bloqueo, 'sedes', 'Block');
    $this->assertContrato($this->postJson('/api/availability-blocks', ['branch_id' => $this->co->branch->id, 'kind' => 'closure', 'starts_at' => "{$dia}T19:00", 'ends_at' => "{$dia}T20:00", 'reason' => 'Inventario'])->assertCreated()->json(), 'sedes', 'Block');

    $sala = $this->postJson("/api/branches/{$this->co->branch->id}/rooms", ['name' => 'Cabina 2'])->assertCreated()->json('id');
    $deSala = $this->postJson('/api/availability-blocks', ['room_id' => $sala, 'starts_at' => "{$dia}T09:00", 'ends_at' => "{$dia}T12:00", 'reason' => 'Pintura'])->assertCreated()->json();
    $this->assertContrato($deSala, 'sedes', 'Block');
    $this->assertContrato($this->getJson("/api/availability-blocks/{$deSala['id']}")->assertOk()->json(), 'sedes', 'Block');

    $detalle = $this->getJson("/api/availability-blocks/{$bloqueo['id']}")->assertOk()->json();
    expect($detalle['affected'])->toHaveCount(1);
    $this->assertContrato($detalle, 'sedes', 'Block');
    $this->assertContrato($this->putJson("/api/availability-blocks/{$bloqueo['id']}", ['professional_id' => $this->ana->id, 'kind' => 'vacation', 'starts_at' => "{$dia}T08:00", 'ends_at' => "{$dia}T17:00", 'reason' => 'Vacaciones'])->assertOk()->json(), 'sedes', 'Block');

    foreach (['current', 'past'] as $periodo) {
        foreach ($this->getJson("/api/availability-blocks?period={$periodo}")->assertOk()->json() as $fila) {
            $this->assertContrato($fila, 'sedes', 'Block');
        }
    }
    expect($this->getJson('/api/availability-blocks')->assertOk()->json())->not->toBeEmpty();

    $this->assertContrato($this->deleteJson("/api/availability-blocks/{$bloqueo['id']}")->assertOk()->json(), 'sedes', 'Message');
});

it('feriados siguen el contrato al listar, crear, cambiar, cargar los nacionales y eliminar', function () {
    $anio = (int) now()->addYear()->format('Y');
    $feriado = $this->postJson('/api/holidays', ['name' => 'Aniversario', 'date' => "{$anio}-03-15", 'closed' => true])->assertCreated()->json();
    $this->assertContrato($feriado, 'sedes', 'Holiday');
    $this->assertContrato($this->putJson("/api/holidays/{$feriado['id']}", ['name' => 'Aniversario de la empresa', 'date' => "{$anio}-03-16", 'branch_id' => $this->co->branch->id])->assertOk()->json(), 'sedes', 'Holiday');
    $this->assertContrato($this->getJson("/api/holidays/{$feriado['id']}")->assertOk()->json(), 'sedes', 'Holiday');

    $this->assertContrato($this->postJson('/api/holidays/national', ['year' => $anio])->assertOk()->json(), 'sedes', 'NationalHolidaysLoaded');

    $lista = $this->getJson("/api/holidays?year={$anio}")->assertOk()->json();
    expect($lista['holidays'])->not->toBeEmpty();
    $this->assertContrato($lista, 'sedes', 'HolidayList');
    $this->assertContrato($this->getJson('/api/holidays')->assertOk()->json(), 'sedes', 'HolidayList');

    $this->assertContrato($this->deleteJson("/api/holidays/{$feriado['id']}")->assertOk()->json(), 'sedes', 'Message');
    expect(DB::table('holidays')->where('id', $feriado['id'])->exists())->toBeFalse();
});

it('el contrato de sedes está completo y sus rutas existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/sedes.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});
