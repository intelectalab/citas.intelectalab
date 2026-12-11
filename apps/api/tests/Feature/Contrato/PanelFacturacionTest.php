<?php

use App\Support\PlanTransfers;
use App\Support\Subscriptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__ . '/plataforma-helpers.php';

beforeEach(function () {
    $this->co = $this->company(['plan' => self::PLAN_ESENCIAL]);
    $this->pagado = function (bool $tarjeta = false) {
        Subscriptions::forget($this->co->tenant->id);
        Subscriptions::latest($this->co->tenant->id)->update([
            'status' => 'active', 'trial_ends_at' => null, 'billing_cycle' => 'monthly',
            'starts_at' => now()->subDays(15), 'ends_at' => now()->addDays(15),
        ] + ($tarjeta ? ['external_provider' => 'simulated', 'external_subscription_id' => 'sim_card', 'card_status' => 'authorized', 'card_brand' => 'visa', 'card_last4' => '4242', 'card_authorized_at' => now()] : []));
        Subscriptions::forget($this->co->tenant->id);
    };
    $this->as($this->co->owner);
});

it('el plan de la empresa sigue el contrato en prueba, pagado y para quien no lo administra', function () {
    $this->assertContrato($this->getJson('/api/billing')->assertOk()->json(), 'facturacion', 'BillingPayload');

    ($this->pagado)(true);
    $plan = $this->getJson('/api/billing?sync=1')->assertOk()->json();
    expect($plan['billing']['card'])->not->toBeNull()->and($plan['plans'])->not->toBeEmpty();
    $this->assertContrato($plan, 'facturacion', 'BillingPayload');

    $this->as($this->staff($this->co, 'reception', $this->co->branch));
    $this->assertContrato($this->getJson('/api/billing')->assertOk()->json(), 'facturacion', 'BillingPayload');
});

it('pagar, guardar tarjeta y el pago simulado siguen el contrato', function () {
    $pago = $this->postJson('/api/billing/pay')->assertOk()->json();
    $this->assertContrato($pago, 'facturacion', 'BillingAction');
    $this->assertContrato($this->postJson('/api/billing/card')->assertOk()->json(), 'facturacion', 'BillingAction');

    $id = DB::table('plan_payments')->where('tenant_id', $this->co->tenant->id)->where('provider', 'simulated')->orderByDesc('created_at')->value('id');
    expect($id)->not->toBeNull();
    $this->assertContrato($this->getJson("/api/plan-payments/{$id}")->assertOk()->json(), 'facturacion', 'SimulatedPayment');
    $this->assertContrato($this->postJson("/api/plan-payments/{$id}/simulate", ['result' => 'approved'])->assertOk()->json(), 'facturacion', 'SimulatedResult');

    $this->assertContrato($this->postJson('/api/billing/cancel-card')->assertOk()->json(), 'facturacion', 'BillingPayload');
});

