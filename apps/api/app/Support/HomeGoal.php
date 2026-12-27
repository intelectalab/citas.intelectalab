<?php

namespace App\Support;

use App\Models\Tenant;
use App\Models\TenantSetting;

class HomeGoal
{
    public const ALL = 'all';

    private static function stored(Tenant $tenant): array
    {
        $saved = TenantSetting::where('tenant_id', $tenant->id)->first()?->getAttribute('monthly_goal');

        return is_array($saved) ? $saved : [];
    }

    public static function month(Tenant $tenant): string
    {
        return now($tenant->zone())->format('Y-m');
    }

    public static function of(Tenant $tenant, ?string $branchId): array
    {
        $saved = self::stored($tenant)[$branchId ?? self::ALL] ?? null;
        $amount = is_array($saved) && isset($saved['amount']) ? bcadd((string) $saved['amount'], '0', 2) : null;
        $month = self::month($tenant);
        $current = $amount !== null && ($saved['month'] ?? null) === $month;

        return ['month' => $month, 'amount' => $current ? $amount : null, 'last_amount' => $amount];
    }

    public static function save(Tenant $tenant, ?string $branchId, string $month, string $amount): array
    {
        $settings = TenantSetting::firstOrNew(['tenant_id' => $tenant->id]);
        $saved = $settings->getAttribute('monthly_goal');
        $goals = is_array($saved) ? $saved : [];
        $goals[$branchId ?? self::ALL] = ['month' => $month, 'amount' => bcadd($amount, '0', 2)];
        $settings->setAttribute('monthly_goal', $goals);
        $settings->save();

        return ['month' => $month, 'amount' => bcadd($amount, '0', 2)];
    }
}
