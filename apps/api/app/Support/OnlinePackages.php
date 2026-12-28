<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\Service;
use App\Models\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class OnlinePackages
{
    private const FIELDS = ['id', 'name', 'description', 'price', 'currency', 'items', 'sessions', 'normal_total', 'savings', 'savings_percent', 'validity_days', 'terms_text'];

    private const SITE_FIELDS = ['id', 'name', 'description', 'price', 'currency', 'sessions', 'normal_total', 'savings', 'savings_percent', 'validity_days'];

    public static function plans(Tenant $tenant): Collection
    {
        return DB::table('package_plans')
            ->where('tenant_id', $tenant->id)
            ->whereNull('deleted_at')
            ->where('status', 'active')
            ->where('sell_online', true)
            ->where('booking_mode', 'free')
            ->where(fn ($q) => $q->whereNull('currency')->orWhere('currency', Currency::of($tenant)))
            ->orderBy('price')
            ->get();
    }

    public static function branchesByPlan(Tenant $tenant, iterable $plans, mixed $items): array
    {
        $active = Branch::where('tenant_id', $tenant->id)->where('status', 'active')->pluck('id')->all();
        $worksAt = PublicBooking::scheduledProfessionals($tenant);
        $assigned = DB::table('service_professionals')->where('tenant_id', $tenant->id)->get()->groupBy('service_id');
        $services = Service::where('tenant_id', $tenant->id)->get()->keyBy('id');

        $staffed = function (string $serviceId) use ($worksAt, $assigned, $services): array {
            $service = $services[$serviceId] ?? null;
            $professionals = isset($assigned[$serviceId]) ? $assigned[$serviceId]->pluck('professional_id') : $worksAt->keys();

            return $professionals->flatMap(fn ($id) => ($worksAt[$id] ?? collect())->pluck('branch_id'))
                ->unique()->filter(fn ($branchId) => $service && $service->offeredAt((string) $branchId))->values()->all();
        };

        return collect($plans)->mapWithKeys(fn ($plan) => [$plan->id => array_values(collect($items[$plan->id] ?? [])->pluck('service_id')->unique()
            ->reduce(fn (array $carry, string $serviceId) => array_intersect($carry, $staffed($serviceId)), $active))])->all();
    }

    public static function listed(Tenant $tenant, array $fields = self::FIELDS): Collection
    {
        $plans = self::plans($tenant);
        $items = Packages::planItems($plans->pluck('id')->all());
        $where = self::branchesByPlan($tenant, $plans, $items);

        return $plans->filter(fn ($plan) => !empty($where[$plan->id]))
            ->map(fn ($plan) => collect(Packages::presentPlan($tenant, $plan, $items[$plan->id] ?? collect()))->only($fields)->put('branch_ids', $where[$plan->id])->all())
            ->values();
    }

    public static function forSite(Tenant $tenant): array
    {
        if (!Packages::enabled($tenant) || (!DemoBusinesses::is($tenant) && !PaymentLinks::available($tenant))) {
            return [];
        }

        return self::listed($tenant, [...self::SITE_FIELDS, 'items'])->take((int) RuleCatalog::value($tenant, 'booking.site_packages'))->map(fn (array $package) => [
            'items' => collect($package['items'])->map(fn ($item) => ['name' => $item['name'], 'sessions' => $item['sessions']])->all(),
        ] + array_diff_key($package, ['branch_ids' => true]))->all();
    }
}
