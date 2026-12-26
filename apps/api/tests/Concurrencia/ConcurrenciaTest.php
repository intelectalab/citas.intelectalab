<?php

use Database\Seeders\EssentialDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require_once __DIR__ . '/helpers.php';

beforeEach(function () {
    if (!Schema::hasTable('business_types') || !DB::table('business_types')->exists()) {
        $this->artisan('migrate:fresh', ['--seed' => true, '--seeder' => EssentialDataSeeder::class, '--force' => true]);
    } else {
        $this->artisan('migrate', ['--force' => true]);
    }

    self::forgetCaches();
    $this->co = $this->company();
    $this->token = $this->co->owner->createToken('concurrencia', ['*'])->plainTextToken;
    $this->job = fn (string $method, string $uri, array $body = []) => ['method' => $method, 'uri' => $uri, 'body' => $body, 'token' => $this->token];
});

afterEach(function () {
    RefreshDatabaseState::$migrated = false;
});

it('dos reservas del mismo horario a la vez: una entra y la otra recibe 409', function () {
    $servicio = $this->servicePriced($this->co->tenant, 50, 'Corte a la vez');
    $pro = $this->professional($this->co);
    $inicio = $this->at($this->co->tenant, '11:00', 4);
    $clientas = [$this->customer($this->co->tenant, 'Ana', 'Primera'), $this->customer($this->co->tenant, 'Bea', 'Segunda'), $this->customer($this->co->tenant, 'Carla', 'Tercera')];

    $results = aLaVez(array_map(fn ($c) => ($this->job)('POST', '/api/appointments', [
        'customer_id' => $c->id, 'service_id' => $servicio->id, 'professional_id' => $pro->id,
        'branch_id' => $this->co->branch->id, 'starts_at' => $inicio,
    ]), $clientas));

    $rechazos = collect($results)->where('status', 409)->pluck('body.code')->unique()->values()->all();

    expect(estados($results))->toBe([201, 409, 409])
        ->and(array_diff($rechazos, ['SLOT_TAKEN', 'SLOT_UNAVAILABLE']))->toBe([])
        ->and(DB::table('appointments')->where('professional_id', $pro->id)->whereNotIn('status', ['cancelled', 'no_show'])->count())->toBe(1);
});

it('dos cobros a la vez de la misma venta no la pagan dos veces', function () {
    $servicio = $this->servicePriced($this->co->tenant, 80, 'Tinte a la vez');
    $this->as($this->co->owner);
    $venta = $this->sell($this->co, [['type' => 'service', 'id' => $servicio->id]]);

    $results = aLaVez([
        ($this->job)('POST', "/api/sales/{$venta['id']}/pay", ['method' => 'card', 'amount' => 80, 'reference' => 'OP-A1']),
        ($this->job)('POST', "/api/sales/{$venta['id']}/pay", ['method' => 'card', 'amount' => 80, 'reference' => 'OP-B2']),
    ]);

    $pagado = DB::table('payments')->where('sale_id', $venta['id'])->where('status', 'confirmed')->sum('amount');

    expect(collect($results)->where('status', 200)->count())->toBe(1)
        ->and(money($pagado))->toBe(80.0)
        ->and(DB::table('payments')->where('sale_id', $venta['id'])->count())->toBe(1)
        ->and(DB::table('sales')->where('id', $venta['id'])->value('status'))->toBe('paid');
});

it('dos consumos a la vez de la última sesión de un paquete: uno falla', function () {
    $servicio = $this->servicePriced($this->co->tenant, 50, 'Masaje a la vez');
    $clienta = $this->customer($this->co->tenant);
    $plan = $this->as($this->co->owner)->postJson('/api/package-plans', [
        'name' => 'Un masaje', 'price' => 50, 'validity_days' => 90,
        'booking_mode' => 'free', 'frequency' => 'weekly', 'professional_mode' => 'any',
        'late_policy' => 'lose', 'refund_policy' => 'unused_normal',
        'items' => [['service_id' => $servicio->id, 'sessions' => 1]],
    ])->assertCreated()->json();
    $venta = $this->sell($this->co, [['type' => 'package', 'id' => $plan['id']]], ['customer_id' => $clienta->id]);
    $this->pay($this->co, $venta['id'], ['method' => 'card', 'amount' => $venta['total']])->assertOk();
    $paquete = DB::table('customer_packages')->where('sale_id', $venta['id'])->first();

    $uso = ($this->job)('POST', "/api/packages/{$paquete->id}/usages", ['service_id' => $servicio->id, 'note' => 'Sesión usada a la vez']);
    $results = aLaVez([$uso, $uso, $uso]);

    expect(collect($results)->filter(fn ($r) => $r['status'] < 300)->count())->toBe(1)
        ->and(DB::table('package_usages')->where('customer_package_id', $paquete->id)->count())->toBe(1)
        ->and((int) DB::table('customer_package_items')->where('customer_package_id', $paquete->id)->value('sessions_used'))->toBe(1);
});

