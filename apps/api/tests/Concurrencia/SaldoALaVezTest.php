<?php

use App\Support\MessageWallet;
use App\Support\WalletTopups;
use Database\Seeders\EssentialDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/../Feature/Saldo/helpers.php';

beforeEach(function () {
    if (!Schema::hasTable('business_types') || !DB::table('business_types')->exists()) {
        $this->artisan('migrate:fresh', ['--seed' => true, '--seeder' => EssentialDataSeeder::class, '--force' => true]);
    } else {
        $this->artisan('migrate', ['--force' => true]);
    }

    self::forgetCaches();
    saldoOn();
    $this->co = $this->company();
    $this->tenantId = $this->co->tenant->id;
    $this->emails = (int) (json_decode((string) DB::table('saas_plans')->where('id', self::PLAN_EMPRESARIAL)->value('limits'), true)['campaign_emails_platform_month'] ?? 0);
    saldoPlanEmails(self::PLAN_EMPRESARIAL, 0);
    self::forgetCaches();
    $this->job = fn (string $op, array $extra = []) => ['op' => $op, 'tenant' => $this->tenantId] + $extra;
    $this->unit = MessageWallet::quote(saldoFresh($this->tenantId), 'email', 'marketing', 1)['unit_price'];
});

afterEach(function () {
    saldoOn(false);
    saldoPlanEmails(self::PLAN_EMPRESARIAL, $this->emails);
    RefreshDatabaseState::$migrated = false;
});

it('diez envíos a la vez con saldo para cinco: cinco pasan, cinco no y el saldo nunca baja de cero', function () {
    expect(bccomp($this->unit, '0', 4))->toBe(1);
    saldoCredit($this->tenantId, bcmul($this->unit, '5', 4));

    $results = aLaVez(array_fill(0, 10, ($this->job)('reserve')), 'worker-saldo.php');
    $wallet = saldoWallet($this->tenantId);

    expect(estados($results))->toBe([200, 200, 200, 200, 200, 422, 422, 422, 422, 422])
        ->and(collect($results)->where('status', 422)->pluck('body.code')->unique()->values()->all())->toBe(['WALLET_SHORT'])
        ->and(DB::table('message_charges')->where('tenant_id', $this->tenantId)->where('status', 'reserved')->count())->toBe(5)
        ->and(bccomp((string) $wallet->balance, (string) $wallet->reserved, 4))->toBe(0);
    saldoCuadra($this->tenantId);
});

it('el mismo correo confirmado varias veces a la vez se cobra una sola vez', function () {
    saldoCredit($this->tenantId, '1');
    $charge = MessageWallet::reserve(saldoFresh($this->tenantId), 'email', 'marketing', 1)['charges'][0];

    $results = aLaVez([...array_fill(0, 4, ($this->job)('settle', ['charge' => $charge])), ...array_fill(0, 2, ($this->job)('release', ['charge' => $charge]))], 'worker-saldo.php');
    $final = DB::table('message_charges')->where('id', $charge)->value('status');
    $left = $final === 'charged' ? bcsub('1', $this->unit, 4) : '1.0000';

    expect(estados($results))->toBe([200, 200, 200, 200, 200, 200])
        ->and(collect($results)->where('body', true)->count())->toBe(1)
        ->and($final)->toBeIn(['charged', 'released'])
        ->and(DB::table('message_wallet_moves')->where('tenant_id', $this->tenantId)->where('kind', 'charge')->count())->toBe($final === 'charged' ? 1 : 0)
        ->and(bccomp((string) saldoWallet($this->tenantId)->balance, $left, 4))->toBe(0);
    saldoCuadra($this->tenantId);
});

it('el mismo aviso de pago repetido a la vez acredita la recarga una vez y no mueve el plan', function () {
    $gateway = (string) Str::uuid();
    DB::table('platform_integrations')->insert([
        'id' => $gateway, 'kind' => 'payments', 'provider' => 'culqi', 'mode' => 'sandbox',
        'credentials' => Crypt::encryptString(json_encode(['public_key' => 'pk_test_x', 'secret_key' => 'sk_test_x'])), 'settings' => json_encode(['currency' => 'PEN']),
        'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);
    self::forgetCaches();

    try {
        $made = $this->as($this->co->owner)->postJson('/api/wallet/topups', ['amount' => 50, 'method' => 'link'], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json();
        DB::table('plan_payments')->where('id', $made['payment_id'])->update(['status' => 'failed']);
        $before = DB::table('subscriptions')->where('tenant_id', $this->tenantId)->first(['plan_id', 'status', 'starts_at', 'ends_at', 'trial_ends_at']);
        $remote = ['object' => 'charge', 'id' => 'chr_test_' . Str::random(8), 'amount' => 5000, 'outcome' => ['type' => 'venta_exitosa'], 'metadata' => ['plan_payment' => $made['payment_id']]];

        $results = aLaVez(array_fill(0, 5, ($this->job)('webhook', ['remote' => $remote])), 'worker-saldo.php');

        expect(collect($results)->where('body.status', 'reconciled')->count())->toBe(1)
            ->and(DB::table('message_wallet_moves')->where('tenant_id', $this->tenantId)->where('kind', 'topup')->count())->toBe(1)
            ->and((string) saldoWallet($this->tenantId)->balance)->toBe('50.0000')
            ->and(DB::table('subscription_invoices')->where('tenant_id', $this->tenantId)->where('billing_reason', WalletTopups::INTENT)->count())->toBe(1)
            ->and(DB::table('subscriptions')->where('tenant_id', $this->tenantId)->first(['plan_id', 'status', 'starts_at', 'ends_at', 'trial_ends_at']))->toEqual($before);
        saldoCuadra($this->tenantId);
    } finally {
        DB::table('platform_integrations')->where('id', $gateway)->delete();
        self::forgetCaches();
    }
});
