<?php

require_once __DIR__ . '/plataforma-helpers.php';

beforeEach(function () {
    $this->co = $this->company();
    $this->as(ctAdminPlataforma());
});

it('los artículos de ayuda siguen el contrato en la consola y en la Autoayuda', function () {
    $antes = $this->getJson('/api/admin/help-articles')->assertOk()->json();
    $this->assertContrato($antes, 'ayuda', 'HelpArticleList');

    $articulo = $this->postJson('/api/admin/help-articles', [
        'title' => 'Cómo cobrar una cita', 'category' => 'Caja', 'summary' => 'Paso a paso.', 'body' => '<p>Abre la cita y pulsa Cobrar.</p>',
        'link' => '/cash', 'replaces_topic' => '/cash', 'roles' => ['owner', 'cashier'],
    ])->assertCreated()->json();
    $this->assertContrato($articulo, 'ayuda', 'HelpArticleAdmin');
    $this->assertContrato($this->postJson('/api/admin/help-articles', ['title' => 'Primeros pasos', 'category' => 'Inicio', 'body' => '<p>Bienvenida.</p>', 'permission' => 'agenda.view'])->assertCreated()->json(), 'ayuda', 'HelpArticleAdmin');
    $this->assertContrato($this->putJson("/api/admin/help-articles/{$articulo['id']}", ['is_active' => false])->assertOk()->json(), 'ayuda', 'HelpArticleAdmin');
    $this->assertContrato($this->putJson("/api/admin/help-articles/{$articulo['id']}", ['is_active' => true, 'title' => 'Cómo cobrar'])->assertOk()->json(), 'ayuda', 'HelpArticleAdmin');

    $lista = $this->getJson('/api/admin/help-articles')->assertOk()->json();
    expect($lista['items'])->toHaveCount(count($antes['items']) + 2);
    $this->assertContrato($lista, 'ayuda', 'HelpArticleList');

    $this->as($this->co->owner);
    $publicados = $this->getJson('/api/help/articles')->assertOk()->json();
    expect(collect($publicados['items'])->pluck('title'))->toContain('Cómo cobrar', 'Primeros pasos')->and($publicados['hidden'])->toContain('/cash');
    $this->assertContrato($publicados, 'ayuda', 'HelpArticlesPublished');
});

it('el contrato de autoayuda está completo y sus rutas existen', function () {
    ctRutasDelContrato('ayuda');
});
