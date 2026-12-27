<?php

namespace App\Support;

use App\Models\SaaSPlan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;

class GrowthOffer
{
    public const MODULES = ['marketing', 'automations'];

    public static function present(Tenant $tenant, User $user): array
    {
        $manages = Subscriptions::manages($user);
        $found = $tenant->activeSubscription;
        $subscription = $found instanceof Subscription ? $found : null;
        $addon = Addons::catalog()->first(fn (object $row) => !array_diff(self::MODULES, Addons::keysOf($row)));
        $cycle = $subscription?->billing_cycle ?: 'monthly';
        $offered = $addon && $subscription && !Addons::included($addon, SaaSPlan::find($subscription->plan_id)) && !Addons::active($tenant->id)->contains('addon_id', $addon->id);

        return [
            'missing' => array_values(array_filter(self::MODULES, fn (string $key) => !$tenant->hasModule($key))),
            'manages' => $manages,
            'count'   => Campaigns::customers($tenant, ['group' => 'inactive'])->count(),
            'days'    => (int) Campaigns::rules($tenant)['inactive_days'],
            'addon'   => $offered ? [
                'name'     => (string) $addon->name,
                'price'    => number_format(Addons::unitPrice((float) $addon->monthly_price, $cycle), 2, '.', ''),
                'currency' => $addon->currency ?: 'PEN',
                'yearly'   => $cycle === 'yearly',
            ] : null,
        ];
    }
}
