<?php

use App\Http\Controllers\Api\ImpersonationController;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Support\MessageWallet;
use App\Support\PlanBilling;
use App\Support\PlanInvoices;
use App\Support\PlanTransfers;
use App\Support\Subscriptions;
use App\Support\WalletTopups;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__ . '/helpers.php';

function recSub(string $tenantId): Subscription
{
    Subscriptions::forget($tenantId);

    return Subscriptions::latest($tenantId);
}

function recCard(string $tenantId, string $provider = 'simulated', string $last4 = '4242'): void
{
    recSub($tenantId)->update([
        'external_provider' => $provider, 'external_subscription_id' => $provider === 'culqi' ? 'crd_test_1' : 'sim_card',
        'card_status' => 'authorized', 'card_brand' => 'visa', 'card_last4' => $last4, 'card_authorized_at' => now(),
    ]);
    Subscriptions::forget($tenantId);
}

function recGateway(string $provider): void
{
    DB::table('platform_integrations')->insert([
        'id' => (string) Str::uuid(), 'kind' => 'payments', 'provider' => $provider, 'mode' => 'sandbox',
        'credentials' => Crypt::encryptString(json_encode(['public_key' => 'pk_test_x', 'secret_key' => 'sk_test_x'])), 'settings' => json_encode(['currency' => 'PEN']),
        'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);
    Tests\TestCase::forgetCaches();
}

function recPost(object $test, object $user, array $body, ?string $key = null)
{
    return (fn () => $this->as($user)->postJson('/api/wallet/topups', $body, ['Idempotency-Key' => $key ?? (string) Str::uuid()]))->call($test);
}

function recFoto(string $tenantId): array
{
    $sub = DB::table('subscriptions')->where('tenant_id', $tenantId)->first();

    return [
        'plan' => [$sub->plan_id, $sub->status, $sub->starts_at, $sub->ends_at, $sub->trial_ends_at, $sub->billing_cycle, $sub->last_charge_failed_at, $sub->grace_extra_days, $sub->pending_plan_id],
        'lead' => DB::table('web_leads')->where('tenant_id', $tenantId)->first(['stage', 'paid_at']),
        'mora' => DB::table('saas_dunning_attempts')->where('tenant_id', $tenantId)->count(),
        'eventos' => DB::table('saas_events')->where('tenant_id', $tenantId)->count(),
    ];
}

beforeEach(function () {
    Storage::fake('local');
    saldoOn();
    $this->co = $this->company();
    $this->tenantId = $this->co->tenant->id;
    recSub($this->tenantId)->update(['status' => 'active', 'starts_at' => now()->subDays(10), 'ends_at' => now()->addDays(20), 'trial_ends_at' => null]);
    DB::table('web_leads')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId, 'name' => 'Interesada', 'email' => 'lead@prueba.test', 'source' => 'web', 'stage' => 'trial', 'created_at' => now(), 'updated_at' => now()]);
    PlanTransfers::save(['enabled' => true, 'review_text' => '1 día hábil', 'accounts' => [
        ['id' => 'yape', 'type' => 'yape', 'holder' => 'Plataforma', 'phone' => '999888777'],
        ['id' => 'usd', 'type' => 'bank', 'bank' => 'BCP', 'holder' => 'Plataforma', 'account_number' => '123', 'currency' => 'USD'],
    ]]);
    $this->foto = recFoto($this->tenantId);
    $this->voucher = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
});

it('con el interruptor apagado la pantalla no existe', function () {
    saldoOn(false);
    $this->as($this->co->owner)->getJson('/api/wallet')->assertNotFound();
    recPost($this, $this->co->owner, ['amount' => 20, 'method' => 'link'])->assertNotFound();
    expect(DB::table('plan_payments')->count())->toBe(0);
});

