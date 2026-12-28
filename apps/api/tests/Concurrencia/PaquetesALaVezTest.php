<?php

use App\Support\PackageSales;
use Database\Seeders\EssentialDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__ . '/helpers.php';

beforeEach(function () {
    if (!Schema::hasTable('business_types') || !DB::table('business_types')->exists()) {
        $this->artisan('migrate:fresh', ['--seed' => true, '--seeder' => EssentialDataSeeder::class, '--force' => true]);
    } else {
        $this->artisan('migrate', ['--force' => true]);
    }

    self::forgetCaches();
});

afterEach(function () {
    RefreshDatabaseState::$migrated = false;
});

it('cinco compras del mismo paquete a la vez crean una sola venta y un solo pago', function () {
    $co = $this->company();
    $servicio = $this->servicePriced($co->tenant, 50, 'Masaje de prueba');
    $this->professional($co, 'Ana Prueba');
    $clienta = $this->customer($co->tenant);
    $plan = $this->as($co->owner)->postJson('/api/package-plans', [
        'name' => 'Cuatro masajes', 'price' => 160, 'validity_days' => 90, 'booking_mode' => 'free', 'frequency' => 'weekly', 'professional_mode' => 'any',
        'late_policy' => 'lose', 'refund_policy' => 'unused_normal', 'sell_online' => true, 'items' => [['service_id' => $servicio->id, 'sessions' => 4]],
    ])->assertCreated()->json('id');

    $token = $clienta->createToken('auth_token')->plainTextToken;
    $job = ['method' => 'POST', 'uri' => "/api/portal/shop/packages/{$plan}", 'token' => $token, 'body' => ['branch_id' => $co->branch->id]];
    $results = aLaVez(array_fill(0, 5, $job));

    expect(estados($results))->toBe([200, 200, 200, 200, 201])
        ->and(collect($results)->pluck('body.token')->unique()->count())->toBe(1)
        ->and(DB::table('sales')->where('customer_id', $clienta->id)->where('notes', PackageSales::ONLINE_NOTE)->count())->toBe(1)
        ->and(DB::table('payment_links')->where('customer_id', $clienta->id)->count())->toBe(1);
});
