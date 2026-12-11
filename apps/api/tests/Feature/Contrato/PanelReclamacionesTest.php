<?php

require_once __DIR__ . '/plataforma-helpers.php';

beforeEach(function () {
    $this->co = $this->company();
    $this->reclamo = fn (array $extra = []) => $extra + [
        'name' => 'Rosa Quispe Huamán', 'document_type' => 'DNI', 'document_number' => '45678912',
        'address' => 'Av. Arequipa 1234, Lince', 'phone' => '987654321', 'email' => 'rosa.quispe@correo.test',
        'is_minor' => false, 'good_type' => 'servicio', 'good_description' => 'Corte de cabello', 'amount' => 35,
        'kind' => 'reclamo', 'detail' => 'Pagué un corte con lavado y no me hicieron el lavado.',
        'request' => 'Que me devuelvan la diferencia.', 'accepted' => true,
    ];
});

it('el libro público de la plataforma y de una empresa sigue el contrato', function () {
    $this->assertContrato($this->getJson('/api/complaints-book')->assertOk()->json(), 'reclamaciones', 'ComplaintBook');
    $this->assertContrato($this->getJson("/api/complaints-book/{$this->co->tenant->code}")->assertOk()->json(), 'reclamaciones', 'ComplaintBook');

    $this->assertContrato($this->postJson('/api/complaints-book', ($this->reclamo)())->assertCreated()->json(), 'reclamaciones', 'ComplaintCreated');
    $this->assertContrato(
        $this->postJson("/api/complaints-book/{$this->co->tenant->code}", ($this->reclamo)([
            'is_minor' => true, 'guardian_name' => 'Ana Huamán', 'guardian_document_type' => 'DNI', 'guardian_document_number' => '12345678', 'amount' => null, 'kind' => 'queja',
        ]))->assertCreated()->json(),
        'reclamaciones',
        'ComplaintCreated',
    );
});

it('la bandeja de la empresa sigue el contrato al listar, ver y responder', function () {
    $id = $this->postJson("/api/complaints-book/{$this->co->tenant->code}", ($this->reclamo)())->assertCreated()->json('complaint.id');
    $this->as($this->co->owner);

    $lista = $this->getJson('/api/complaints')->assertOk()->json();
    expect($lista['complaints'])->toHaveCount(1)->and($lista['code'])->toBe($this->co->tenant->code);
    $this->assertContrato($lista, 'reclamaciones', 'ComplaintList');
    $this->assertContrato($this->getJson("/api/complaints/{$id}")->assertOk()->json(), 'reclamaciones', 'ComplaintShow');
    $this->assertContrato($this->putJson("/api/complaints/{$id}", ['response' => 'Le devolvemos la diferencia el lunes.'])->assertOk()->json(), 'reclamaciones', 'ComplaintAnswered');
    $this->assertContrato($this->getJson('/api/complaints?tab=answered')->assertOk()->json(), 'reclamaciones', 'ComplaintList');
});

it('la bandeja de la consola sigue el contrato al listar, ver y responder', function () {
    $id = $this->postJson('/api/complaints-book', ($this->reclamo)())->assertCreated()->json('complaint.id');
    $this->as(ctAdminPlataforma());

    $this->assertContrato($this->getJson('/api/admin/complaints')->assertOk()->json(), 'reclamaciones', 'ComplaintList');
    $this->assertContrato($this->getJson("/api/admin/complaints/{$id}")->assertOk()->json(), 'reclamaciones', 'ComplaintShow');
    $this->assertContrato($this->putJson("/api/admin/complaints/{$id}", ['response' => 'Revisamos el caso y le escribimos.'])->assertOk()->json(), 'reclamaciones', 'ComplaintAnswered');
});

it('el contrato del Libro de Reclamaciones está completo y sus rutas existen', function () {
    ctRutasDelContrato('reclamaciones');
});
