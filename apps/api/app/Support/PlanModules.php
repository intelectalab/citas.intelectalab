<?php

namespace App\Support;

use App\Enums\SubscriptionStatus;
use App\Models\SaaSPlan;
use App\Models\SaasModule;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PlanModules
{
    public const CONFIRM = 'PLAN_MODULE_AFFECTS';

    public static function matrix(): array
    {
        $plans = SaaSPlan::orderBy('presentation_order')->orderBy('name')->get();
        $modules = SaasModule::where('is_core', false)->orderBy('group_sort')->orderBy('sort_order')->get();
        $addons = Addons::catalog(false)->reject(fn ($addon) => in_array($addon->code, Addons::RETIRED, true));

        return [
            'plans' => $plans->map(fn (SaaSPlan $plan) => [
                'id'            => $plan->id,
                'name'          => $plan->name,
                'status'        => $plan->status,
                'price_monthly' => round((float) $plan->price_monthly, 2),
                'currency'      => $plan->currency ?? 'PEN',
                'tenants'       => self::tenants($plan->id)->count(),
                'modules'       => $plan->moduleKeys(),
            ])->values()->all(),
            'modules' => $modules->map(fn (SaasModule $module) => [
                'key'         => $module->key,
                'name'        => $module->name,
                'hint'        => $module->hint,
                'off_effect'  => $module->off_effect,
                'group_key'   => $module->group_key,
                'group_title' => $module->group_title,
                'addons'      => $addons->filter(fn ($addon) => in_array($module->key, Addons::keysOf($addon), true))->pluck('name')->values()->all(),
            ])->values()->all(),
        ];
    }

    public static function tenants(string $planId): Collection
    {
        return Rls::bypass(fn () => DB::table('subscriptions as s')->join('tenants as t', 't.id', '=', 's.tenant_id')
            ->where('s.plan_id', $planId)->whereIn('s.status', [SubscriptionStatus::Active->value, SubscriptionStatus::Trialing->value])
            ->whereNull('t.deleted_at')->distinct()->orderBy('t.name')->get(['t.id', 't.name']));
    }

    public static function impact(SaaSPlan $plan, array $removed): array
    {
        $tenants = $removed ? self::tenants($plan->id) : collect();
        $owned = $tenants->isEmpty() ? collect() : Rls::bypass(fn () => DB::table('tenant_addons as t')->join('saas_addons as a', 'a.id', '=', 't.addon_id')
            ->whereIn('t.tenant_id', $tenants->pluck('id'))->where('t.status', 'active')
            ->where(fn ($q) => $q->whereNull('t.ends_at')->orWhere('t.ends_at', '>', now()))
            ->get(['t.tenant_id', 'a.module_key', 'a.module_keys']))
            ->groupBy('tenant_id')->map(fn ($rows) => $rows->flatMap(fn ($row) => Addons::keysOf($row))->unique()->all());
        $lose = $tenants->filter(fn ($tenant) => array_diff($removed, $owned[$tenant->id] ?? []) !== [])->values();

        return ['affected' => $lose->count(), 'kept' => $tenants->count() - $lose->count(), 'names' => $lose->take(5)->pluck('name')->all(), 'ids' => $lose->pluck('id')->all()];
    }

    public static function message(SaaSPlan $plan, array $removed, array $impact): string
    {
        $names = SaasModule::whereIn('key', $removed)->orderBy('sort_order')->pluck('name')->implode(', ');
        $who = $impact['affected'] === 1 ? '1 negocio lo pierde' : "{$impact['affected']} negocios lo pierden";
        $keep = $impact['kept'] ? ($impact['kept'] === 1 ? ' 1 lo conserva porque lo paga como complemento.' : " {$impact['kept']} lo conservan porque lo pagan como complemento.") : '';

        return "Si quitas «{$names}» del plan {$plan->name}, {$who} desde ahora.{$keep} No se borra nada de lo que ya guardaron.";
    }

    public static function toggle(SaaSPlan $plan, SaasModule $module, bool $enabled): array
    {
        $groups = collect($plan->modules ?? [])
            ->map(fn ($keys) => is_array($keys) ? array_values(array_diff($keys, [$module->key])) : $keys)
            ->all();

        if ($enabled) {
            $group = $module->group_key ?: 'platform';
            $groups[$group] = [...(array) ($groups[$group] ?? []), $module->key];
        }

        return array_filter($groups, fn ($keys) => $keys !== []);
    }

    public static function removed(SaaSPlan $plan, ?array $modules): array
    {
        return array_values(array_diff($plan->moduleKeys(), collect($modules ?? [])->flatten()->filter()->unique()->all()));
    }

    public static function stop(array $tenantIds, string $planId): void
    {
        foreach ($tenantIds as $tenantId) {
            Subscriptions::forget($tenantId);
            Addons::stopLost($tenantId, $planId);
        }
    }
}
