<?php

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->co = $this->company();
    $this->ana = $this->professional($this->co, 'Ana Torres', 10);
    $this->as($this->co->owner);
});

it('crear, ver, cambiar y listar profesionales siguen el contrato', function () {
    $tipo = DB::table('type_documents')->value('id') ?? tap((string) \Illuminate\Support\Str::uuid(), fn ($id) => DB::table('type_documents')->insert(['id' => $id, 'name' => 'L.E / DNI', 'length' => 8, 'minimum' => 8, 'status' => 1]));
    $creado = $this->postJson('/api/professionals', [
        'display_name' => 'Bruno Díaz', 'first_name' => 'Bruno', 'last_name' => 'Díaz',
        'email' => 'bruno.' . \Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(6)) . '@equipo.test',
        'type_document_id' => $tipo,'document_number' => '44556677',
    ])->assertCreated()->json();
    $this->assertContrato($creado, 'profesionales', 'CreatedProfessional');

    $id = $creado['professional']['id'];
    $this->assertContrato($this->getJson("/api/professionals/{$id}")->assertOk()->json(), 'profesionales', 'ProfessionalDetail');
    $this->assertContrato($this->putJson("/api/professionals/{$id}", ['display_name' => 'Bruno D.', 'phone' => '987654321'])->assertOk()->json(), 'profesionales', 'UpdatedProfessional');

    $lista = $this->getJson('/api/professionals')->assertOk()->json();
    expect(count($lista))->toBeGreaterThanOrEqual(2);
    foreach ($lista as $fila) {
        $this->assertContrato($fila, 'profesionales', 'Professional');
    }
    expect(collect($lista)->firstWhere('id', $id)['type_document']['name'])->toBeString();
});

it('el horario, guardarlo y los horarios del equipo siguen el contrato', function () {
    $this->assertContrato($this->getJson("/api/professionals/{$this->ana->id}/schedule")->assertOk()->json(), 'profesionales', 'ProfessionalScheduleData');

    $guardado = $this->putJson("/api/professionals/{$this->ana->id}/schedule", [
        'branch_id' => $this->co->branch->id,
        'ranges' => [['weekday' => 1, 'starts' => '09:00', 'ends' => '13:00'], ['weekday' => 2, 'starts' => '09:00', 'ends' => '18:00']],
    ])->assertOk()->json();
    $this->assertContrato($guardado, 'profesionales', 'SavedProfessionalSchedule');

    $equipo = $this->getJson('/api/schedules')->assertOk()->json();
    expect($equipo['branches'][0]['professionals'])->not->toBeEmpty();
    $this->assertContrato($equipo, 'profesionales', 'TeamSchedules');
});

it('el resumen del equipo, el rendimiento y las comisiones siguen el contrato', function () {
    $resumen = $this->getJson('/api/team-overview')->assertOk()->json();
    expect($resumen)->toHaveKey($this->ana->id);
    $this->assertContrato($resumen, 'profesionales', 'TeamOverview');

    $this->assertContrato($this->getJson("/api/professionals/{$this->ana->id}/performance")->assertOk()->json(), 'profesionales', 'ProfessionalPerformance');
    $this->assertContrato($this->getJson("/api/professionals/{$this->ana->id}/commissions")->assertOk()->json(), 'profesionales', 'ProfessionalCommissions');
});

it('registrar y listar ausencias siguen el contrato', function () {
    $dia = $this->workday($this->co->tenant, 10)->format('Y-m-d');
    $ausencia = $this->postJson('/api/availability-blocks', [
        'professional_id' => $this->ana->id, 'kind' => 'vacation', 'reason' => 'Vacaciones de verano',
        'starts_at' => "{$dia}T08:00", 'ends_at' => "{$dia}T20:00",
    ])->assertCreated()->json();
    $this->assertContrato($ausencia, 'profesionales', 'ProfessionalBlock');

    $lista = $this->getJson("/api/availability-blocks?professional_id={$this->ana->id}")->assertOk()->json();
    expect($lista)->toHaveCount(1);
    $this->assertContrato($lista[0], 'profesionales', 'ProfessionalBlock');
});

it('el contrato de profesionales está completo y sus rutas existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/profesionales.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});

it('cambiar solo el nombre o el celular no borra el documento ni la colegiatura', function () {
    $tipo = DB::table('type_documents')->value('id') ?? tap((string) \Illuminate\Support\Str::uuid(), fn ($id) => DB::table('type_documents')->insert(['id' => $id, 'name' => 'L.E / DNI', 'length' => 8, 'minimum' => 8, 'status' => 1]));
    DB::table('professionals')->where('id', $this->ana->id)->update(['type_document_id' => $tipo, 'document_number' => '44556677', 'license_number' => 'COP-123']);

    $guardado = $this->putJson("/api/professionals/{$this->ana->id}", ['display_name' => 'Ana T.', 'phone' => '987654321'])->assertOk()->json();

    expect($guardado['type_document_id'])->toBe($tipo)
        ->and($guardado['document_number'])->toBe('44556677')
        ->and($guardado['license_number'])->toBe('COP-123')
        ->and($guardado['phone'])->toBe('987654321')
        ->and($guardado['type_document']['name'])->toBe(DB::table('type_documents')->where('id', $tipo)->value('name'));
});
