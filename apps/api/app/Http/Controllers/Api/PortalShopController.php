<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenant;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Tenant;
use App\Support\Audit;
use App\Support\Currency;
use App\Support\Loyalty;
use App\Support\PackageSales;
use App\Support\Packages;
use App\Support\PaymentLinks;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PortalShopController extends Controller
{
    use ResolvesTenant;

    private function plans(Tenant $tenant)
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

    private function branchesByPlan(Tenant $tenant, $plans, $items): array
    {
        $active = Branch::where('tenant_id', $tenant->id)->where('status', 'active')->pluck('id')->all();
        $worksAt = \App\Support\PublicBooking::scheduledProfessionals($tenant);
        $assigned = DB::table('service_professionals')->where('tenant_id', $tenant->id)->get()->groupBy('service_id');
        $services = \App\Models\Service::where('tenant_id', $tenant->id)->get()->keyBy('id');

        $staffed = function (string $serviceId) use ($worksAt, $assigned, $services): array {
            $service = $services[$serviceId] ?? null;
            $professionals = isset($assigned[$serviceId]) ? $assigned[$serviceId]->pluck('professional_id') : $worksAt->keys();

            return $professionals->flatMap(fn ($id) => ($worksAt[$id] ?? collect())->pluck('branch_id'))
                ->unique()->filter(fn ($branchId) => $service && $service->offeredAt((string) $branchId))->values()->all();
        };

        return collect($plans)->mapWithKeys(fn ($plan) => [$plan->id => array_values(collect($items[$plan->id] ?? [])->pluck('service_id')->unique()
            ->reduce(fn (array $carry, string $serviceId) => array_intersect($carry, $staffed($serviceId)), $active))])->all();
    }

    public function index(Request $request)
    {
        $tenant = $this->currentTenant($request);
        $plans = $this->plans($tenant);
        $items = Packages::planItems($plans->pluck('id')->all());
        $where = $this->branchesByPlan($tenant, $plans, $items);

        return response()->json([
            'packages' => $plans->filter(fn ($plan) => !empty($where[$plan->id]))->map(fn ($plan) => collect(Packages::presentPlan($tenant, $plan, $items[$plan->id] ?? collect()))
                ->only(['id', 'name', 'description', 'price', 'currency', 'items', 'sessions', 'normal_total', 'savings', 'savings_percent', 'validity_days', 'terms_text'])
                ->put('branch_ids', $where[$plan->id] ?? [])
                ->all())->values(),
            'branches' => Branch::where('tenant_id', $tenant->id)->where('status', 'active')->whereIn('id', collect($where)->flatten()->unique()->all())->orderBy('name')->get(['id', 'name'])->values(),
            'coupons'  => DB::table('coupons')->where('tenant_id', $tenant->id)->where('status', 'active')->exists(),
            'points'   => $this->points($tenant, $request->user()),
        ]);
    }

    private function customer(Request $request): \App\Models\Customer
    {
        $customer = $request->getUserResolver()();
        abort_unless($customer instanceof \App\Models\Customer, 403);

        return $customer;
    }

    private function points(Tenant $tenant, $customer): ?array
    {
        $points = Loyalty::chargeContext($tenant, $customer, 1000000000)['points'] ?? null;

        return $points ? [
            'balance'     => (int) $points['balance'],
            'value'       => round((float) $points['redeemable_value'], 2),
            'min'         => (int) $points['min_redeem_points'],
            'can_redeem'  => (bool) $points['can_redeem'],
        ] : null;
    }

    public function quote(Request $request, string $plan)
    {
        $tenant = $this->currentTenant($request);
        $customer = $this->customer($request);
        $validated = $request->validate(['branch_id' => 'required|uuid', 'coupon_code' => 'required|string|max:40'], ['branch_id.required' => 'Elige la sede donde lo usarás.', 'coupon_code.required' => 'Escribe el código del cupón.']);
        $row = $this->plans($tenant)->firstWhere('id', $plan);
        abort_unless($row, 404, 'Este paquete ya no se vende en línea.');
        $branch = Branch::where('tenant_id', $tenant->id)->where('status', 'active')->findOrFail($validated['branch_id']);
        $applied = PackageSales::onlineCoupon($tenant, $customer, $row, $branch, $validated['coupon_code']);
        $currency = Currency::of($tenant);

        return response()->json([
            'code'     => $applied['coupon']->code,
            'discount' => $applied['discount'],
            'total'    => round((float) $row->price - $applied['discount'], 2),
            'label'    => 'Descuento de ' . Currency::format($applied['discount'], $currency),
        ]);
    }

    public function buy(Request $request, string $plan)
    {
        $tenant = $this->currentTenant($request);
        $customer = $request->user();
        $validated = $request->validate(['branch_id' => 'required|uuid', 'coupon_code' => 'nullable|string|max:40', 'use_points' => 'nullable|boolean'], ['branch_id.required' => 'Elige la sede donde lo usarás.']);
        $row = $this->plans($tenant)->firstWhere('id', $plan);
        abort_unless($row, 404, 'Este paquete ya no se vende en línea.');
        $branch = Branch::where('tenant_id', $tenant->id)->where('status', 'active')->find($validated['branch_id']);

        if (!$branch) {
            throw ValidationException::withMessages(['branch_id' => 'Elige una de nuestras sedes.']);
        }

        if (!in_array($branch->id, $this->branchesByPlan($tenant, [$row], Packages::planItems([$row->id]))[$row->id] ?? [], true)) {
            throw ValidationException::withMessages(['branch_id' => "En {$branch->name} no se atiende este paquete. Elige otra sede."]);
        }

        PaymentLinks::expireDue($tenant->id);

        $open = DB::table('payment_links as l')
            ->join('sales as s', 's.id', '=', 'l.sale_id')
            ->join('sale_items as i', 'i.sale_id', '=', 's.id')
            ->where('l.tenant_id', $tenant->id)
            ->where('l.customer_id', $customer->id)
            ->where('l.status', 'pending')
            ->where('s.notes', PackageSales::ONLINE_NOTE)
            ->where('i.reference_id', $row->id)
            ->first(['l.*']);

        if ($open) {
            return response()->json(['token' => $open->token, 'reused' => true]);
        }

        [$sale, $link] = DB::transaction(function () use ($tenant, $customer, $row, $branch, $validated) {
            $sale = PackageSales::sellOnline($tenant, $customer, $row, $branch, $validated['coupon_code'] ?? null);

            if (!empty($validated['use_points'])) {
                $sale = Loyalty::payOnlineWithPoints($tenant, $sale);
            }

            return [$sale, $sale->status === 'paid' ? null : PaymentLinks::forSale($tenant, $sale, null)];
        });

        Audit::log($request, 'package.online_started', [
            'tenant' => $tenant->id, 'entity_type' => 'package_plan', 'entity_id' => $row->id, 'entity_label' => $row->name, 'branch_id' => $branch->id,
            'after' => ['package' => $row->name, 'amount' => Currency::format((float) $sale->total, $sale->currency ?? Currency::of($tenant)), 'branch' => $branch->name],
        ]);

        if (!$link) {
            return response()->json(['token' => null, 'paid' => true, 'reused' => false], 201);
        }

        return response()->json(['token' => $link->token, 'paid' => false, 'reused' => false], 201);
    }
}
