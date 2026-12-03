<?php

use Database\Factories\AppointmentFactory;
use Database\Factories\BranchFactory;
use Database\Factories\BusinessTypeFactory;
use Database\Factories\CustomerFactory;
use Database\Factories\ProfessionalFactory;
use Database\Factories\SaaSPlanFactory;
use Database\Factories\ServiceFactory;
use Database\Factories\TenantFactory;
use Illuminate\Support\Facades\DB;

it('crea con fábricas las tablas principales de plataforma y empresas', function () {
    $plan = SaaSPlanFactory::new()->create();
    $rubro = BusinessTypeFactory::new()->create();
    $tenant = TenantFactory::new()->create(['business_type_id' => $rubro->id]);

    expect($plan->exists)->toBeTrue()
        ->and($tenant->code)->toHaveLength(8)
        ->and($tenant->business_type_id)->toBe($rubro->id);

    $branch = BranchFactory::new()->create();
    expect(DB::table('companies')->where('id', $branch->company_id)->value('tenant_id'))->toBe($branch->tenant_id);

    $customer = CustomerFactory::new()->create(['tenant_id' => $tenant->id]);
    $service = ServiceFactory::new()->create(['tenant_id' => $tenant->id]);
    $professional = ProfessionalFactory::new()->create(['tenant_id' => $tenant->id]);

    expect([$customer->tenant_id, $service->tenant_id, $professional->tenant_id])->each->toBe($tenant->id)
        ->and($customer->code)->not->toBeEmpty();
});

it('crea una cita completa con su empresa, cliente, servicio y profesional', function () {
    $appointment = AppointmentFactory::new()->create();

    foreach (['customers' => 'customer_id', 'services' => 'service_id', 'professionals' => 'professional_id', 'branches' => 'branch_id'] as $table => $column) {
        expect(DB::table($table)->where('id', $appointment->{$column})->value('tenant_id'))->toBe($appointment->tenant_id);
    }
});

it('tiene instaladas las extensiones que pide el kit', function () {
    $extensions = DB::table('pg_extension')->pluck('extname')->all();

    expect($extensions)->toContain('pgcrypto')->toContain('citext')->toContain('btree_gist');
});
