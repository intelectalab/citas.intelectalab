<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenant;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Tenant;
use App\Support\Audit;
use App\Support\Currency;
use App\Support\Loyalty;
use App\Support\OnlinePackages;
use App\Support\PackageSales;
use App\Support\Packages;
use App\Support\PaymentLinks;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PortalShopController extends Controller
{
    use ResolvesTenant;

    private const REPEAT_SECONDS = 30;

    public function index(Request $request)
    {
        $tenant = $this->currentTenant($request);
        $packages = OnlinePackages::listed($tenant);

        return response()->json([
            'packages' => $packages,
            'branches' => Branch::where('tenant_id', $tenant->id)->where('status', 'active')->whereIn('id', $packages->pluck('branch_ids')->flatten()->unique()->all())->orderBy('name')->get(['id', 'name'])->values(),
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
        $row = OnlinePackages::plans($tenant)->firstWhere('id', $plan);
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
        $row = OnlinePackages::plans($tenant)->firstWhere('id', $plan);
        abort_unless($row, 404, 'Este paquete ya no se vende en línea.');
        $branch = Branch::where('tenant_id', $tenant->id)->where('status', 'active')->find($validated['branch_id']);

        if (!$branch) {
            throw ValidationException::withMessages(['branch_id' => 'Elige una de nuestras sedes.']);
        }

        if (!in_array($branch->id, OnlinePackages::branchesByPlan($tenant, [$row], Packages::planItems([$row->id]))[$row->id] ?? [], true)) {
            throw ValidationException::withMessages(['branch_id' => "En {$branch->name} no se atiende este paquete. Elige otra sede."]);
        }

        PaymentLinks::expireDue($tenant->id);

        [$sale, $link, $reused] = DB::transaction(function () use ($tenant, $customer, $row, $branch, $validated): array {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["package-online:{$customer->id}:{$row->id}"]);
            $previous = $this->previous($tenant, $customer->id, $row->id);

            if ($previous && $previous->link && $previous->link_status === 'pending' && !$this->sameChoice($previous, $row, $branch, $validated)) {
                PaymentLinks::cancelForSale($previous->id, 'El cliente empezó otra compra del mismo paquete.');
                PaymentLinks::dropAbandoned($tenant->id);
                $previous = null;
            }

            if ($previous) {
                return [$previous, $previous->status === 'paid' ? null : (string) $previous->link, true];
            }

            $sale = PackageSales::sellOnline($tenant, $customer, $row, $branch, $validated['coupon_code'] ?? null);

            if (!empty($validated['use_points'])) {
                $sale = Loyalty::payOnlineWithPoints($tenant, $sale);
            }

            return [$sale, $sale->status === 'paid' ? null : (string) PaymentLinks::forSale($tenant, $sale, null)->token, false];
        });

        if ($reused) {
            return response()->json(['token' => $link, 'reused' => true] + ($link === null ? ['paid' => true] : []));
        }

        Audit::log($request, 'package.online_started', [
            'tenant' => $tenant->id, 'entity_type' => 'package_plan', 'entity_id' => $row->id, 'entity_label' => $row->name, 'branch_id' => $branch->id,
            'after' => ['package' => $row->name, 'amount' => Currency::format((float) $sale->total, $sale->currency ?? Currency::of($tenant)), 'branch' => $branch->name],
        ]);

        if (!$link) {
            return response()->json(['token' => null, 'paid' => true, 'reused' => false], 201);
        }

        return response()->json(['token' => $link, 'paid' => false, 'reused' => false], 201);
    }

    private function previous(Tenant $tenant, string $customerId, string $planId): ?object
    {
        $sales = fn () => DB::table('sales as s')->join('sale_items as i', 'i.sale_id', '=', 's.id')
            ->where('s.tenant_id', $tenant->id)->where('s.customer_id', $customerId)->where('s.notes', PackageSales::ONLINE_NOTE)
            ->where('i.item_type', 'package')->where('i.reference_id', $planId);

        return $sales()->join('payment_links as l', 'l.sale_id', '=', 's.id')->whereIn('l.status', ['pending', 'confirming', 'review'])->first(['s.*', 'l.token as link', 'l.status as link_status', 'i.unit_price as asked'])
            ?? $sales()->where('s.status', 'paid')->where('s.created_at', '>=', now()->subSeconds(self::REPEAT_SECONDS))->first(['s.*', DB::raw('null as link'), DB::raw('null as link_status')]);
    }

    private function sameChoice(object $sale, object $plan, Branch $branch, array $asked): bool
    {
        $coupon = DB::table('coupon_redemptions as r')->join('coupons as c', 'c.id', '=', 'r.coupon_id')->where('r.sale_id', $sale->id)->value('c.code');
        $points = DB::table('payments')->where('sale_id', $sale->id)->where('method', 'points')->where('status', 'confirmed')->exists();

        return $sale->branch_id === $branch->id
            && round((float) $sale->asked, 2) === round((float) $plan->price, 2)
            && mb_strtoupper(trim((string) $coupon)) === mb_strtoupper(trim((string) ($asked['coupon_code'] ?? '')))
            && $points === (bool) ($asked['use_points'] ?? false);
    }
}
