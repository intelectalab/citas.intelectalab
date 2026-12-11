<?php

use App\Models\BusinessType;
use Illuminate\Support\Str;

require_once __DIR__ . '/plataforma-helpers.php';

function ctRucValido(): string
{
    $cuerpo = '20' . random_int(10000000, 99999999);
    $suma = 0;
    foreach ([5, 4, 3, 2, 7, 6, 5, 4, 3, 2] as $i => $peso) {
        $suma += (int) $cuerpo[$i] * $peso;
    }

    return $cuerpo . ((11 - $suma % 11) % 10);
}

beforeEach(function () {
    $this->co = $this->company(['plan' => self::PLAN_ESENCIAL]);
    $this->prueba = $this->company(['plan' => self::PLAN_ESENCIAL, 'trial' => true]);
    $this->as(ctAdminPlataforma());
});

it('la lista y la ficha de la empresa siguen el contrato', function () {
    $lista = $this->getJson('/api/tenants')->assertOk()->json();
    expect(collect($lista)->pluck('id'))->toContain($this->co->tenant->id)->toContain($this->prueba->tenant->id);
    foreach ($lista as $fila) {
        $this->assertContrato($fila, 'empresas-consola', 'TenantListed');
    }

    $ficha = $this->getJson("/api/tenants/{$this->co->tenant->id}")->assertOk()->json();
    expect($ficha['users'])->not->toBeEmpty()->and($ficha['modules'])->not->toBeEmpty();
    $this->assertContrato($ficha, 'empresas-consola', 'TenantDetail');
    $this->assertContrato($this->getJson("/api/tenants/{$this->prueba->tenant->id}")->assertOk()->json(), 'empresas-consola', 'TenantDetail');
});

it('crear una empresa con vista previa, repetidos y creación sigue el contrato', function () {
    $datos = [
        'name' => 'Barbería Contrato ' . Str::random(4), 'timezone' => 'America/Lima', 'status' => 'active',
        'business_type_id' => BusinessType::where('slug', 'salon')->value('id'), 'plan_id' => self::PLAN_ESENCIAL,
        'legal_name' => 'Barbería Contrato SAC', 'tax_id' => ctRucValido(), 'branch_name' => 'Sede Surco',
        'address' => 'Av. Primavera 120', 'district' => 'Surco',
        'admin_first_name' => 'Luis', 'admin_last_name' => 'Prueba', 'admin_email' => 'luis.' . Str::lower(Str::random(5)) . '@prueba.test',
        'hours' => ['days' => [1, 2, 3, 4, 5], 'opens' => '09:00', 'closes' => '19:00'], 'setup' => ['cash' => true, 'warehouse' => true, 'series' => true, 'booking' => true],
    ];

    $this->assertContrato($this->postJson('/api/tenants', $datos + ['preview' => true])->assertOk()->json(), 'empresas-consola', 'TenantCreationPreviewResult');

    $creada = $this->postJson('/api/tenants', $datos)->assertCreated()->json();
    $this->assertContrato($creada, 'empresas-consola', 'TenantCreated');

    $repetida = $this->postJson('/api/tenants', $datos)->assertStatus(409)->json();
    $this->assertContrato($repetida, 'empresas-consola', 'TenantDuplicates');

    $previa = $this->postJson('/api/tenants', $datos + ['preview' => true])->assertOk()->json();
    expect($previa['preview']['duplicates'])->not->toBeEmpty();
    $this->assertContrato($previa, 'empresas-consola', 'TenantCreationPreviewResult');
});

it('cambiar datos, estado, plan y módulos sigue el contrato', function () {
    $id = $this->co->tenant->id;

    $this->assertContrato($this->putJson("/api/tenants/{$id}", ['name' => 'Salón Contrato', 'timezone' => 'America/Lima'])->assertOk()->json(), 'empresas-consola', 'TenantUpdated');
    $this->assertContrato($this->postJson("/api/tenants/{$id}/suspend", ['reason' => 'No pagó el mes'])->assertOk()->json(), 'empresas-consola', 'TenantDetail');
    $this->assertContrato($this->postJson("/api/tenants/{$id}/reactivate", ['reason' => 'Ya pagó el mes'])->assertOk()->json(), 'empresas-consola', 'TenantDetail');
    $this->assertContrato($this->putJson("/api/tenants/{$id}/plan", ['plan_id' => self::PLAN_PROFESIONAL])->assertOk()->json(), 'empresas-consola', 'TenantDetail');
    $this->assertContrato($this->putJson("/api/tenants/{$id}/modules", ['modules_off' => []])->assertOk()->json(), 'empresas-consola', 'TenantDetail');
});

