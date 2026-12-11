<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->setRules($this->co->tenant, ['pos.pay_before_service' => false]);
    $this->clienta = $this->customer($this->co->tenant);
    $this->servicio = $this->servicePriced($this->co->tenant, 100, 'Corte de prueba');
    $this->ana = $this->professional($this->co, 'Ana Estilista');
    $this->ultimo = fn () => DB::table('currency_changes')->where('tenant_id', $this->co->tenant->id)->orderByDesc('created_at')->first();
});

it('convierte los precios del catálogo con vista previa y lo puede deshacer', function () {
    $paquete = (string) Str::uuid();
    DB::table('package_plans')->insert(['id' => $paquete, 'tenant_id' => $this->co->tenant->id, 'name' => 'Diez cortes', 'price' => 370, 'currency' => 'PEN', 'created_at' => now(), 'updated_at' => now()]);
    $cupon = (string) Str::uuid();
    DB::table('coupons')->insert(['id' => $cupon, 'tenant_id' => $this->co->tenant->id, 'code' => 'MENOS37', 'discount_type' => 'amount', 'discount_value' => 37, 'min_purchase' => 74, 'created_at' => now(), 'updated_at' => now()]);
    $porcentaje = (string) Str::uuid();
    DB::table('coupons')->insert(['id' => $porcentaje, 'tenant_id' => $this->co->tenant->id, 'code' => 'DIEZ', 'discount_type' => 'percent', 'discount_value' => 10, 'created_at' => now(), 'updated_at' => now()]);

    $this->as($this->co->owner)->putJson('/api/currency', ['code' => 'USD'])->assertOk();

    $vista = $this->postJson('/api/currency/catalog/preview', ['from' => 'PEN', 'rate' => 3.7, 'direction' => 'to_from', 'groups' => ['services', 'packages', 'coupons']])->assertOk()->json();
    expect(collect($vista['groups'])->firstWhere('key', 'packages')['count'])->toBe(1)
        ->and(collect($vista['groups'])->firstWhere('key', 'coupons')['count'])->toBe(1);
    expect(DB::table('services')->where('id', $this->servicio->id)->value('price'))->toEqual('100.00');

    $this->postJson('/api/currency/catalog', ['from' => 'PEN', 'rate' => 3.7, 'direction' => 'to_from', 'groups' => ['services', 'packages', 'coupons']])->assertOk();

    expect(money(DB::table('services')->where('id', $this->servicio->id)->value('price')))->toBe(27.03);
    $p = DB::table('package_plans')->where('id', $paquete)->first();
    expect(money($p->price))->toBe(100.0)->and(trim($p->currency))->toBe('USD');
    $c = DB::table('coupons')->where('id', $cupon)->first();
    expect(money($c->discount_value))->toBe(10.0)->and(money($c->min_purchase))->toBe(20.0);
    expect(money(DB::table('coupons')->where('id', $porcentaje)->value('discount_value')))->toBe(10.0);

    $cambio = ($this->ultimo)();
    expect($cambio->kind)->toBe('catalog');
    expect(DB::table('audit_events')->where('tenant_id', $this->co->tenant->id)->where('action', 'currency.catalog_converted')->exists())->toBeTrue();

    DB::table('coupons')->where('id', $cupon)->update(['discount_value' => 12]);

    $datos = $this->getJson('/api/currency')->assertOk()->json();
    $fila = collect($datos['history'])->firstWhere('id', $cambio->id);
    expect($fila['can_undo'])->toBeTrue()->and($fila['undo_note'])->toContain('1 cupón');

    $this->postJson("/api/currency/changes/{$cambio->id}/undo")->assertOk();

    expect(money(DB::table('services')->where('id', $this->servicio->id)->value('price')))->toBe(100.0);
    $p = DB::table('package_plans')->where('id', $paquete)->first();
    expect(money($p->price))->toBe(370.0)->and(trim($p->currency))->toBe('PEN');
    expect(money(DB::table('coupons')->where('id', $cupon)->value('discount_value')))->toBe(12.0);
    expect(DB::table('currency_changes')->where('id', $cambio->id)->value('reverted_at'))->not->toBeNull();
    expect(DB::table('audit_events')->where('tenant_id', $this->co->tenant->id)->where('action', 'currency.change_undone')->exists())->toBeTrue();

    $this->postJson("/api/currency/changes/{$cambio->id}/undo")->assertStatus(422);
});

