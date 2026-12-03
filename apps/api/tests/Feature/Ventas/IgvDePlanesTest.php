<?php

use App\Support\Quotes;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->co = $this->company();
    $this->openCash($this->co);
    $this->corte = $this->servicePriced($this->co->tenant, 118, 'Corte');
    $this->taller = $this->servicePriced($this->co->tenant, 100, 'Taller educativo');
    $this->clienta = $this->customer($this->co->tenant);
    $this->paquete = fn (array $datos = []) => $this->as($this->co->owner)->postJson('/api/package-plans', $datos + [
        'name' => 'Cinco talleres', 'price' => 400, 'validity_days' => 90, 'booking_mode' => 'free', 'frequency' => 'weekly',
        'professional_mode' => 'any', 'late_policy' => 'lose', 'refund_policy' => 'none',
        'items' => [['service_id' => $this->taller->id, 'sessions' => 5]],
    ]);
    $this->membresia = fn (array $datos = []) => $this->as($this->co->owner)->postJson('/api/membership-plans', $datos + [
        'name' => 'Plan Bienestar', 'price' => 100, 'billing_period' => 'monthly',
        'discount_percent' => 10, 'discount_scope' => 'services',
    ]);
});

it('un paquete nuevo sigue a la empresa', function () {
    $plan = ($this->paquete)()->assertCreated()->json();
    $venta = $this->sell($this->co, [['type' => 'package', 'id' => $plan['id']]], ['customer_id' => $this->clienta->id]);

    expect(DB::table('package_plans')->where('id', $plan['id'])->value('tax_mode'))->toBeNull()
        ->and((float) $venta['tax'])->toBe(61.02);
});

it('un paquete exonerado se vende sin IGV y lo recuerda al editar', function () {
    $plan = ($this->paquete)(['tax_mode' => 'exonerated'])->assertCreated()->json();
    $venta = $this->sell($this->co, [['type' => 'package', 'id' => $plan['id']]], ['customer_id' => $this->clienta->id]);
    $linea = DB::table('sale_items')->where('sale_id', $venta['id'])->first();

    expect((float) $venta['tax'])->toBe(0.0)
        ->and((float) $venta['total'])->toBe(400.0)
        ->and($linea->tax_kind)->toBe('exonerated')
        ->and($plan['tax_mode'] ?? null)->toBe('exonerated');
});

it('un paquete con otra tasa pide el porcentaje', function () {
    ($this->paquete)(['tax_mode' => 'custom'])->assertStatus(422)->assertJsonValidationErrors('tax_rate');
});

it('una membresía inafecta se vende sin IGV', function () {
    $plan = ($this->membresia)(['tax_mode' => 'unaffected'])->assertCreated()->json();
    $venta = $this->sell($this->co, [['type' => 'membership', 'id' => $plan['id']]], ['customer_id' => $this->clienta->id]);

    expect((float) $venta['tax'])->toBe(0.0)
        ->and(DB::table('membership_plans')->where('id', $plan['id'])->value('tax_mode'))->toBe('unaffected');
});

it('una membresía a otra tasa usa esa tasa', function () {
    $plan = ($this->membresia)(['tax_mode' => 'custom', 'tax_rate' => 10])->assertCreated()->json();
    $venta = $this->sell($this->co, [['type' => 'membership', 'id' => $plan['id']]], ['customer_id' => $this->clienta->id]);

    expect((float) $venta['tax'])->toBe(9.09);
});

it('cerrar un presupuesto cobrando menos separa lo exonerado', function () {
    $this->as($this->co->owner)->putJson("/api/services/{$this->taller->id}", [
        'name' => $this->taller->name, 'duration_minutes' => 30, 'price' => 100, 'tax_mode' => 'exonerated',
        'status_id' => DB::table('services')->where('id', $this->taller->id)->value('status_id'),
    ])->assertOk();
    $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->corte->id], ['type' => 'service', 'id' => $this->taller->id]], ['customer_id' => $this->clienta->id]);
    expect((float) $venta['tax'])->toBe(18.0);

    $cerrar = new ReflectionMethod(Quotes::class, 'closeSale');
    $cerrada = $cerrar->invoke(null, $this->co->tenant, DB::table('sales')->where('id', $venta['id'])->first(), 109.0, 'Prueba', $this->co->owner);
    $detalle = json_decode($cerrada->tax_detail, true);

    expect((float) $cerrada->total)->toBe(109.0)
        ->and((float) $cerrada->tax)->toBe(9.0)
        ->and((float) $detalle['exonerated'])->toBe(50.0);
});
