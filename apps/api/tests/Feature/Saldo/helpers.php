<?php

use App\Models\PlatformSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Support\MessageWallet;
use App\Support\Subscriptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function saldoOn(bool $on = true): void
{
    PlatformSetting::put(['growth.wallet' => $on]);
}

function saldoAdmin(): User
{
    return User::forceCreate([
        'id' => (string) Str::uuid(),
        'first_name' => 'Ana', 'last_name' => 'Plataforma', 'email' => 'saldo.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
}

function saldoCredit(string $tenantId, string $amount): string
{
    $id = (string) Str::uuid();
    MessageWallet::topup($tenantId, $amount, $id);

    return $id;
}

function saldoPlanEmails(string $planId, int $emails): void
{
    DB::update("UPDATE saas_plans SET limits = coalesce(limits, '{}'::jsonb) || jsonb_build_object('campaign_emails_platform_month', ?::int) WHERE id = ?", [$emails, $planId]);
}

function saldoFresh(string $tenantId): Tenant
{
    Subscriptions::forget($tenantId);

    return Tenant::find($tenantId);
}

function saldoWallet(string $tenantId): object
{
    return DB::table('message_wallets')->where('tenant_id', $tenantId)->first();
}

function saldoCuadra(string $tenantId): void
{
    $wallet = saldoWallet($tenantId);
    $moves = (string) (DB::table('message_wallet_moves')->where('tenant_id', $tenantId)->sum('amount') ?: '0');
    $open = (string) (DB::table('message_charges')->where('tenant_id', $tenantId)->where('status', 'reserved')->sum('unit_price') ?: '0');
    expect(bccomp((string) $wallet->balance, $moves, 4))->toBe(0)
        ->and(bccomp((string) $wallet->reserved, $open, 4))->toBe(0)
        ->and(MessageWallet::mismatches())->toBe([]);
}
