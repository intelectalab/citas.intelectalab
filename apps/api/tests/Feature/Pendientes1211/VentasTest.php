<?php

use App\Support\Access;
use App\Support\Memberships;
use App\Support\PaymentLinks;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->openCash($this->co);
    $this->servicio = $this->servicePriced($this->co->tenant, 118, 'Corte');
    $this->clienta = $this->customer($this->co->tenant);

    $this->link = function (array $venta, string $provider, array $extra = []) {
        $id = (string) Str::uuid();
        DB::table('payment_links')->insert($extra + [
            'id' => $id, 'tenant_id' => $this->co->tenant->id, 'token' => Str::random(40), 'purpose' => 'sale', 'status' => 'pending',
            'amount' => $venta['total'], 'description' => 'Venta', 'sale_id' => $venta['id'], 'provider' => $provider,
            'external_id' => 'ref-' . $id, 'expires_at' => now()->addDay(), 'created_by' => $this->co->owner->id,
        ]);

        return DB::table('payment_links')->where('id', $id)->first();
    };
});

describe('Anular y devolver por separado', function () {
    it('caja devuelve dinero pero no anula, el gerente hace las dos cosas', function () {
        $caja = $this->staff($this->co, 'cashier');
        $gerente = $this->staff($this->co, 'manager');

        expect(Access::allows($caja, 'sales.refund'))->toBeTrue()
            ->and(Access::allows($caja, 'sales.delete'))->toBeFalse()
            ->and(Access::allows($gerente, 'sales.refund'))->toBeTrue()
            ->and(Access::allows($gerente, 'sales.delete'))->toBeTrue()
            ->and(Access::allows($gerente, 'commissions.calculate'))->toBeTrue()
            ->and(Access::allows($gerente, 'commissions.rules'))->toBeFalse();

        $pendiente = $this->sell($this->co, [['type' => 'service', 'id' => $this->servicio->id]], ['customer_id' => $this->clienta->id]);
        $this->as($caja)->postJson("/api/sales/{$pendiente['id']}/void", ['reason' => 'Error de carga'])->assertForbidden();

        $pagada = $this->sell($this->co, [['type' => 'service', 'id' => $this->servicio->id]], ['customer_id' => $this->clienta->id]);
        $this->pay($this->co, $pagada['id'], ['method' => 'card', 'amount' => $pagada['total']])->assertOk();
        $detalle = $this->as($caja)->getJson("/api/sales/{$pagada['id']}")->assertOk();
        expect($detalle->json('can_refund'))->toBeTrue()->and($detalle->json('can_manage'))->toBeFalse();

        $this->as($caja)->postJson("/api/sales/{$pagada['id']}/refunds", ['amount' => 18, 'method' => 'card', 'reason' => 'Cobro de más'])->assertOk();
        $this->as($gerente)->postJson("/api/sales/{$pendiente['id']}/void", ['reason' => 'Error de carga'])->assertOk();
    });

    it('la migración no le quita a nadie lo que tenía y deja la caja de fábrica como el kit', function () {
        $propio = \App\Models\Role::create(['tenant_id' => $this->co->tenant->id, 'name' => 'Caja con anulación', 'slug' => 'caja-propia', 'is_system' => false, 'permissions_seeded_at' => now()]);
        Access::setRolePermissions($propio->id, ['sales.view', 'sales.delete', 'commissions.rules']);
        $ids = Access::permissionIds();
        $cajaFabrica = DB::table('roles')->where('tenant_id', $this->co->tenant->id)->where('slug', 'cashier')->value('id');
        DB::table('role_permissions')->insertOrIgnore(['role_id' => $cajaFabrica, 'permission_id' => $ids['sales.delete']]);
        DB::table('role_permissions')->whereIn('permission_id', [$ids['sales.refund'], $ids['commissions.calculate']])->delete();

        $migracion = require database_path('migrations/2026_12_11_000701_anular_y_devolver_por_separado.php');
        $migracion->up();

        expect(Access::rolePermissions($propio->id))->toContain('sales.delete', 'sales.refund', 'commissions.rules', 'commissions.calculate')
            ->and(Access::rolePermissions($cajaFabrica))->toContain('sales.refund')
            ->and(Access::rolePermissions($cajaFabrica))->not->toContain('sales.delete');
    });
});

it('no ofrece enviar por correo una venta sin comprobante', function () {
    DB::table('customers')->where('id', $this->clienta->id)->update(['email' => 'clienta@ejemplo.test']);
    $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->servicio->id]], ['customer_id' => $this->clienta->id]);
    $this->pay($this->co, $venta['id'], ['method' => 'card', 'amount' => $venta['total']])->assertOk();
    DB::table('invoices')->where('sale_id', $venta['id'])->delete();

    expect($this->as($this->co->owner)->getJson("/api/sales/{$venta['id']}")->json('invoice'))->toBeNull();
    $this->as($this->co->owner)->postJson("/api/sales/{$venta['id']}/receipt/send")->assertStatus(422)->assertJsonValidationErrors('sale');
});

