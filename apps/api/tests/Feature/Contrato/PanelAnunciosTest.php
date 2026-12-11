<?php

require_once __DIR__ . '/plataforma-helpers.php';

beforeEach(function () {
    $this->co = $this->company();
    $this->as(ctAdminPlataforma());
});

it('los anuncios de la consola siguen el contrato al listar, publicar, cambiar y ocultar', function () {
    $this->assertContrato($this->getJson('/api/admin/announcements')->assertOk()->json(), 'anuncios', 'AnnouncementList');

    $anuncio = $this->postJson('/api/admin/announcements', [
        'title' => 'Mantenimiento del domingo', 'body' => 'El domingo en la madrugada el sistema estará en pausa.',
        'kind' => 'maintenance', 'audience' => 'all', 'starts_on' => now('America/Lima')->toDateString(),
        'link_url' => '/news', 'link_label' => 'Ver más',
    ])->assertCreated()->json();
    $this->assertContrato($anuncio, 'anuncios', 'Announcement');

    $planId = \Illuminate\Support\Facades\DB::table('saas_plans')->value('id');
    $this->assertContrato($this->putJson("/api/admin/announcements/{$anuncio['id']}", [
        'title' => 'Mantenimiento del domingo', 'body' => 'Cambió la hora.', 'kind' => 'important', 'audience' => 'plans', 'plan_ids' => [$planId],
        'starts_on' => now('America/Lima')->toDateString(), 'ends_on' => now('America/Lima')->addDays(3)->toDateString(),
    ])->assertOk()->json(), 'anuncios', 'Announcement');

    $lista = $this->getJson('/api/admin/announcements')->assertOk()->json();
    expect($lista['items'])->toHaveCount(1);
    $this->assertContrato($lista, 'anuncios', 'AnnouncementList');

    $this->as($this->co->owner);
    $this->assertContrato($this->postJson("/api/announcements/{$anuncio['id']}/dismiss")->assertOk()->json(), 'anuncios', 'AnnouncementDismissed');
});

it('el contrato de anuncios está completo y sus rutas existen', function () {
    ctRutasDelContrato('anuncios');
});
