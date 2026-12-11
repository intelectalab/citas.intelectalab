<?php

use App\Models\BusinessType;

require_once __DIR__ . '/plataforma-helpers.php';

beforeEach(function () {
    $this->co = $this->company();
    $this->salon = BusinessType::where('slug', 'salon')->value('id');
    $this->as(ctAdminPlataforma());
});

it('la lista pública y la de la consola siguen el contrato', function () {
    $publica = $this->getJson('/api/business-types')->assertOk()->json();
    expect($publica)->not->toBeEmpty();
    foreach ($publica as $rubro) {
        $this->assertContrato($rubro, 'rubros', 'BusinessTypeBase');
    }

    foreach ($this->getJson('/api/admin/business-types')->assertOk()->json() as $rubro) {
        $this->assertContrato($rubro, 'rubros', 'BusinessType');
    }

    $detalle = $this->getJson("/api/admin/business-types/{$this->salon}")->assertOk()->json();
    expect($detalle['has_factory'])->toBeTrue()->and($detalle['tenants_count'])->toBeGreaterThan(0);
    $this->assertContrato($detalle, 'rubros', 'BusinessType');
    $this->assertContrato($this->getJson('/api/admin/business-type-rules')->assertOk()->json(), 'rubros', 'RuleCatalogResponse');
});

it('crear, cambiar, aplicar, ver versiones, restaurar y volver a fábrica siguen el contrato', function () {
    $nuevo = $this->postJson('/api/admin/business-types', [
        'name' => 'Estudio de tatuajes', 'short_name' => 'Tatuajes', 'color' => '#334455',
        'vocabulary' => ['customer' => 'Cliente'], 'modules_off' => [], 'default_rules' => ['booking.deposit_percent' => 20],
        'dependents' => ['enabled' => false],
        'template' => ['categories' => [['name' => 'Tatuajes', 'services' => [['name' => 'Tatuaje pequeño', 'code' => 'TAT-1', 'duration_minutes' => 60, 'price' => 150]]]], 'record_template' => null],
    ])->assertCreated()->json();
    $this->assertContrato($nuevo, 'rubros', 'BusinessTypeSaved');

    $this->assertContrato($this->putJson("/api/admin/business-types/{$nuevo['id']}", [
        'name' => 'Estudio de tatuajes', 'short_name' => 'Tatuajes',
        'template' => ['categories' => [['name' => 'Tatuajes', 'services' => [['name' => 'Tatuaje mediano', 'code' => 'TAT-2', 'duration_minutes' => 90, 'price' => 250]]]], 'record_template' => null],
    ])->assertOk()->json(), 'rubros', 'BusinessTypeSaved');

    $versiones = $this->getJson("/api/admin/business-types/{$nuevo['id']}/versions")->assertOk()->json();
    expect($versiones['versions'])->not->toBeEmpty();
    $this->assertContrato($versiones, 'rubros', 'TemplateVersionList');
    $primera = end($versiones['versions'])['number'];
    $this->assertContrato($this->getJson("/api/admin/business-types/{$nuevo['id']}/versions/{$primera}")->assertOk()->json(), 'rubros', 'TemplateVersionDetail');
    $this->assertContrato($this->postJson("/api/admin/business-types/{$nuevo['id']}/versions/{$primera}/restore")->assertOk()->json(), 'rubros', 'BusinessTypeSaved');
    $this->assertContrato($this->deleteJson("/api/admin/business-types/{$nuevo['id']}")->assertOk()->json(), 'rubros', 'Message');

    $this->putJson("/api/admin/business-types/{$this->salon}", ['name' => 'Salón de belleza', 'short_name' => 'Salón', 'vocabulary' => ['customer' => 'Clienta']])->assertOk();
    $empresas = $this->getJson("/api/admin/business-types/{$this->salon}/tenants")->assertOk()->json();
    expect($empresas)->not->toBeEmpty();
    foreach ($empresas as $empresa) {
        $this->assertContrato($empresa, 'rubros', 'TypeTenant');
    }
    $this->assertContrato($this->postJson("/api/admin/business-types/{$this->salon}/apply", ['tenant_ids' => [$this->co->tenant->id]])->assertOk()->json(), 'rubros', 'BusinessTypeApplied');
    $this->assertContrato($this->postJson("/api/admin/business-types/{$this->salon}/reset")->assertOk()->json(), 'rubros', 'BusinessTypeReset');
});

it('el contrato de rubros está completo y sus rutas existen', function () {
    ctRutasDelContrato('rubros');
});