it('varias boletas emitidas a la vez salen con correlativos seguidos, sin huecos ni repetidos', function () {
    $servicio = $this->servicePriced($this->co->tenant, 59, 'Manicure a la vez');
    $this->as($this->co->owner);
    $ventas = collect(range(1, 5))->map(fn () => $this->sell($this->co, [['type' => 'service', 'id' => $servicio->id]]))->all();

    $results = aLaVez(array_map(fn ($v, $i) => ($this->job)('POST', "/api/sales/{$v['id']}/pay", [
        'method' => 'card', 'amount' => 59, 'reference' => "OP-C{$i}", 'doc_type' => 'boleta',
    ]), $ventas, array_keys($ventas)));

    $numeros = DB::table('invoices')->where('tenant_id', $this->co->tenant->id)->where('doc_type', 'boleta')->orderBy('number')->pluck('number')->map(fn ($n) => (int) $n)->all();

    expect(estados($results))->toBe([200, 200, 200, 200, 200])
        ->and($numeros)->toHaveCount(5)
        ->and(array_unique($numeros))->toHaveCount(5)
        ->and(max($numeros) - min($numeros))->toBe(4);
});

it('dos cajas a la vez con un cupón de un solo uso: solo una lo canjea', function () {
    $servicio = $this->servicePriced($this->co->tenant, 50, 'Corte con cupón a la vez');
    DB::table('coupons')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'code' => 'SOLOUNO', 'discount_type' => 'amount', 'discount_value' => 10,
        'max_uses' => 1, 'used_count' => 0, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $venta = ($this->job)('POST', '/api/pos/sales', ['branch_id' => $this->co->branch->id, 'items' => [['type' => 'service', 'id' => $servicio->id]], 'coupon_code' => 'SOLOUNO']);

    $results = aLaVez([$venta, $venta, $venta]);

    expect(collect($results)->filter(fn ($r) => $r['status'] < 300)->count())->toBe(1)
        ->and((int) DB::table('coupons')->where('code', 'SOLOUNO')->where('tenant_id', $this->co->tenant->id)->value('used_count'))->toBe(1)
        ->and(DB::table('coupon_redemptions')->where('tenant_id', $this->co->tenant->id)->count())->toBe(1);
});

it('dos cobros a la vez de la última unidad de un producto: uno falla y el stock no queda en negativo', function () {
    $this->as($this->co->owner)->postJson('/api/products', ['name' => 'Shampoo a la vez', 'price' => 30, 'cost' => 10, 'kind' => 'both'])->assertCreated();
    $producto = DB::table('products')->where('tenant_id', $this->co->tenant->id)->where('name', 'Shampoo a la vez')->first();
    $this->as($this->co->owner)->getJson('/api/inventory')->assertOk();
    $almacen = DB::table('warehouses')->where('tenant_id', $this->co->tenant->id)->where('branch_id', $this->co->branch->id)->value('id');
    $this->as($this->co->owner)->postJson('/api/inventory/movements', ['mode' => 'entry', 'warehouse_id' => $almacen, 'product_id' => $producto->id, 'quantity' => 1])->assertCreated();
    $ventas = [
        $this->sell($this->co, [['type' => 'product', 'id' => $producto->id, 'quantity' => 1]]),
        $this->sell($this->co, [['type' => 'product', 'id' => $producto->id, 'quantity' => 1]]),
    ];

    $results = aLaVez(array_map(fn ($v, $i) => ($this->job)('POST', "/api/sales/{$v['id']}/pay", ['method' => 'card', 'amount' => 30, 'reference' => "OP-S{$i}"]), $ventas, array_keys($ventas)));

    expect(estados($results))->toBe([200, 422])
        ->and((float) DB::table('stock_balances')->where('product_id', $producto->id)->sum('quantity'))->toBe(0.0)
        ->and(DB::table('sales')->whereIn('id', array_column($ventas, 'id'))->where('status', 'paid')->count())->toBe(1);
});