it('el cobro del plan desde la consola sigue el contrato', function () {
    $id = $this->co->tenant->id;

    $pago = $this->postJson("/api/tenants/{$id}/subscription/payments", ['billing_cycle' => 'monthly', 'amount' => 149, 'reference' => 'OP-123'])->assertOk()->json();
    expect($pago['invoices'])->not->toBeEmpty();
    $this->assertContrato($pago, 'empresas-consola', 'TenantDetail');
    $this->assertContrato($this->putJson("/api/tenants/{$id}/subscription/extend", ['ends_at' => now()->addMonths(3)->toDateString()])->assertOk()->json(), 'empresas-consola', 'TenantDetail');
    $this->assertContrato($this->postJson("/api/tenants/{$id}/subscription/past-due", ['reason' => 'La tarjeta fue rechazada dos veces'])->assertOk()->json(), 'empresas-consola', 'TenantDetail');
    $this->assertContrato($this->postJson("/api/tenants/{$id}/subscription/cancel", ['reason' => 'La dueña pidió cancelar por correo'])->assertOk()->json(), 'empresas-consola', 'TenantDetail');
    $this->assertContrato($this->putJson("/api/tenants/{$id}/plan", ['plan_id' => self::PLAN_ESENCIAL, 'reactivate' => true, 'reason' => 'Se le regala un mes por la falla'])->assertOk()->json(), 'empresas-consola', 'TenantDetail');
});

it('el cambio de rubro con su resumen sigue el contrato', function () {
    $id = $this->co->tenant->id;
    $otro = BusinessType::where('slug', '<>', 'salon')->where('status', 'active')->value('id');

    $resumen = $this->getJson("/api/tenants/{$id}/business-type/preview?install_template=1&business_type_id={$otro}")->assertOk()->json();
    expect($resumen['catalog'])->not->toBeNull();
    $this->assertContrato($resumen, 'empresas-consola', 'BusinessTypeChangePreview');
    foreach ($resumen['rules'] as $regla) {
        expect($regla['label'])->not->toBe($regla['key']);
    }
    $this->assertContrato($this->getJson("/api/tenants/{$id}/business-type/preview?business_type_id={$otro}")->assertOk()->json(), 'empresas-consola', 'BusinessTypeChangePreview');

    $this->assertContrato($this->putJson("/api/tenants/{$id}/business-type", ['business_type_id' => $otro])->assertOk()->json(), 'empresas-consola', 'TenantBusinessTypeChanged');
});

it('el acceso de los usuarios de la empresa sigue el contrato', function () {
    $id = $this->co->tenant->id;
    $usuario = $this->co->owner->id;

    $this->assertContrato($this->postJson("/api/tenants/{$id}/users/{$usuario}/security", ['action' => 'code_off'])->assertOk()->json(), 'empresas-consola', 'TenantDetail');
    $this->assertContrato($this->postJson("/api/tenants/{$id}/users/{$usuario}/password")->assertOk()->json(), 'empresas-consola', 'TemporaryPassword');
    $this->assertContrato($this->putJson("/api/tenants/{$id}/users/{$usuario}/email", ['email' => 'nueva.' . Str::lower(Str::random(5)) . '@prueba.test'])->assertOk()->json(), 'empresas-consola', 'TenantDetail');
});

it('programar y anular el borrado sigue el contrato', function () {
    $id = $this->co->tenant->id;

    $borrado = $this->deleteJson("/api/tenants/{$id}", ['reason' => 'Lo pidió la dueña por correo', 'confirm_name' => $this->co->tenant->name])->assertOk()->json();
    expect($borrado['deletion'])->not->toBeNull();
    $this->assertContrato($borrado, 'empresas-consola', 'TenantDetailWithMessage');
    $this->assertContrato($this->postJson("/api/tenants/{$id}/deletion/cancel", ['reason' => 'Se arrepintió y sigue con nosotros'])->assertOk()->json(), 'empresas-consola', 'TenantDetailWithMessage');
});

it('el contrato de empresas de la consola está completo y sus rutas existen', function () {
    ctRutasDelContrato('empresas-consola');
});