it('cambiar de plan, complementos y cupones siguen el contrato', function () {
    ($this->pagado)(true);
    $this->assertContrato($this->postJson('/api/billing/plan/preview', ['plan_id' => self::PLAN_PROFESIONAL, 'billing_cycle' => 'monthly'])->assertOk()->json(), 'facturacion', 'PlanPreview');
    $this->assertContrato($this->postJson('/api/billing/plan/preview', ['plan_id' => self::PLAN_ESENCIAL, 'billing_cycle' => 'yearly'])->assertOk()->json(), 'facturacion', 'PlanPreview');
    $this->assertContrato($this->postJson('/api/billing/plan', ['plan_id' => self::PLAN_PROFESIONAL, 'billing_cycle' => 'monthly'])->assertOk()->json(), 'facturacion', 'BillingAction');

    $this->postJson('/api/billing/plan', ['plan_id' => self::PLAN_ESENCIAL, 'billing_cycle' => 'monthly'])->assertOk();
    $conCambio = $this->getJson('/api/billing')->assertOk()->json();
    expect($conCambio['billing']['pending_plan'])->not->toBeNull();
    $this->assertContrato($conCambio, 'facturacion', 'BillingPayload');
    $this->assertContrato($this->postJson('/api/billing/plan/cancel')->assertOk()->json(), 'facturacion', 'BillingWithMessage');

    DB::table('saas_addons')->where('code', 'usuario-adicional')->update(['status' => 'active']);
    $extra = DB::table('saas_addons')->where('code', 'usuario-adicional')->value('id');
    $this->assertContrato($this->postJson('/api/billing/addons/preview', ['addon_id' => $extra, 'quantity' => 2])->assertOk()->json(), 'facturacion', 'AddonPreview');
    $this->assertContrato($this->postJson('/api/billing/addons', ['addon_id' => $extra, 'quantity' => 2])->assertOk()->json(), 'facturacion', 'BillingAction');
    $this->assertContrato($this->deleteJson("/api/billing/addons/{$extra}")->assertOk()->json(), 'facturacion', 'BillingWithMessage');
    $this->assertContrato($this->postJson("/api/billing/addons/{$extra}/keep")->assertOk()->json(), 'facturacion', 'BillingWithMessage');

    DB::table('saas_coupons')->insert(['id' => (string) Str::uuid(), 'code' => 'CONTRATO10', 'percent_off' => 10, 'months' => 3, 'max_uses' => 10, 'used' => 0, 'active' => true]);
    $cupon = $this->postJson('/api/billing/coupon', ['code' => 'CONTRATO10'])->assertOk()->json();
    expect($cupon['billing']['coupon'])->not->toBeNull();
    $this->assertContrato($cupon, 'facturacion', 'BillingWithMessage');
});

it('transferencias, datos de comprobante, baja y exportar siguen el contrato', function () {
    PlanTransfers::save(['enabled' => true, 'review_text' => '1 día hábil', 'accounts' => [['id' => 'bcp', 'type' => 'bank', 'bank' => 'BCP', 'holder' => 'Plataforma', 'account_number' => '123', 'currency' => 'PEN'], ['id' => 'yape', 'type' => 'yape', 'holder' => 'Plataforma', 'phone' => '987654321']]]);
    ($this->pagado)();

    $this->assertContrato($this->getJson('/api/billing/transfer')->assertOk()->json(), 'facturacion', 'TransferOptions');
    $voucher = 'data:image/png;base64,' . base64_encode("\x89PNG\r\n\x1a\n" . 'imagen');
    $enviado = $this->postJson('/api/billing/transfer', ['plan_id' => self::PLAN_ESENCIAL, 'billing_cycle' => 'yearly', 'method_id' => 'bcp', 'operation_number' => '777', 'paid_on' => now()->toDateString(), 'voucher' => $voucher])->assertOk()->json();
    expect($enviado['billing']['review'])->not->toBeNull();
    $this->assertContrato($enviado, 'facturacion', 'BillingWithMessage');
    $this->assertContrato($this->getJson('/api/billing/transfer')->assertOk()->json(), 'facturacion', 'TransferOptions');

    $this->assertContrato($this->putJson('/api/billing/details', ['doc_type' => 'factura', 'ruc' => '20601234567', 'business_name' => 'Mi Spa SAC', 'address' => 'Av. Larco 100'])->assertOk()->json(), 'facturacion', 'BillingDetailsSaved');

    $this->assertContrato($this->getJson('/api/billing/exports')->assertOk()->json(), 'facturacion', 'DataExportList');
    $this->assertContrato($this->postJson('/api/billing/exports')->assertStatus(202)->json(), 'facturacion', 'DataExportRequested');
    $this->assertContrato($this->getJson('/api/billing/export')->assertOk()->json(), 'facturacion', 'DataSheets');

    $baja = $this->postJson('/api/billing/cancel', ['reason' => 'price', 'confirm' => true])->assertOk()->json();
    expect($baja['billing']['cancellation']['scheduled'])->not->toBeNull();
    $this->assertContrato($baja, 'facturacion', 'BillingPayload');
    $this->assertContrato($this->postJson('/api/billing/resume')->assertOk()->json(), 'facturacion', 'BillingPayload');
});

it('el contrato de facturación está completo y sus rutas existen', function () {
    ctRutasDelContrato('facturacion');
});