it('una recarga por enlace suma al saldo una sola vez y no mueve el plan ni la etapa del interesado', function () {
    $made = recPost($this, $this->co->owner, ['amount' => '50', 'method' => 'link'])->assertCreated()->json();
    expect($made['status'])->toBe('pending')->and($made['checkout_url'])->toContain('/plan-pago/');
    PlanBilling::simulate($made['payment_id'], 'approved');
    PlanBilling::simulate($made['payment_id'], 'approved');

    expect((string) saldoWallet($this->tenantId)->balance)->toBe('50.0000')
        ->and(recFoto($this->tenantId))->toEqual($this->foto)
        ->and(DB::table('message_wallet_moves')->where('tenant_id', $this->tenantId)->count())->toBe(1);
    saldoCuadra($this->tenantId);

    $invoice = SubscriptionInvoice::where('tenant_id', $this->tenantId)->where('billing_reason', 'topup')->sole();
    expect($invoice->period_end)->toBeNull()->and(PlanInvoices::document($invoice)['lines'][0]['description'])->toBe('Saldo para mensajes')
        ->and($invoice->doc_type)->not->toBeNull()->and((float) $invoice->tax)->toBe(7.63)
        ->and(\App\Support\PlanReceipts::pdf($invoice))->toStartWith('%PDF');
});

it('con la tarjeta guardada cobra una vez aunque se repita la misma petición', function () {
    recPost($this, $this->co->owner, ['amount' => 20, 'method' => 'card'])->assertStatus(422)->assertJsonValidationErrors('method');
    recCard($this->tenantId);
    $foto = recFoto($this->tenantId);
    $key = (string) Str::uuid();
    recPost($this, $this->co->owner, ['amount' => 20, 'method' => 'card'], $key)->assertCreated()->assertJsonPath('status', 'paid');
    recPost($this, $this->co->owner, ['amount' => 20, 'method' => 'card'], $key)->assertCreated();

    expect((string) saldoWallet($this->tenantId)->balance)->toBe('20.0000')->and(recFoto($this->tenantId))->toEqual($foto);
    saldoCuadra($this->tenantId);
    $this->as($this->co->owner)->postJson('/api/wallet/topups', ['amount' => 20, 'method' => 'card'])->assertStatus(400)->assertJsonPath('code', 'IDEMPOTENCY_KEY_REQUIRED');
});

it('una recarga por Yape espera revisión, no bloquea el comprobante del plan y no alarga nada', function () {
    $datos = ['amount' => 100, 'method' => 'transfer', 'method_id' => 'yape', 'operation_number' => '000123', 'paid_on' => now()->toDateString(), 'voucher' => $this->voucher];
    recPost($this, $this->co->owner, ['method_id' => 'usd'] + $datos)->assertStatus(422)->assertJsonValidationErrors('method_id');
    $made = recPost($this, $this->co->owner, $datos)->assertCreated()->assertJsonPath('status', 'review')->json();
    recPost($this, $this->co->owner, ['operation_number' => '9'] + $datos)->assertStatus(422)->assertJsonValidationErrors('voucher');
    $sub = recSub($this->tenantId);
    expect(PlanTransfers::pendingFor($sub->id))->toBeNull()->and(PlanTransfers::pendingFor($sub->id, true)->id)->toBe($made['payment_id'])
        ->and(DB::table('message_wallet_moves')->count())->toBe(0);

    $admin = saldoAdmin();
    $row = PlanTransfers::present(DB::table('plan_payments')->where('id', $made['payment_id'])->first(), true);
    expect($row['topup'])->toBeTrue()->and($row)->not->toHaveKey('period');
    $this->as($admin)->postJson("/api/admin/billing/transfers/{$made['payment_id']}/approve")->assertOk();
    $this->as($admin)->postJson("/api/admin/billing/transfers/{$made['payment_id']}/approve")->assertStatus(422);

    expect((string) saldoWallet($this->tenantId)->balance)->toBe('100.0000')->and(recFoto($this->tenantId))->toEqual($this->foto);
    saldoCuadra($this->tenantId);
    recPost($this, $this->co->owner, $datos)->assertStatus(422)->assertJsonValidationErrors('operation_number');
});

