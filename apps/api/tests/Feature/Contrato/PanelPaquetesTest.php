<?php

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->co = $this->company();
    $this->servicio = $this->servicePriced($this->co->tenant, 50, 'Masaje de prueba');
    $this->ana = $this->professional($this->co, 'Ana Torres');
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    $this->dia = $this->workday($this->co->tenant)->format('Y-m-d');

    $this->crearPlan = fn (array $datos = []) => $this->as($this->co->owner)->postJson('/api/package-plans', $datos + [
        'name' => 'Cuatro masajes', 'price' => 160, 'validity_days' => 90,
        'booking_mode' => 'free', 'frequency' => 'weekly', 'professional_mode' => 'any',
        'late_policy' => 'lose', 'refund_policy' => 'unused_normal',
        'items' => [['service_id' => $this->servicio->id, 'sessions' => 4]],
    ])->assertCreated()->json();

    $this->vender = function (array $plan) {
        $venta = $this->sell($this->co, [['type' => 'package', 'id' => $plan['id']]], ['customer_id' => $this->clienta->id]);
        $this->pay($this->co, $venta['id'], ['method' => 'card', 'amount' => $venta['total']])->assertOk();

        return DB::table('customer_packages')->where('sale_id', $venta['id'])->first();
    };
});

it('el catálogo creado, editado y eliminado sigue el contrato', function () {
    $plan = ($this->crearPlan)();
    $this->assertContrato($plan, 'paquetes', 'PackagePlan');

    $editado = $this->putJson("/api/package-plans/{$plan['id']}", [
        'name' => 'Cuatro masajes', 'price' => 150, 'validity_days' => 60,
        'booking_mode' => 'scheduled', 'frequency' => 'custom', 'custom_days' => [['weekday' => 2, 'time' => '10:00'], ['weekday' => 5, 'time' => null]],
        'professional_mode' => 'chosen', 'late_policy' => 'reschedule', 'refund_policy' => 'none',
        'items' => [['service_id' => $this->servicio->id, 'sessions' => 4]],
    ])->assertOk()->json();
    $this->assertContrato($editado, 'paquetes', 'PackagePlan');

    $this->assertContrato($this->deleteJson("/api/package-plans/{$plan['id']}")->assertOk()->json(), 'paquetes', 'DeletedPlan');
});

it('el tablero, el de un cliente y la regla de sesiones sin saldo siguen el contrato', function () {
    ($this->vender)(($this->crearPlan)());

    $tablero = $this->as($this->co->owner)->getJson('/api/packages')->assertOk()->json();
    expect($tablero['packages'])->toHaveCount(1)->and($tablero['plans'])->toHaveCount(1);
    $this->assertContrato($tablero, 'paquetes', 'PackagesBoardData');
    $this->assertContrato($this->getJson("/api/packages?customer_id={$this->clienta->id}")->assertOk()->json(), 'paquetes', 'PackagesBoardData');
    $this->assertContrato($this->putJson('/api/packages/rules', ['allow_overdraw' => true])->assertOk()->json(), 'paquetes', 'OverdrawRule');
});

it('el detalle, el uso sin cita, los días extra y la anulación siguen el contrato', function () {
    $paquete = ($this->vender)(($this->crearPlan)());

    $this->assertContrato($this->as($this->co->owner)->getJson("/api/packages/{$paquete->id}")->assertOk()->json(), 'paquetes', 'PackageDetailData');

    $usado = $this->postJson("/api/packages/{$paquete->id}/usages", ['service_id' => $this->servicio->id, 'note' => 'Sesión atendida en una campaña'])->assertOk()->json();
    expect($usado['usages'])->toHaveCount(1)->and($usado['events'])->not->toBeEmpty();
    $this->assertContrato($usado, 'paquetes', 'PackageDetailData');

    $this->assertContrato($this->postJson("/api/packages/{$paquete->id}/extend", ['days' => 15, 'reason' => 'Descanso médico'])->assertOk()->json(), 'paquetes', 'PackageDetailData');

    $anulado = $this->postJson("/api/packages/{$paquete->id}/cancel", ['refund' => false, 'reason' => 'Se mudó de ciudad'])->assertOk()->json();
    expect($anulado['status'])->toBe('cancelled')->and($anulado)->toHaveKey('result');
    $this->assertContrato($anulado, 'paquetes', 'PackageDetailData');
});

it('la revisión de fechas, las horas libres y agendar sesiones siguen el contrato', function () {
    $paquete = ($this->vender)(($this->crearPlan)([
        'name' => 'Terapia semanal', 'booking_mode' => 'scheduled', 'frequency' => 'weekly', 'professional_mode' => 'chosen',
        'items' => [['service_id' => $this->servicio->id, 'sessions' => 2]],
    ]));
    $branch = $this->co->branch->id;

    $revision = $this->as($this->co->owner)->postJson('/api/packages/schedule/preview', [
        'branch_id' => $branch, 'customer_id' => $this->clienta->id, 'package_id' => $paquete->id, 'first_date' => $this->dia, 'time' => '10:00',
    ])->assertOk()->json();
    expect($revision['slots'])->not->toBeEmpty();
    $this->assertContrato($revision, 'paquetes', 'SchedulePreview');

    $this->assertContrato($this->getJson("/api/packages/free-times?branch_id={$branch}&service_id={$this->servicio->id}&date={$this->dia}&customer_id={$this->clienta->id}")->assertOk()->json(), 'paquetes', 'FreeTimes');

    $agendado = $this->postJson("/api/packages/{$paquete->id}/schedule", [
        'branch_id' => $branch, 'slots' => [['date' => $this->dia, 'time' => '10:00', 'professional_id' => $this->ana->id]],
    ])->assertOk()->json();
    expect($agendado['result']['created'])->toHaveCount(1)->and($agendado['appointments'])->toHaveCount(1);
    $this->assertContrato($agendado, 'paquetes', 'PackageDetailData');
});

it('el contrato de paquetes está completo y sus rutas existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/paquetes.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});