it('deshace un cambio de registros anteriores y lo bloquea si después se cobró', function () {
    $cita = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant))->assertCreated()->json();
    $this->as($this->co->owner)->putJson('/api/currency', ['code' => 'USD'])->assertOk();

    $this->postJson('/api/currency/records', ['from' => 'PEN', 'kind' => 'convert', 'rate' => 4, 'direction' => 'to_from'])->assertOk();
    $a = DB::table('appointments')->where('id', $cita['id'])->first();
    expect(trim($a->currency))->toBe('USD')->and(money($a->price))->toBe(25.0);

    $cambio = ($this->ultimo)();
    $this->postJson("/api/currency/changes/{$cambio->id}/undo")->assertOk();
    $a = DB::table('appointments')->where('id', $cita['id'])->first();
    expect(trim($a->currency))->toBe('PEN')->and(money($a->price))->toBe(100.0);

    $this->postJson('/api/currency/records', ['from' => 'PEN', 'kind' => 'convert', 'rate' => 4, 'direction' => 'to_from'])->assertOk();
    $otro = ($this->ultimo)();
    DB::table('appointments')->where('id', $cita['id'])->update(['price' => 30]);

    $fila = collect($this->getJson('/api/currency')->json('history'))->firstWhere('id', $otro->id);
    expect($fila['can_undo'])->toBeFalse()->and($fila['undo_note'])->toContain('1 cita');
    $this->postJson("/api/currency/changes/{$otro->id}/undo")->assertStatus(422);
    expect(money(DB::table('appointments')->where('id', $cita['id'])->value('price')))->toBe(30.0);
});

it('deshace el cambio de la moneda de la empresa', function () {
    $this->as($this->co->owner)->putJson('/api/currency', ['code' => 'USD'])->assertOk();
    $cambio = ($this->ultimo)();

    $this->postJson("/api/currency/changes/{$cambio->id}/undo")->assertOk()->assertJsonPath('current.code', 'PEN');
    expect(DB::table('currency_changes')->where('id', $cambio->id)->value('reverted_at'))->not->toBeNull();
});

it('la moneda y sus cambios siguen el contrato', function () {
    $this->as($this->co->owner)->putJson('/api/currency', ['code' => 'USD'])->assertOk();
    $this->assertContrato($this->postJson('/api/currency/catalog/preview', ['from' => 'PEN', 'rate' => 3.7])->assertOk()->json(), 'configuracion', 'CurrencyCatalogPreview');
    $this->assertContrato($this->postJson('/api/currency/catalog', ['from' => 'PEN', 'rate' => 3.7, 'groups' => ['services']])->assertOk()->json(), 'configuracion', 'CurrencyApplied');
    $datos = $this->getJson('/api/currency')->assertOk()->json();
    $this->assertContrato($datos, 'configuracion', 'CurrencyData');
    $this->assertContrato($this->postJson("/api/currency/changes/{$datos['history'][0]['id']}/undo")->assertOk()->json(), 'configuracion', 'CurrencyUndone');
});

it('cada sede puede tener su propio QR de Yape y si no usa el de la empresa', function () {
    $dos = $this->branch($this->co, 'Sede Miraflores');
    $img = 'data:image/png;base64,iVBORw0KGgo=';

    $this->as($this->co->owner)->putJson('/api/payment-qr/yape', ['image' => $img, 'holder' => 'Empresa'])->assertOk();
    $guardado = $this->putJson('/api/payment-qr/yape', ['image' => $img, 'holder' => 'Miraflores', 'branch_id' => $dos->id])->assertOk()->json();
    $this->assertContrato($guardado, 'canales', 'PaymentQrSaved');
    expect($guardado['qr']['yape']['holder'])->toBe('Empresa')->and($guardado['qr_branches'])->toHaveCount(1);

    expect(\App\Http\Controllers\Api\PaymentController::qrCodes($this->co->tenant->id, $dos->id)['yape']['holder'])->toBe('Miraflores')
        ->and(\App\Http\Controllers\Api\PaymentController::qrCodes($this->co->tenant->id, $this->co->branch->id)['yape']['holder'])->toBe('Empresa');

    $this->assertContrato($this->getJson('/api/integrations')->assertOk()->json(), 'canales', 'CompanyIntegrations');

    $this->deleteJson("/api/payment-qr/yape?branch_id={$dos->id}")->assertOk()->assertJsonCount(0, 'qr_branches');
    expect(\App\Http\Controllers\Api\PaymentController::qrCodes($this->co->tenant->id, $dos->id)['yape']['holder'])->toBe('Empresa');
});

