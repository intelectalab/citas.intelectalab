<?php

use App\Models\BusinessType;

require_once __DIR__ . '/../Contrato/plataforma-helpers.php';

beforeEach(function () {
    $this->co = $this->company();
    $this->rubro = BusinessType::where('slug', 'salon')->firstOrFail();
    $this->as(ctAdminPlataforma());

    $this->cambios = function (array $antes, array $ahora) {
        $this->rubro->update($ahora);
        $perfil = array_merge(\App\Models\Tenant::profileFromType($this->rubro->refresh()), $antes);
        $this->co->tenant->forceFill(['business_profile' => $perfil])->save();
        $empresa = collect($this->getJson("/api/admin/business-types/{$this->rubro->id}/tenants")->assertOk()->json())->firstWhere('id', $this->co->tenant->id);
        $this->assertContrato($empresa, 'rubros', 'TypeTenant');

        return collect($empresa['changes'])->keyBy('key');
    };
    $this->sinAplicar = fn () => $this->getJson("/api/admin/business-types/{$this->rubro->id}")->assertOk()->json('outdated_tenants_count');
});

it('dice qué regla cambia, con el valor de hoy y el nuevo', function () {
    $cambios = ($this->cambios)(
        ['default_rules' => ['cancel.window_hours' => 12]],
        ['default_rules' => ['cancel.window_hours' => 24, 'confirm.on_miss' => 'release']],
    );

    expect($cambios['cancel.window_hours'])->toMatchArray(['part' => 'default_rules', 'before' => '12', 'after' => '24', 'effect' => 'changes'])
        ->and($cambios['cancel.window_hours']['label'])->toContain('Cancelación sin penalidad')
        ->and($cambios['confirm.on_miss'])->toMatchArray(['before' => 'Solo avisar', 'after' => 'Liberar de inmediato', 'effect' => 'changes']);
});

it('no cuenta a la empresa si el rubro trae lo mismo que ya usa', function () {
    $cambios = ($this->cambios)(
        ['default_rules' => []],
        ['default_rules' => ['noshow.fee_percent' => 0, 'dependents.enabled' => false]],
    );

    expect($cambios)->toBeEmpty()->and(($this->sinAplicar)())->toBe(0);
    $this->postJson("/api/admin/business-types/{$this->rubro->id}/apply", ['tenant_ids' => [$this->co->tenant->id]])->assertOk()->assertJsonPath('applied', 0);
});

it('muestra también lo que queda igual cuando hay un cambio de verdad', function () {
    $cambios = ($this->cambios)(
        ['default_rules' => []],
        ['default_rules' => ['noshow.fee_percent' => 0, 'dependents.enabled' => false, 'cancel.window_hours' => 2]],
    );

    expect($cambios)->toHaveCount(3)
        ->and($cambios['noshow.fee_percent'])->toMatchArray(['before' => '0', 'after' => '0', 'effect' => 'none'])
        ->and($cambios['dependents.enabled']['effect'])->toBe('none')
        ->and($cambios['cancel.window_hours']['effect'])->toBe('changes')
        ->and(($this->sinAplicar)())->toBe(1);
});

it('distingue lo que la empresa eligió por su cuenta', function () {
    $this->setRules($this->co->tenant, ['cancel.window_hours' => 6]);
    $cambios = ($this->cambios)(
        ['default_rules' => ['cancel.window_hours' => 12]],
        ['default_rules' => ['cancel.window_hours' => 24, 'confirm.on_miss' => 'release']],
    );

    expect($cambios['cancel.window_hours'])->toMatchArray(['before' => '6', 'after' => '24', 'effect' => 'own']);
    $this->postJson("/api/admin/business-types/{$this->rubro->id}/apply", ['tenant_ids' => [$this->co->tenant->id]])->assertOk();
    expect($this->co->tenant->fresh()->rules()['cancel.window_hours'])->toBe(6);
});

it('no cuenta a la empresa si ya eligió su propio valor en todo lo que cambió', function () {
    $this->setRules($this->co->tenant, ['cancel.window_hours' => 6]);

    expect(($this->cambios)(['default_rules' => ['cancel.window_hours' => 12]], ['default_rules' => ['cancel.window_hours' => 24]]))->toBeEmpty()
        ->and(($this->sinAplicar)())->toBe(0);
});

it('detalla los nombres y los dependientes, y al aplicar ya no queda nada', function () {
    $cambios = ($this->cambios)(
        ['vocabulary' => [], 'dependents' => []],
        ['vocabulary' => ['client' => 'Paciente'], 'dependents' => ['enabled' => true, 'kind' => 'pet', 'required' => false]],
    );

    expect($cambios['client'])->toMatchArray(['before' => 'Cliente', 'after' => 'Paciente', 'effect' => 'changes'])
        ->and($cambios['enabled'])->toMatchArray(['before' => 'No', 'after' => 'Sí'])
        ->and($cambios['kind'])->toMatchArray(['before' => 'Sin definir', 'after' => 'Mascotas']);

    $this->postJson("/api/admin/business-types/{$this->rubro->id}/apply", ['tenant_ids' => [$this->co->tenant->id]])->assertOk();
    $empresa = collect($this->getJson("/api/admin/business-types/{$this->rubro->id}/tenants")->json())->firstWhere('id', $this->co->tenant->id);
    expect($empresa['changes'])->toBe([])->and($empresa['outdated'])->toBe([]);
});
