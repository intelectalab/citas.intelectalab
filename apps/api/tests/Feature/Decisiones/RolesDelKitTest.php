<?php

use App\Support\Access;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->co = $this->company();
    $this->servicio = $this->servicePriced($this->co->tenant, 50, 'Corte');
    DB::table('services')->where('id', $this->servicio->id)->update(['duration_minutes' => 30]);
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
});

it('caja y recepción no suman ni quitan puntos a mano, ni registran referidos con bono', function () {
    $otro = $this->customer($this->co->tenant, 'Marta', 'Quispe');

    foreach (['cashier', 'reception'] as $rol) {
        $persona = $this->staff($this->co, $rol);

        foreach (['adjust', 'earn', 'referral', 'redeem'] as $tipo) {
            $this->as($persona)->postJson('/api/loyalty/points/adjust', ['customer_id' => $this->clienta->id, 'type' => $tipo, 'points' => 50, 'reason' => 'Porque sí'])->assertForbidden();
        }

        $this->as($persona)->postJson('/api/loyalty/referrals', ['referrer_id' => $this->clienta->id, 'referred_id' => $otro->id, 'bonus_points' => 100])->assertForbidden();
        $this->as($persona)->getJson('/api/loyalty')->assertOk()->assertJsonPath('can.edit', false);
    }

    expect(DB::table('loyalty_transactions')->where('customer_id', $this->clienta->id)->count())->toBe(0);

    $gerente = $this->staff($this->co, 'manager');
    $this->as($gerente)->postJson('/api/loyalty/points/adjust', ['customer_id' => $this->clienta->id, 'type' => 'adjust', 'points' => 50, 'reason' => 'Compensación'])->assertOk();
});

it('recepción ve el stock, pero no registra salidas, compras ni traslados', function () {
    $recepcion = $this->staff($this->co, 'reception');

    $this->as($recepcion)->getJson('/api/inventory')->assertOk();
    $this->as($recepcion)->postJson('/api/inventory/movements', ['type' => 'out'])->assertForbidden();
    $this->as($recepcion)->postJson('/api/inventory/purchases', [])->assertForbidden();
    $this->as($recepcion)->postJson('/api/inventory/transfers', [])->assertForbidden();
    $this->as($recepcion)->postJson('/api/inventory/suppliers', ['name' => 'Proveedor'])->assertForbidden();

    $almacen = $this->staff($this->co, 'warehouse');
    $this->as($almacen)->postJson('/api/inventory/suppliers', ['name' => 'Proveedor del almacén'])->assertSuccessful();
});

it('el profesional no cancela sus citas ni cobra', function () {
    $ana = $this->professional($this->co, 'Ana Torres');
    $cita = $this->book($this->co, $this->clienta, $this->servicio, $ana, $this->at($this->co->tenant, '10:00'))->assertCreated()->json();

    $this->as($ana->user)->postJson("/api/appointments/{$cita['id']}/status", ['status' => 'cancelled', 'reason' => 'No puedo'])->assertForbidden();
    expect(DB::table('appointments')->where('id', $cita['id'])->value('status'))->toBe('pending');

    $this->as($ana->user)->postJson('/api/pos/sales', ['branch_id' => $this->co->branch->id, 'items' => [['type' => 'service', 'id' => $this->servicio->id]]])->assertForbidden();

    $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->servicio->id]]);
    $this->as($ana->user)->postJson("/api/sales/{$venta['id']}/pay", ['method' => 'card', 'amount' => 50, 'reference' => 'X'])->assertForbidden();
    expect(DB::table('payments')->where('sale_id', $venta['id'])->count())->toBe(0);

    $this->as($ana->user)->postJson("/api/appointments/{$cita['id']}/status", ['status' => 'checked_in'])->assertOk();
});

it('el gerente ve la auditoría de su sede', function () {
    $gerente = $this->staff($this->co, 'manager');

    $this->as($gerente)->getJson('/api/audit')->assertOk();
    expect(Access::allows($gerente, 'audit.view'))->toBeTrue();

    $this->as($this->staff($this->co, 'reception'))->getJson('/api/audit')->assertForbidden();
});

it('caja devuelve una venta', function () {
    $this->openCash($this->co);
    $caja = $this->staff($this->co, 'cashier');

    $venta = $this->as($caja)->postJson('/api/pos/sales', ['branch_id' => $this->co->branch->id, 'items' => [['type' => 'service', 'id' => $this->servicio->id]]])->assertCreated()->json('sale');
    $this->as($caja)->postJson("/api/sales/{$venta['id']}/pay", ['method' => 'card', 'amount' => 50, 'reference' => 'X'])->assertOk();

    $this->as($caja)->postJson("/api/sales/{$venta['id']}/refunds", ['amount' => 10, 'method' => 'card', 'reason' => 'Se quejó del corte'])->assertSuccessful();
    expect(DB::table('sale_refunds')->where('sale_id', $venta['id'])->count())->toBe(1);
});

it('los roles de fábrica de una empresa existente se ponen al día sin tocar los roles propios', function () {
    $tenantId = $this->co->tenant->id;
    $caja = DB::table('roles')->where('tenant_id', $tenantId)->where('slug', 'cashier')->first();
    $propio = (string) \Illuminate\Support\Str::uuid();
    DB::table('roles')->insert(['id' => $propio, 'tenant_id' => $tenantId, 'slug' => 'caja-copia', 'name' => 'Caja copia', 'is_system' => false, 'permissions_seeded_at' => now(), 'scope' => 'branch']);

    $antes = ['agenda.view', 'customers.view', 'sales.view', 'sales.create', 'loyalty.view', 'loyalty.create', 'cash.view', 'cash.edit'];
    Access::setRolePermissions($caja->id, [...$antes, 'reports.view']);
    Access::setRolePermissions($propio, $antes);

    $migracion = require database_path('migrations/2026_12_02_000901_roles_de_fabrica_como_el_kit.php');
    $migracion->up();

    $ahora = Access::rolePermissions($caja->id);
    expect($ahora)->toContain('sales.delete', 'customers.create', 'inventory.view', 'reports.view', 'loyalty.create')
        ->and(Access::rolePermissions($propio))->not->toContain('sales.delete')
        ->and(Access::rolePermissions($propio))->toHaveCount(count($antes));

    $recepcion = DB::table('roles')->where('tenant_id', $tenantId)->where('slug', 'reception')->value('id');
    Access::setRolePermissions($recepcion, ['agenda.view', 'inventory.view', 'inventory.create', 'loyalty.edit']);
    $migracion->up();
    expect(Access::rolePermissions($recepcion))->not->toContain('inventory.create')->not->toContain('loyalty.edit');
});
