<?php

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->as($this->co->owner);
});

it('crear, cambiar, listar y borrar cupones siguen el contrato', function () {
    $cupon = $this->postJson('/api/coupons', ['code' => 'verano10', 'description' => 'Verano', 'discount_type' => 'percent', 'discount_value' => 10, 'max_uses' => 50, 'starts_on' => now()->format('Y-m-d'), 'ends_on' => now()->addMonth()->format('Y-m-d')])->assertCreated()->json();
    $this->assertContrato($cupon, 'cupones', 'Coupon');

    $simple = $this->postJson('/api/coupons', ['code' => 'FIJO5', 'discount_type' => 'amount', 'discount_value' => 5])->assertCreated()->json();
    $this->assertContrato($simple, 'cupones', 'Coupon');

    $this->assertContrato($this->putJson("/api/coupons/{$cupon['id']}", ['code' => 'VERANO15', 'discount_type' => 'percent', 'discount_value' => 15, 'min_purchase' => 50, 'status' => 'inactive'])->assertOk()->json(), 'cupones', 'Coupon');

    $lista = $this->getJson('/api/coupons')->assertOk()->json();
    expect($lista['coupons'])->toHaveCount(2);
    $this->assertContrato($lista, 'cupones', 'CouponsList');

    $this->assertContrato($this->deleteJson("/api/coupons/{$simple['id']}")->assertOk()->json(), 'cupones', 'CouponDeleted');
    expect(DB::table('coupons')->where('id', $simple['id'])->exists())->toBeFalse();
});

it('el contrato de cupones está completo y sus rutas existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/cupones.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});
