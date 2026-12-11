<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    $this->co = $this->company(['business' => 'medical']);
    $this->servicio = $this->servicePriced($this->co->tenant, 120, 'Consulta');
    $this->doctora = $this->professional($this->co, 'Elena Ruiz');
    $this->paciente = $this->customer($this->co->tenant, 'Mario', 'Salas');

    $this->plantilla = $this->as($this->co->owner)->postJson('/api/record-templates', [
        'name' => 'Consulta contrato', 'description' => 'Para la prueba', 'consent_text' => 'Acepto el tratamiento.', 'require_consent' => false,
        'fields' => [
            ['key' => 'motivo', 'label' => 'Motivo', 'type' => 'textarea'],
            ['key' => 'dolor', 'label' => 'Dolor', 'type' => 'scale'],
            ['key' => 'sintomas', 'label' => 'Síntomas', 'type' => 'multiselect', 'options' => ['Fiebre', 'Tos']],
            ['key' => 'alergia', 'label' => 'Alergia', 'type' => 'boolean'],
            ['key' => 'control', 'label' => 'Próximo control', 'type' => 'next_control', 'days' => 30],
        ],
        'service_ids' => [$this->servicio->id],
    ])->assertCreated()->json();

    $this->cita = $this->book($this->co, $this->paciente, $this->servicio, $this->doctora, $this->at($this->co->tenant, '09:00'))->assertCreated()->json('id');
    $this->datos = ['motivo' => 'Dolor de cabeza', 'dolor' => 6, 'sintomas' => ['Fiebre'], 'alergia' => true];
});

it('las plantillas de ficha siguen el contrato al crear, listar, cambiar y eliminar', function () {
    $this->assertContrato($this->plantilla, 'fichas', 'RecordTemplate');

    $lista = $this->getJson('/api/record-templates')->assertOk()->json();
    expect($lista['templates'])->not->toBeEmpty()->and($lista['services'])->not->toBeEmpty();
    $this->assertContrato($lista, 'fichas', 'RecordTemplatesData');

    $cambio = $this->putJson("/api/record-templates/{$this->plantilla['id']}", ['name' => 'Consulta cambiada', 'fields' => $this->plantilla['fields'], 'service_ids' => []])->assertOk()->json();
    $this->assertContrato($cambio, 'fichas', 'RecordTemplate');

    $this->assertContrato($this->getJson('/api/record-sheet-templates')->assertOk()->json(), 'fichas', 'RecordSheetTemplates');
    $this->assertContrato($this->deleteJson("/api/record-templates/{$this->plantilla['id']}")->assertOk()->json(), 'fichas', 'RecordMessage');
});

it('la ficha de una cita sigue el contrato antes y después de guardarla y firmarla', function () {
    $this->as($this->doctora->user);
    $vacia = $this->getJson("/api/appointments/{$this->cita}/record")->assertOk()->json();
    expect($vacia['record'])->toBeNull()->and($vacia['template'])->not->toBeNull();
    $this->assertContrato($vacia, 'fichas', 'AppointmentRecord');

    $borrador = $this->putJson("/api/appointments/{$this->cita}/record", ['data' => $this->datos])->assertOk()->json();
    $this->assertContrato($borrador, 'fichas', 'CareRecord');

    $conArchivo = $this->post("/api/care-records/{$borrador['id']}/files", ['file' => UploadedFile::fake()->create('resultado.pdf', 100, 'application/pdf')], ['Accept' => 'application/json'])->assertCreated()->json();
    expect($conArchivo['files'])->toHaveCount(1);
    $this->assertContrato($conArchivo, 'fichas', 'CareRecord');
    $archivo = $conArchivo['files'][0]['id'];
    $this->assertContrato($this->getJson("/api/care-records/{$borrador['id']}/files/{$archivo}/link")->assertOk()->json(), 'fichas', 'RecordFileLink');
    $this->assertContrato($this->deleteJson("/api/care-records/{$borrador['id']}/files/{$archivo}")->assertOk()->json(), 'fichas', 'CareRecord');

    $this->as($this->co->owner)->putJson("/api/record-templates/{$this->plantilla['id']}", ['name' => 'Consulta contrato', 'fields' => [...$this->plantilla['fields'], ['key' => 'peso', 'label' => 'Peso', 'type' => 'number']], 'service_ids' => [$this->servicio->id]])->assertOk();
    $this->as($this->doctora->user);
    $conCambio = $this->getJson("/api/appointments/{$this->cita}/record")->assertOk()->json();
    expect($conCambio['template_update'])->not->toBeNull();
    $this->assertContrato($conCambio, 'fichas', 'AppointmentRecord');
    $this->assertContrato($this->postJson("/api/appointments/{$this->cita}/record/refresh-template", ['data' => $this->datos])->assertOk()->json(), 'fichas', 'AppointmentRecord');

    $firmada = $this->putJson("/api/appointments/{$this->cita}/record", ['data' => $this->datos, 'sign' => true])->assertOk()->json();
    expect($firmada['status'])->toBe('signed');
    $this->assertContrato($firmada, 'fichas', 'CareRecord');

    $this->assertContrato($this->postJson("/api/care-records/{$firmada['id']}/addenda", ['note' => 'Refiere mejoría'])->assertOk()->json(), 'fichas', 'CareRecord');

    $this->as($this->co->owner);
    $detalle = $this->getJson("/api/care-records/{$firmada['id']}")->assertOk()->json();
    expect($detalle['reads'] ?? null)->not->toBeNull();
    $this->assertContrato($detalle, 'fichas', 'CareRecord');

    $lista = $this->getJson('/api/care-records')->assertOk()->json();
    expect($lista)->toHaveCount(1);
    foreach ($lista as $fila) {
        $this->assertContrato($fila, 'fichas', 'CareRecord');
    }
});

it('una ficha privada leída por emergencia sigue el contrato', function () {
    $id = $this->as($this->doctora->user)->putJson("/api/appointments/{$this->cita}/record", ['data' => $this->datos])->assertOk()->json('id');
    DB::table('care_records')->where('id', $id)->update(['is_private' => true]);

    $oculta = $this->as($this->co->owner)->getJson("/api/care-records/{$id}")->assertOk()->json();
    expect($oculta['hidden'])->toBeTrue();
    $this->assertContrato($oculta, 'fichas', 'CareRecord');

    $this->assertContrato($this->postJson("/api/care-records/{$id}/emergency-access", ['reason' => 'El paciente llegó descompensado'])->assertOk()->json(), 'fichas', 'CareRecord');
});

it('la ficha suelta sigue el contrato al abrirla, verla y firmarla', function () {
    $creada = $this->postJson('/api/record-sheets', ['customer_id' => $this->paciente->id, 'record_template_id' => $this->plantilla['id']])->assertCreated()->json();
    $this->assertContrato($creada, 'fichas', 'RecordSheetCreated');

    $this->assertContrato($this->getJson("/api/record-sheets/{$creada['id']}")->assertOk()->json(), 'fichas', 'AppointmentRecord');
    $this->assertContrato($this->putJson("/api/record-sheets/{$creada['id']}", ['data' => $this->datos, 'sign' => true])->assertOk()->json(), 'fichas', 'CareRecord');
});

it('el contrato de fichas está completo y sus rutas existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/fichas.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});