it('rechazar un comprobante de recarga no toca el plan ni aparece como pago rechazado del plan', function () {
    $made = recPost($this, $this->co->owner, ['amount' => 100, 'method' => 'transfer', 'method_id' => 'yape', 'operation_number' => '77', 'paid_on' => now()->toDateString(), 'voucher' => $this->voucher])->assertCreated()->json();
    PlanTransfers::reject($made['payment_id'], saldoAdmin(), 'No vemos el depósito.');
    expect(PlanTransfers::lastRejected(recSub($this->tenantId)->id))->toBeNull()
        ->and(recFoto($this->tenantId))->toEqual($this->foto)
        ->and(DB::table('user_notifications')->where('type', 'wallet.topup_failed')->exists())->toBeTrue();
    $this->as($this->co->owner)->getJson('/api/wallet')->assertOk()->assertJsonPath('topups.0.status', 'rejected')->assertJsonPath('balance', '0.0000');
});

it('un aviso repetido de Culqi acredita una vez, también si el cobro había quedado sin respuesta', function () {
    recGateway('culqi');
    $made = recPost($this, $this->co->owner, ['amount' => 50, 'method' => 'link'])->assertCreated()->json();
    expect($made['culqi']['description'])->toContain('Saldo para correos');
    DB::table('plan_payments')->where('id', $made['payment_id'])->update(['status' => 'failed']);
    recSub($this->tenantId)->update(['last_charge_failed_at' => now()]);
    $falla = recFoto($this->tenantId);
    Http::fake(fn (HttpRequest $request) => Http::response(['object' => 'charge', 'id' => 'chr_test_9', 'amount' => 5000, 'outcome' => ['type' => 'venta_exitosa'], 'metadata' => ['plan_payment' => $made['payment_id']]]));
    $aviso = fn () => PlanBilling::webhook(\Illuminate\Http\Request::create('/x', 'POST', ['type' => 'charge.creation.succeeded', 'data' => json_encode(['object' => 'charge', 'id' => 'chr_test_9'])]), 'culqi');

    expect($aviso()['status'])->toBe('reconciled')->and($aviso()['status'])->toBe('already_paid')
        ->and((string) saldoWallet($this->tenantId)->balance)->toBe('50.0000')
        ->and(recFoto($this->tenantId))->toEqual($falla);
    saldoCuadra($this->tenantId);
});

it('paga con Culqi desde la pantalla del saldo', function () {
    recGateway('culqi');
    $made = recPost($this, $this->co->owner, ['amount' => 20, 'method' => 'link'])->assertCreated()->json();
    Http::fake(fn () => Http::response(['object' => 'charge', 'id' => 'chr_test_1', 'outcome' => ['type' => 'venta_exitosa']], 201));
    $this->as($this->co->owner)->postJson("/api/wallet/topups/{$made['payment_id']}/confirm", ['token' => 'tkn_test_1'])->assertOk()->assertJsonPath('status', 'paid')
        ->assertJsonPath('message', 'Pago confirmado: sumamos la recarga a tu saldo.');
    $this->as($this->co->owner)->getJson('/api/wallet')->assertOk()->assertJsonPath('topups.0.payment_id', $made['payment_id'])->assertJsonPath('topups.0.status', 'paid');
    expect((string) saldoWallet($this->tenantId)->balance)->toBe('20.0000')->and(recFoto($this->tenantId))->toEqual($this->foto);
});

