<?php

require_once __DIR__ . '/plataforma-helpers.php';

beforeEach(function () {
    $this->co = $this->company(['plan' => self::PLAN_ESENCIAL]);
    $this->as(ctAdminPlataforma());
});

it('los planes de la consola y del catálogo público siguen el contrato', function () {
    foreach ($this->getJson('/api/plans')->assertOk()->json() as $plan) {
        $this->assertContrato($plan, 'planes', 'SaaSPlan');
    }

    $lista = $this->getJson('/api/saas-plans')->assertOk()->json();
    expect($lista['data'])->not->toBeEmpty();
    $this->assertContrato($lista, 'planes', 'SaaSPlanList');

    $detalle = $this->getJson('/api/saas-plans/' . self::PLAN_ESENCIAL)->assertOk()->json();
    expect($detalle['tenants'])->not->toBeEmpty();
    $this->assertContrato($detalle, 'planes', 'PlanDetailData');
});

it('crear, cambiar y eliminar un plan siguen el contrato', function () {
    $creado = $this->postJson('/api/saas-plans', [
        'name' => 'Plan de prueba', 'price_monthly' => 99, 'price_yearly' => 990, 'currency' => 'PEN', 'status' => 'active',
        'trial_config' => ['has_trial' => true, 'trial_days' => 7], 'modules' => ['agenda' => ['booking']],
        'limits' => ['users' => 3, 'branches' => 1], 'presentation_order' => 9, 'is_public_catalog' => false,
    ])->assertCreated()->json();
    $this->assertContrato($creado, 'planes', 'SaaSPlanSaved');

    $id = $creado['data']['id'];
    $this->assertContrato($this->putJson("/api/saas-plans/{$id}", ['price_monthly' => 109, 'tagline' => 'Para empezar', 'is_popular' => false])->assertOk()->json(), 'planes', 'SaaSPlanSaved');
    $this->assertContrato($this->deleteJson("/api/saas-plans/{$id}")->assertOk()->json(), 'planes', 'Message');
});

it('los complementos siguen el contrato al listar, crear, cambiar y eliminar', function () {
    $this->assertContrato($this->getJson('/api/admin/addons')->assertOk()->json(), 'planes', 'AddonList');

    $nuevo = $this->postJson('/api/admin/addons', ['name' => 'Sala adicional', 'monthly_price' => 15, 'limit_key' => 'branches', 'limit_amount' => 1, 'max_quantity' => 3, 'status' => 'inactive'])->assertCreated()->json();
    $this->assertContrato($nuevo, 'planes', 'Addon');
    $this->assertContrato($this->putJson("/api/admin/addons/{$nuevo['id']}", ['name' => 'Sede extra', 'monthly_price' => 20, 'limit_key' => 'branches', 'limit_amount' => 1, 'max_quantity' => 2, 'status' => 'active'])->assertOk()->json(), 'planes', 'Addon');
    $this->assertContrato($this->deleteJson("/api/admin/addons/{$nuevo['id']}")->assertOk()->json(), 'planes', 'Message');
});

it('un plan nuevo marcado como popular sale con su id y deja de ser popular el anterior', function () {
    \Illuminate\Support\Facades\DB::table('saas_plans')->where('id', self::PLAN_PROFESIONAL)->update(['is_popular' => true]);

    $creado = $this->postJson('/api/saas-plans', ['name' => 'Plan estrella', 'price_monthly' => 120, 'price_yearly' => 1200, 'currency' => 'PEN', 'status' => 'active', 'is_popular' => true])->assertCreated()->json('data');

    expect($creado['id'])->not->toBeEmpty()
        ->and(\Illuminate\Support\Facades\DB::table('saas_plans')->where('is_popular', true)->pluck('id')->all())->toBe([$creado['id']]);
});

it('el contrato de planes está completo y sus rutas existen', function () {
    ctRutasDelContrato('planes');
});