it('dos clases movidas a la vez a la misma sala y hora: solo entra una', function () {
    DB::table('tenant_settings')->where('tenant_id', $this->co->tenant->id)->update(['modules_off' => json_encode([])]);
    self::forgetCaches();
    $yoga = $this->servicePriced($this->co->tenant, 35, 'Yoga a la vez');
    DB::table('services')->where('id', $yoga->id)->update(['kind' => 'group', 'capacity' => 5, 'duration_minutes' => 60]);
    $sala = (string) Str::uuid();
    DB::table('rooms')->insert(['id' => $sala, 'tenant_id' => $this->co->tenant->id, 'branch_id' => $this->co->branch->id, 'name' => 'Sala única', 'kind' => 'room', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    $clases = [];

    foreach (['09:00', '11:00', '13:00', '17:00'] as $i => $hora) {
        $clases[] = $this->as($this->co->owner)->postJson('/api/classes', [
            'service_id' => $yoga->id, 'professional_id' => $this->professional($this->co, "Instructor {$i}")->id, 'branch_id' => $this->co->branch->id,
            'room_id' => $sala, 'date' => $this->workday($this->co->tenant)->format('Y-m-d'), 'time' => $hora,
        ])->assertCreated()->json('class.id');
    }

    $results = aLaVez(array_map(fn ($id) => ($this->job)('PUT', "/api/classes/{$id}", ['time' => '15:00']), $clases));

    expect(estados($results))->toBe([200, 409, 409, 409]);
});

it('dos reservas a la vez en el mismo hueco del tiempo de reposo: solo queda una', function () {
    $tinte = $this->servicePriced($this->co->tenant, 120, 'Tinte con reposo');
    $corte = $this->servicePriced($this->co->tenant, 50, 'Corte en el reposo');
    DB::table('services')->where('id', $tinte->id)->update(['duration_minutes' => 100, 'rest_start_minutes' => 30, 'rest_minutes' => 40, 'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0]);
    DB::table('services')->where('id', $corte->id)->update(['duration_minutes' => 30, 'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0]);
    $pro = $this->professional($this->co);
    $this->book($this->co, $this->customer($this->co->tenant), $tinte, $pro, $this->at($this->co->tenant, '10:00', 4))->assertCreated();

    $results = aLaVez(array_map(fn ($hora) => ($this->job)('POST', '/api/appointments', [
        'customer_id' => $this->customer($this->co->tenant)->id, 'service_id' => $corte->id, 'professional_id' => $pro->id,
        'branch_id' => $this->co->branch->id, 'starts_at' => $this->at($this->co->tenant, $hora, 4),
    ]), ['10:30', '10:35']));

    expect(estados($results))->toBe([201, 409])
        ->and(DB::table('appointments')->where('professional_id', $pro->id)->count())->toBe(2);
});

it('la misma persona nueva registrada a la vez desde dos equipos no se repite', function () {
    $servicio = $this->servicePriced($this->co->tenant, 50, 'Corte a la vez');
    $pro = $this->professional($this->co);

    $results = aLaVez(array_map(fn ($hora) => ($this->job)('POST', '/api/appointments', [
        'new_customer' => ['first_name' => 'Nueva', 'last_name' => 'Persona', 'phone' => '987111222'], 'service_id' => $servicio->id, 'professional_id' => $pro->id,
        'branch_id' => $this->co->branch->id, 'starts_at' => $this->at($this->co->tenant, $hora, 4),
    ]), ['11:00', '16:00']));

    expect(estados($results))->toBe([201, 409])
        ->and(collect($results)->firstWhere('status', 409)['body']['code'])->toBe('CUSTOMER_PHONE_TAKEN')
        ->and(DB::table('customers')->where('tenant_id', $this->co->tenant->id)->where('first_name', 'Nueva')->count())->toBe(1);
});