it('la recarga automática está apagada, respeta el tope del mes y no repite', function () {
    recCard($this->tenantId);
    expect((bool) MessageWallet::of($this->tenantId)->auto_topup)->toBeFalse()->and(WalletTopups::autoTopup())->toBe(0);
    $this->as($this->co->owner)->putJson('/api/wallet/settings', ['auto_topup' => true])->assertStatus(422);
    $this->as($this->co->owner)->putJson('/api/wallet/settings', ['auto_topup' => true, 'auto_below' => 5, 'auto_amount' => 20, 'auto_month_max' => 10])->assertStatus(422)->assertJsonValidationErrors('auto_month_max');
    $this->as($this->co->owner)->putJson('/api/wallet/settings', ['auto_topup' => true, 'auto_below' => 30, 'auto_amount' => 20, 'auto_month_max' => 40])->assertOk()->assertJsonPath('auto_topup', true);

    expect(WalletTopups::autoTopup())->toBe(1)->and(WalletTopups::autoTopup())->toBe(1)->and(WalletTopups::autoTopup())->toBe(0)
        ->and((string) saldoWallet($this->tenantId)->balance)->toBe('40.0000');
    DB::table('message_wallets')->update(['auto_below' => 50]);
    expect(WalletTopups::autoTopup())->toBe(0)->and(WalletTopups::autoTopup())->toBe(0)
        ->and(DB::table('user_notifications')->where('title', 'like', 'Llegaste al tope%')->count())->toBe(1);
    saldoCuadra($this->tenantId);
});

it('si falla la recarga automática lo intenta una vez, se apaga y no toca el plan ni la cobranza', function () {
    recCard($this->tenantId, 'simulated', PlanBilling::SIMULATED_NO_FUNDS);
    MessageWallet::settings(MessageWallet::of($this->tenantId)->tenant_id, ['auto_topup' => true, 'auto_below' => 5, 'auto_amount' => 20, 'auto_month_max' => 100]);
    $foto = recFoto($this->tenantId);

    expect(WalletTopups::autoTopup())->toBe(0)->and(WalletTopups::autoTopup())->toBe(0)
        ->and(DB::table('plan_payments')->where('intent', 'topup')->count())->toBe(1)
        ->and((bool) saldoWallet($this->tenantId)->auto_topup)->toBeFalse()
        ->and(recFoto($this->tenantId))->toEqual($foto)
        ->and(DB::table('user_notifications')->where('type', 'subscription.charge_failed')->count())->toBe(0)
        ->and(DB::table('user_notifications')->where('type', 'wallet.topup_failed')->count())->toBe(1);
    $this->artisan('billing:dunning')->assertSuccessful();
    expect(recFoto($this->tenantId)['mora'])->toBe(0);
});

it('pagar el plan o quitar la tarjeta no anula una recarga pendiente, y una recarga no anula el pago del plan', function () {
    $topup = recPost($this, $this->co->owner, ['amount' => 20, 'method' => 'link'])->assertCreated()->json();
    $sub = recSub($this->tenantId);
    PlanBilling::pay($sub, $this->co->owner, $sub->plan, 'monthly');
    $otra = recPost($this, $this->co->owner, ['amount' => 50, 'method' => 'link'])->assertCreated()->json();
    expect(DB::table('plan_payments')->where('status', 'pending')->count())->toBe(3);
    PlanBilling::cancelCard(recSub($this->tenantId));
    expect(DB::table('plan_payments')->whereIn('id', [$topup['payment_id'], $otra['payment_id']])->where('status', 'pending')->count())->toBe(2);
});

it('valida el monto y no deja recargar a soporte, sin permiso o en solo lectura', function () {
    foreach ([19, 2001, '20.555', 'abc', -5] as $amount) {
        recPost($this, $this->co->owner, ['amount' => $amount, 'method' => 'link'])->assertStatus(422)->assertJsonValidationErrors('amount');
    }

    $token = $this->co->owner->createToken(ImpersonationController::TOKEN_PREFIX . saldoAdmin()->id, ['*'])->plainTextToken;
    self::forgetCaches();
    app('auth')->forgetGuards();
    $this->withToken($token)->postJson('/api/wallet/topups', ['amount' => 20, 'method' => 'link'], ['Idempotency-Key' => (string) Str::uuid()])->assertForbidden();
    $this->withToken($token)->putJson('/api/wallet/settings', ['low_alert_at' => 1])->assertForbidden();
    $this->flushHeaders();

    recSub($this->tenantId)->update(['ends_at' => now()->subDays(60)]);
    expect(recPost($this, $this->co->owner, ['amount' => 20, 'method' => 'link'])->status())->toBeIn([422, 423])
        ->and(DB::table('plan_payments')->count())->toBe(0);
});

