<?php

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    $this->amiga = $this->customer($this->co->tenant, 'Rosa', 'Quispe');
    $this->as($this->co->owner);

    $this->tarjeta = function () {
        $this->postJson('/api/loyalty/gift-cards', ['reason' => 'Motivo de prueba', 'initial_amount' => 100, 'purchaser_customer_id' => $this->clienta->id, 'recipient_customer_id' => $this->amiga->id])->assertOk();

        return DB::table('gift_cards')->where('tenant_id', $this->co->tenant->id)->orderByDesc('created_at')->first();
    };
});

it('el tablero de fidelización sigue el contrato con puntos, gift cards y referidos', function () {
    $this->postJson('/api/loyalty/points/adjust', ['customer_id' => $this->clienta->id, 'type' => 'earn', 'points' => 40, 'reason' => 'Bienvenida'])->assertOk();
    $gc = ($this->tarjeta)();
    $this->postJson("/api/loyalty/gift-cards/{$gc->id}/redeem", ['amount' => 30])->assertOk();
    $this->postJson('/api/loyalty/referrals', ['referrer_id' => $this->clienta->id, 'referred_id' => $this->amiga->id, 'bonus_points' => 20])->assertOk();

    $tablero = $this->getJson('/api/loyalty')->assertOk()->json();

    expect($tablero['point_movements'])->not->toBeEmpty()
        ->and($tablero['gift_cards'])->toHaveCount(1)
        ->and($tablero['gift_card_movements'])->toHaveCount(2)
        ->and($tablero['referrals'])->toHaveCount(1)
        ->and($tablero['tiers'])->not->toBeEmpty();
    $this->assertContrato($tablero, 'fidelizacion', 'LoyaltyBoardData');
});

it('ajustar puntos y registrar un referido siguen el contrato', function () {
    $this->assertContrato(
        $this->postJson('/api/loyalty/points/adjust', ['customer_id' => $this->clienta->id, 'type' => 'adjust', 'direction' => 'add', 'points' => 15, 'reason' => 'Compensación'])->assertOk()->json(),
        'fidelizacion',
        'LoyaltyBoardData',
    );

    $respuesta = $this->postJson('/api/loyalty/referrals', ['referrer_id' => $this->clienta->id, 'referred_id' => $this->amiga->id, 'bonus_points' => 20])->assertOk();

    expect($respuesta->headers->get('X-Referral-Credited'))->toBeIn(['0', '1']);
    $this->assertContrato($respuesta->json(), 'fidelizacion', 'LoyaltyBoardData');
});

it('emitir, usar, ampliar y anular una gift card siguen el contrato', function () {
    $this->assertContrato($this->postJson('/api/loyalty/gift-cards', ['reason' => 'Motivo de prueba', 'initial_amount' => 50, 'recipient_name' => 'Para mamá'])->assertOk()->json(), 'fidelizacion', 'LoyaltyBoardData');
    $gc = ($this->tarjeta)();

    $this->assertContrato($this->postJson("/api/loyalty/gift-cards/{$gc->id}/redeem", ['amount' => 20])->assertOk()->json(), 'fidelizacion', 'LoyaltyBoardData');
    $this->assertContrato($this->postJson("/api/loyalty/gift-cards/{$gc->id}/extend", ['days' => 30, 'reason' => 'Viajó'])->assertOk()->json(), 'fidelizacion', 'LoyaltyBoardData');
    $this->assertContrato($this->postJson("/api/loyalty/gift-cards/{$gc->id}/cancel", ['reason' => 'Se emitió por error'])->assertOk()->json(), 'fidelizacion', 'LoyaltyBoardData');
});

it('el contrato de fidelización está completo y sus rutas existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/fidelizacion.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});
