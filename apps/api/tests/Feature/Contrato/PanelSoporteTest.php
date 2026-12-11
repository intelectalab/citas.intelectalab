<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/plataforma-helpers.php';

beforeEach(function () {
    Storage::fake('local');
    $this->co = $this->company();
    $this->admin = ctAdminPlataforma();
});

it('los pedidos de ayuda de la empresa siguen el contrato al pedir, ver, escribir y resolver', function () {
    $this->as($this->co->owner);
    $this->assertContrato($this->getJson('/api/support/tickets')->assertOk()->json(), 'soporte', 'SupportTenantList');

    $creado = $this->post('/api/support/tickets', [
        'subject' => 'No puedo cobrar con Yape', 'topic' => 'sales', 'priority' => 'urgent', 'allow_access' => '1',
        'body' => 'Al cobrar una cita sale un error y no se registra el pago.',
        'attachment' => UploadedFile::fake()->image('captura.png'),
    ], ['Accept' => 'application/json'])->assertCreated()->json();
    $this->assertContrato($creado, 'soporte', 'SupportTicketCreated');
    $id = $creado['ticket']['id'];

    $lista = $this->getJson('/api/support/tickets')->assertOk()->json();
    expect($lista['tickets'])->toHaveCount(1);
    $this->assertContrato($lista, 'soporte', 'SupportTenantList');
    $this->assertContrato($this->getJson("/api/support/tickets/{$id}")->assertOk()->json(), 'soporte', 'SupportTicketShow');
    $this->assertContrato($this->postJson("/api/support/tickets/{$id}/messages", ['body' => 'Sigue igual.'])->assertOk()->json(), 'soporte', 'SupportTicketShow');
    $this->assertContrato($this->putJson("/api/support/tickets/{$id}", ['resolved' => true, 'allow_access' => false])->assertOk()->json(), 'soporte', 'SupportTicketShow');
});

it('la bandeja de la consola sigue el contrato al listar, responder, asignar y ajustar', function () {
    $this->as($this->co->owner);
    $id = $this->postJson('/api/support/tickets', ['subject' => 'Duda con la agenda', 'body' => 'No veo las citas de mañana en la agenda.'])->assertCreated()->json('ticket.id');

    $this->as($this->admin);
    $bandeja = $this->getJson('/api/admin/support')->assertOk()->json();
    expect($bandeja['tickets'])->toHaveCount(1);
    $this->assertContrato($bandeja, 'soporte', 'SupportInbox');
    $this->assertContrato($this->getJson("/api/admin/support/{$id}")->assertOk()->json(), 'soporte', 'SupportTicketShow');
    $this->assertContrato($this->postJson("/api/admin/support/{$id}/messages", ['body' => 'Ya lo revisamos.'])->assertOk()->json(), 'soporte', 'SupportTicketShow');
    $this->assertContrato($this->putJson("/api/admin/support/{$id}", ['priority' => 'high', 'status' => 'in_progress', 'assigned_to' => $this->admin->id])->assertOk()->json(), 'soporte', 'SupportTicketShow');
    $this->assertContrato($this->putJson('/api/admin/support-settings', ['consent_required' => true])->assertOk()->json(), 'soporte', 'SupportSettingsSaved');
});

it('las entradas de soporte y los referidos de la empresa siguen el contrato', function () {
    \App\Support\SupportDesk::saveSettings(['consent_required' => false]);
    $this->as($this->admin)->postJson("/api/tenants/{$this->co->tenant->id}/impersonate", ['reason' => 'Revisar la agenda'])->assertOk();

    $this->as($this->co->owner);
    $accesos = $this->getJson('/api/support/access')->assertOk()->json();
    expect($accesos['recent'])->not->toBeEmpty();
    $this->assertContrato($accesos, 'soporte', 'SupportAccess');
    $this->assertContrato($this->getJson('/api/support/referral')->assertOk()->json(), 'soporte', 'SupportReferral');

    $this->as($this->admin)->putJson('/api/admin/referrals', ['enabled' => true, 'kind' => 'days', 'days' => 30, 'percent' => 50])->assertOk();
    $this->as($this->co->owner);
    $referidos = $this->getJson('/api/support/referral')->assertOk()->json();
    expect($referidos['code'])->not->toBeNull();
    $this->assertContrato($referidos, 'soporte', 'SupportReferral');
});

it('el contrato de soporte está completo y sus rutas existen', function () {
    ctRutasDelContrato('soporte');
});