it('muestra los movimientos por páginas y los filtra por fecha', function () {
    foreach (range(1, 3) as $i) {
        saldoCredit($this->tenantId, (string) $i);
    }

    $primera = $this->as($this->co->owner)->getJson('/api/wallet/moves?limit=2')->assertOk()->json();
    expect($primera['items'])->toHaveCount(2)->and($primera['items'][0]['amount'])->toBe('3.0000')->and($primera['items'][0]['label'])->toBe('Recarga');
    $segunda = $this->as($this->co->owner)->getJson('/api/wallet/moves?limit=2&cursor=' . $primera['next_cursor'])->assertOk()->json();
    expect($segunda['items'])->toHaveCount(1)->and($segunda['next_cursor'])->toBeNull();
    $this->as($this->co->owner)->getJson('/api/wallet/moves?from=2020-01-01&to=2020-01-02')->assertOk()->assertJsonCount(0, 'items');
    $this->as($this->co->owner)->postJson('/api/wallet/quote', ['channel' => 'email', 'category' => 'marketing', 'count' => 5000])->assertOk()
        ->assertJsonPath('billing', 'wallet')->assertJsonPath('to_pay', 2000)->assertJsonPath('total', '40.0000')->assertJsonPath('missing', '34.0000');
});

it('la consola cambia tarifas, recargas y saldo de cortesía con motivo, y solo la plataforma', function () {
    $admin = saldoAdmin();
    $this->as($this->co->owner)->getJson('/api/admin/message-rates')->assertForbidden();
    $this->as($this->co->owner)->postJson("/api/admin/tenants/{$this->tenantId}/wallet/adjust", ['kind' => 'bonus', 'amount' => 5, 'note' => 'Regalo de prueba'])->assertForbidden();
    $this->as($admin)->getJson('/api/admin/message-rates')->assertOk()->assertJsonCount(5, 'current');
    $this->travel(1)->minutes();
    $this->as($admin)->postJson('/api/admin/message-rates', ['channel' => 'email', 'category' => 'marketing', 'cost' => '0.02', 'price' => '0.02'])->assertStatus(422)->assertJsonValidationErrors('price');
    $this->as($admin)->postJson('/api/admin/message-rates', ['channel' => 'email', 'category' => 'marketing', 'cost' => '0.003', 'price' => '0.019'])->assertCreated()->assertJsonPath('price', '0.0190');
    $this->as($admin)->putJson('/api/admin/message-settings', ['enabled' => true, 'quick' => [100, 30], 'min' => 30, 'max' => 500])->assertOk()->assertJsonPath('quick', [30, 100]);
    recPost($this, $this->co->owner, ['amount' => 20, 'method' => 'link'])->assertStatus(422);
    $this->as($admin)->postJson("/api/admin/tenants/{$this->tenantId}/wallet/adjust", ['kind' => 'bonus', 'amount' => 5, 'note' => 'no'])->assertStatus(422);
    $this->as($admin)->postJson("/api/admin/tenants/{$this->tenantId}/wallet/adjust", ['kind' => 'bonus', 'amount' => 5, 'note' => 'Regalo de prueba'])->assertOk()->assertJsonPath('balance', '5.0000');
    $this->as($admin)->getJson('/api/admin/message-wallets')->assertOk()->assertJsonPath('liability', '5.0000')->assertJsonPath('items.0.id', $this->tenantId);
    expect(DB::table('platform_audit_logs')->where('action', 'wallet.adjusted')->count() + DB::table('audit_events')->where('action', 'wallet.adjusted')->count())->toBeGreaterThan(0);
    saldoCuadra($this->tenantId);
});