it('el reporte de ventas separa lo gravado, el IGV, lo exonerado y lo inafecto', function () {
    $taller = $this->servicePriced($this->co->tenant, 100, 'Taller');
    $charla = $this->servicePriced($this->co->tenant, 50, 'Charla');
    DB::table('services')->where('id', $taller->id)->update(['tax_mode' => 'exonerated']);
    DB::table('services')->where('id', $charla->id)->update(['tax_mode' => 'unaffected']);
    $this->setRules($this->co->tenant, ['sales.tax_rate' => 18, 'sales.prices_include_tax' => true]);

    $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->servicio->id], ['type' => 'service', 'id' => $taller->id], ['type' => 'service', 'id' => $charla->id]], ['customer_id' => $this->clienta->id]);
    $this->pay($this->co, $venta['id'], ['method' => 'card', 'amount' => $venta['total']])->assertOk();

    $porIgv = collect($this->as($this->co->owner)->getJson('/api/reports?tab=sales&period=30')->assertOk()->json('data.detail.by_tax'))->pluck('value', 'key');

    expect(money($porIgv['exonerated']))->toBe(100.0)
        ->and(money($porIgv['unaffected']))->toBe(50.0)
        ->and(money($porIgv['taxed'] + $porIgv['tax']))->toBe(118.0)
        ->and(money($porIgv['tax']))->toBe(18.0);

    $hojas = \App\Support\ReportExports::class;
    expect(file_get_contents((new ReflectionClass($hojas))->getFileName()))->toContain("'Gravado, exonerado e inafecto'");
});

it('un aviso de Culqi sobre una venta ya pagada en la sede queda registrado y avisa «Devolución por hacer»', function () {
    $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->servicio->id]], ['customer_id' => $this->clienta->id]);
    $link = ($this->link)($venta, 'culqi');
    $this->pay($this->co, $venta['id'], ['method' => 'cash', 'amount' => $venta['total'], 'received' => $venta['total']])->assertOk();
    $caja = $this->staff($this->co, 'cashier');
    $almacen = $this->staff($this->co, 'warehouse');

    $resultado = PaymentLinks::handle('culqi', ['event_id' => 'evt_1', 'type' => 'payment.approved', 'reference' => $link->external_id, 'external_id' => 'chr_1', 'amount' => $venta['total']], $this->co->tenant->id);

    $avisos = DB::table('user_notifications')->where('type', 'payment.refund_by_hand')->where('entity_id', $venta['id']);
    expect($resultado['status'])->toBe('to_refund')
        ->and(DB::table('payment_events')->where('event_id', 'evt_1')->value('message'))->toContain('Devolución por hacer')
        ->and((clone $avisos)->where('user_id', $this->co->owner->id)->value('title'))->toBe('Devolución por hacer')
        ->and((clone $avisos)->where('user_id', $caja->id)->exists())->toBeTrue()
        ->and((clone $avisos)->where('user_id', $almacen->id)->exists())->toBeFalse()
        ->and((float) DB::table('sales')->where('id', $venta['id'])->value('paid'))->toBe((float) $venta['total']);
});

it('recalcular comisiones es un permiso propio', function () {
    $gerente = $this->staff($this->co, 'manager');
    $periodo = \App\Support\Commissions::period($this->co->tenant);

    $this->as($gerente)->postJson('/api/commissions/recalculate', ['period' => $periodo])->assertOk();
    $this->as($gerente)->postJson('/api/commission-rules', [])->assertForbidden();
    expect($this->as($gerente)->getJson('/api/commissions')->json('can'))->toMatchArray(['rules' => false, 'calculate' => true]);
});

describe('Pago en línea de un producto sin stock', function () {
    beforeEach(function () {
        $this->as($this->co->owner)->postJson('/api/products', ['name' => 'Crema', 'price' => 40, 'cost' => 10, 'kind' => 'both', 'min_stock' => 0])->assertCreated();
        $this->crema = DB::table('products')->where('tenant_id', $this->co->tenant->id)->where('name', 'Crema')->first();
        $this->as($this->co->owner)->getJson('/api/inventory')->assertOk();
        $this->almacen = DB::table('warehouses')->where('tenant_id', $this->co->tenant->id)->where('branch_id', $this->co->branch->id)->value('id');
        $this->as($this->co->owner)->postJson('/api/inventory/movements', ['mode' => 'entry', 'warehouse_id' => $this->almacen, 'product_id' => $this->crema->id, 'quantity' => 1, 'unit_cost' => 10])->assertCreated();
    });

    it('no rechaza lo ya cobrado: lo registra y avisa «Por reponer»', function () {
        $venta = $this->sell($this->co, [['type' => 'product', 'id' => $this->crema->id]], ['customer_id' => $this->clienta->id]);
        $link = ($this->link)($venta, 'simulated');
        DB::table('stock_balances')->where('product_id', $this->crema->id)->update(['quantity' => 0]);

        $resultado = PaymentLinks::handle('simulated', ['event_id' => 'sim-1', 'type' => 'payment.approved', 'reference' => $link->external_id, 'amount' => $venta['total']], $this->co->tenant->id);

        expect($resultado['status'])->toBe('paid')
            ->and(DB::table('sales')->where('id', $venta['id'])->value('status'))->toBe('paid')
            ->and((float) DB::table('stock_balances')->where('product_id', $this->crema->id)->value('quantity'))->toBe(-1.0)
            ->and(DB::table('user_notifications')->where('type', 'inventory.restock')->where('user_id', $this->co->owner->id)->value('title'))->toBe('Por reponer');
    });

    it('en caja sigue respetando la regla de stock negativo', function () {
        $venta = $this->sell($this->co, [['type' => 'product', 'id' => $this->crema->id]], ['customer_id' => $this->clienta->id]);
        DB::table('stock_balances')->where('product_id', $this->crema->id)->update(['quantity' => 0]);

        $this->pay($this->co, $venta['id'], ['method' => 'card', 'amount' => $venta['total']])->assertStatus(422);

        $this->setRules($this->co->tenant, ['inventory.allow_negative' => true]);
        $this->pay($this->co, $venta['id'], ['method' => 'card', 'amount' => $venta['total']])->assertOk();
    });
});