it('concilia los pagos con tarjeta y guarda la comisión para mostrar el neto', function () {
    $this->openCash($this->co);
    $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->servicio->id]], ['customer_id' => $this->clienta->id]);
    $this->pay($this->co, $venta['id'], ['method' => 'card', 'amount' => (float) $this->sale($venta['id'])->total])->assertSuccessful();
    $pago = DB::table('payments')->where('sale_id', $venta['id'])->first();

    $lista = $this->as($this->co->owner)->getJson('/api/cash/reconciliation')->assertOk()->json();
    $this->assertContrato($lista, 'ventas', 'Reconciliation');
    expect(collect($lista['payments'])->pluck('id'))->toContain($pago->id);

    $total = (float) $pago->amount;
    $this->assertContrato($this->postJson('/api/cash/reconciliation', ['payment_ids' => [$pago->id], 'received' => $total - 4.2, 'fee' => 4.2, 'note' => 'Abono del POS'])->assertOk()->json(), 'ventas', 'ReconciliationSaved');

    $fila = collect($this->getJson('/api/cash/reconciliation?status=reconciled')->json('payments'))->firstWhere('id', $pago->id);
    expect($fila['fee'])->toEqual(4.2)->and($fila['net'])->toEqual(round($total - 4.2, 2))->and($fila['difference'])->toEqual(0);

    $this->postJson('/api/cash/reconciliation/undo', ['payment_ids' => [$pago->id]])->assertOk();
    expect(DB::table('payments')->where('id', $pago->id)->value('reconciled_at'))->toBeNull();

    $this->postJson('/api/cash/reconciliation', ['payment_ids' => [$pago->id], 'received' => $total - 1])->assertOk();
    $fila = collect($this->getJson('/api/cash/reconciliation?status=difference')->json('payments'))->firstWhere('id', $pago->id);
    expect($fila['difference'])->toEqual(3.2);

    $cajera = $this->staff($this->co, 'cashier');
    $this->as($cajera)->postJson('/api/cash/reconciliation/undo', ['payment_ids' => [$pago->id]])->assertForbidden();
});

it('lee la comisión que informa la pasarela', function () {
    expect(\App\Support\Payments\MercadoPagoPaymentProvider::fee(['transactions' => ['payments' => [['fee_details' => [['amount' => 3.5], ['amount' => 0.63]]]]]], 100))->toBe(4.13)
        ->and(\App\Support\Payments\MercadoPagoPaymentProvider::fee(['transaction_details' => ['net_received_amount' => 95.8]], 100))->toBe(4.2)
        ->and(\App\Support\Payments\MercadoPagoPaymentProvider::fee(['status' => 'processed'], 100))->toBeNull()
        ->and(\App\Support\Payments\CulqiPaymentProvider::fee(['amount' => 10000, 'total_fee' => 420]))->toBe(4.2)
        ->and(\App\Support\Payments\CulqiPaymentProvider::fee(['amount' => 10000]))->toBeNull();
});

it('separa por moneda lo vendido en los reportes y en el inicio', function () {
    $this->openCash($this->co);
    $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->servicio->id]], ['customer_id' => $this->clienta->id]);
    $this->pay($this->co, $venta['id'], ['method' => 'cash', 'amount' => (float) $this->sale($venta['id'])->total])->assertSuccessful();
    DB::table('sales')->where('id', $venta['id'])->update(['currency' => 'USD']);
    DB::table('payments')->where('sale_id', $venta['id'])->update(['currency' => 'USD']);
    DB::table('currency_changes')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'kind' => 'catalog', 'from_currency' => 'USD', 'to_currency' => 'PEN', 'exchange_rate' => 3.7, 'counts' => '{}', 'excluded' => 0, 'created_at' => now()]);

    $reporte = $this->as($this->co->owner)->getJson('/api/reports?tab=sales&period=30')->assertOk()->json();
    $this->assertContrato($reporte, 'reportes', 'ReportData');
    $usd = collect($reporte['data']['by_currency'])->firstWhere('code', 'USD');
    expect($usd['sales'])->toBe(1)->and($usd['equivalent'])->toEqual(round($usd['income'] * 3.7, 2));
    expect(collect($reporte['data']['by_currency'])->firstWhere('code', 'PEN')['main'])->toBeTrue();

    $inicio = $this->getJson('/api/dashboard')->assertOk()->json('month.other_currencies');
    expect($inicio)->toHaveCount(1)->and($inicio[0]['code'])->toBe('USD');
});
