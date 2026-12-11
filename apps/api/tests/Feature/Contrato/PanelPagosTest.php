<?php

use App\Support\CustomerTransfers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    $this->co = $this->company();
    $this->servicio = $this->servicePriced($this->co->tenant, 80, 'Manicure');
    DB::table('services')->where('id', $this->servicio->id)->update(['duration_minutes' => 60, 'online_booking' => true, 'requires_deposit' => true, 'deposit_type' => 'percent', 'deposit_value' => 30]);
    $this->ana = $this->professional($this->co, 'Ana Torres');
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    CustomerTransfers::save($this->co->tenant->id, [
        'enabled'    => true,
        'accounts'   => [['bank' => 'BCP', 'holder' => 'Empresa SAC', 'account_number' => '191-1234567-0-11']],
        'yape_phone' => '987654321',
        'hold_hours' => 24,
    ]);
    Tests\TestCase::forgetCaches();

    $this->adelanto = fn (string $hora, $quien = null) => $this->as($quien ?? $this->clienta)->postJson('/api/portal/appointments', [
        'service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'professional_id' => $this->ana->id, 'starts_at' => $this->at($this->co->tenant, $hora),
    ])->assertStatus(202)->json('deposit.token');
});

it('la página pública del pago sigue el contrato al verla, consultarla, pagarla de prueba y marcar la conversión', function () {
    $token = ($this->adelanto)('10:00');

    $vista = $this->getJson("/api/pay/{$token}")->assertOk()->json();
    expect($vista['transfer']['methods'])->toHaveCount(2)->and($vista['booking'])->not->toBeNull();
    $this->assertContrato($vista, 'pagos', 'PublicPaymentLink');
    $this->assertContrato($this->postJson("/api/pay/{$token}/check")->assertOk()->json(), 'pagos', 'PublicPaymentLink');

    $pago = $this->postJson("/api/pay/{$token}/simulate", ['result' => 'approved'])->assertOk()->json();
    $this->assertContrato($pago, 'pagos', 'PaymentAttempt');
    $this->assertContrato($this->postJson("/api/pay/{$token}/conversion")->assertOk()->json(), 'pagos', 'ConversionMark');
});

it('subir, aprobar y rechazar comprobantes siguen el contrato', function () {
    $foto = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
    $enviar = fn (string $token, string $metodo) => $this->postJson("/api/pay/{$token}/voucher", [
        'method_id' => $metodo, 'operation_number' => '12345678', 'paid_on' => now()->format('Y-m-d'), 'voucher' => $foto,
    ])->assertOk()->json();

    $uno = ($this->adelanto)('10:00');
    $dos = ($this->adelanto)('12:00', $this->customer($this->co->tenant, 'Marta', 'Quispe'));
    $this->assertContrato($enviar($uno, 'yape'), 'pagos', 'VoucherSubmitted');
    $this->assertContrato($enviar($dos, CustomerTransfers::config($this->co->tenant->id)['accounts'][0]['id']), 'pagos', 'VoucherSubmitted');

    $this->as($this->co->owner);
    $lista = $this->getJson('/api/payment-vouchers')->assertOk()->json();
    expect($lista['vouchers'])->toHaveCount(2);
    $this->assertContrato($lista, 'pagos', 'PaymentVouchersData');

    [$a, $b] = array_column($lista['vouchers'], 'id');
    $this->assertContrato($this->postJson("/api/payment-vouchers/{$a}/approve")->assertOk()->json(), 'pagos', 'PaymentVoucherResult');
    $this->assertContrato($this->postJson("/api/payment-vouchers/{$b}/reject", ['reason' => 'No encontramos el abono en la cuenta.'])->assertOk()->json(), 'pagos', 'PaymentVoucherResult');
    $this->assertContrato($this->getJson('/api/payment-vouchers', ['status' => 'all'])->assertOk()->json(), 'pagos', 'PaymentVouchersData');
    $this->assertContrato($this->getJson("/api/pay/{$dos}")->assertOk()->json(), 'pagos', 'PublicPaymentLink');
});

it('el contrato de pagos está completo y sus rutas existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/pagos.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});