describe('Membresías', function () {
    beforeEach(function () {
        $this->plan = fn (string $nombre, float $precio) => $this->as($this->co->owner)->postJson('/api/membership-plans', [
            'name' => $nombre, 'price' => $precio, 'billing_period' => 'monthly', 'discount_percent' => 10, 'discount_scope' => 'services',
        ])->assertCreated()->json();
        $this->vender = function (array $plan) {
            $venta = $this->sell($this->co, [['type' => 'membership', 'id' => $plan['id']]], ['customer_id' => $this->clienta->id]);
            $this->pay($this->co, $venta['id'], ['method' => 'card', 'amount' => $venta['total']])->assertOk();

            return [$venta, DB::table('memberships')->where('sale_id', $venta['id'])->first()];
        };
    });

    it('se pausa con fecha de regreso y se reactiva sola ese día', function () {
        [, $m] = ($this->vender)(($this->plan)('Básico', 100));
        $hoy = Memberships::today($this->co->tenant);

        $this->as($this->co->owner)->postJson("/api/memberships/{$m->id}/pause", ['reason' => 'Viaja', 'resume_on' => $hoy->toDateString()])->assertStatus(422)->assertJsonValidationErrors('resume_on');
        $this->as($this->co->owner)->postJson("/api/memberships/{$m->id}/pause", ['reason' => 'Viaja', 'resume_on' => $hoy->copy()->addDays(10)->toDateString()])
            ->assertOk()->assertJsonPath('resume_on', $hoy->copy()->addDays(10)->toDateString())->assertJsonPath('max_pause_days', 0);

        $this->travel(12)->days();
        Artisan::call('memberships:resume');

        $fila = DB::table('memberships')->where('id', $m->id)->first();
        expect($fila->status)->toBe('active')
            ->and((int) $fila->paused_days)->toBe(10)
            ->and($fila->resume_on)->toBeNull()
            ->and(Carbon::parse($fila->ends_at)->toDateString())->toBe(Carbon::parse($m->ends_at)->addDays(10)->toDateString());
    });

    it('con tope de días no deja un regreso más lejano y sin fecha regresa al cumplirse el tope', function () {
        $this->setRules($this->co->tenant, ['membership.max_pause_days' => 15]);
        [, $m] = ($this->vender)(($this->plan)('Básico', 100));
        $hoy = Memberships::today($this->co->tenant);

        $this->as($this->co->owner)->postJson("/api/memberships/{$m->id}/pause", ['reason' => 'Viaja', 'resume_on' => $hoy->copy()->addDays(20)->toDateString()])->assertStatus(422)->assertJsonValidationErrors('resume_on');
        $this->as($this->co->owner)->postJson("/api/memberships/{$m->id}/pause", ['reason' => 'Viaja'])->assertOk()
            ->assertJsonPath('resume_on', $hoy->copy()->addDays(15)->toDateString());
    });

    it('al cambiar de plan descuenta lo que quedaba pagado del anterior', function () {
        [, $vieja] = ($this->vender)(($this->plan)('Básico', 100));
        $premium = ($this->plan)('Premium', 300);

        $this->travel(10)->days();
        $esperado = Memberships::remainingValue($this->co->tenant, DB::table('memberships')->where('id', $vieja->id)->first());
        $venta = $this->sell($this->co, [['type' => 'membership', 'id' => $premium['id']]], ['customer_id' => $this->clienta->id]);

        expect($esperado)->toBeGreaterThan(50)->toBeLessThan(100)
            ->and(money($venta['total']))->toBe(money(300 - $esperado));

        $basico = ($this->plan)('Mini', 20);
        $this->as($this->co->owner)->postJson('/api/pos/preview', ['branch_id' => $this->co->branch->id, 'customer_id' => $this->clienta->id, 'items' => [['type' => 'membership', 'id' => $basico['id']]]])
            ->assertStatus(422)->assertJsonValidationErrors('items');
    });
});
