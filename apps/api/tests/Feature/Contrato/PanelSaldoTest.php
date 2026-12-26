<?php

use App\Support\PlanTransfers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__ . '/../Saldo/helpers.php';

beforeEach(function () {
    Storage::fake('local');
    saldoOn();
    $this->co = $this->company();
    saldoCredit($this->co->tenant->id, '30');
    $this->as($this->co->owner);
});

it('el saldo del negocio sigue el contrato', function () {
    PlanTransfers::save(['enabled' => true, 'review_text' => '1 día hábil', 'accounts' => [['id' => 'bcp', 'type' => 'bank', 'bank' => 'BCP', 'holder' => 'Plataforma', 'account_number' => '123', 'currency' => 'PEN'], ['id' => 'yape', 'type' => 'yape', 'holder' => 'Plataforma', 'phone' => '987654321']]]);
    $wallet = $this->getJson('/api/wallet')->assertOk()->json();
    expect($wallet['options'])->not->toBeNull();
    $this->assertContrato($wallet, 'saldo', 'Wallet');
    $this->assertContrato($this->getJson('/api/wallet/transfer')->assertOk()->json(), 'saldo', 'WalletTransferOptions');
    $this->assertContrato($this->postJson('/api/wallet/quote', ['channel' => 'email', 'category' => 'marketing', 'count' => 900])->assertOk()->json(), 'saldo', 'MessageQuote');
    $this->assertContrato($this->postJson('/api/wallet/topups', ['amount' => 50, 'method' => 'link'], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json(), 'saldo', 'TopupResult');
    $this->assertContrato($this->putJson('/api/wallet/settings', ['low_alert_at' => 8])->assertOk()->json(), 'saldo', 'Wallet');
    $moves = $this->getJson('/api/wallet/moves?limit=1')->assertOk()->json();
    expect($moves['items'])->toHaveCount(1);
    $this->assertContrato($moves, 'saldo', 'WalletMoves');

    $this->as($this->staff($this->co, 'reception', $this->co->branch))->getJson('/api/wallet')->assertForbidden();
});

it('la mensajería de la consola y los planes juntos siguen el contrato', function () {
    $this->as(saldoAdmin());
    $rates = $this->getJson('/api/admin/message-rates')->assertOk()->json();
    expect($rates['current'])->not->toBeEmpty();
    $this->assertContrato($rates, 'saldo', 'MessageRates');
    $this->assertContrato($this->postJson('/api/admin/message-rates', ['channel' => 'whatsapp', 'category' => 'utility', 'cost' => '0.1000'])->assertCreated()->json(), 'saldo', 'MessageRate');
    $this->assertContrato($this->putJson('/api/admin/message-settings', $rates['settings'])->assertOk()->json(), 'saldo', 'TopupSettings');
    $this->assertContrato($this->getJson('/api/admin/message-wallets')->assertOk()->json(), 'saldo', 'PlatformWallets');
    $id = $this->co->tenant->id;
    $this->assertContrato($this->getJson("/api/admin/tenants/{$id}/wallet")->assertOk()->json(), 'saldo', 'TenantWallet');
    $this->assertContrato($this->postJson("/api/admin/tenants/{$id}/wallet/adjust", ['kind' => 'bonus', 'amount' => '5', 'note' => 'Cortesía de prueba'])->assertOk()->json(), 'saldo', 'TenantWallet');

    $this->assertContrato($this->getJson('/api/admin/plan-modules')->assertOk()->json(), 'planes', 'PlanModules');
    $module = DB::table('saas_modules')->where('key', 'marketing')->value('key');
    $this->assertContrato($this->putJson('/api/admin/plan-modules', ['plan_id' => self::PLAN_EMPRESARIAL, 'module' => $module, 'enabled' => false])->assertStatus(409)->json(), 'planes', 'PlanModuleImpact');
    $this->assertContrato($this->getJson('/api/admin/addons')->assertOk()->json(), 'planes', 'AddonList');
});
