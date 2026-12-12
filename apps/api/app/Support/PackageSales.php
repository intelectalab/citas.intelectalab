<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class PackageSales
{
    public const ONLINE_NOTE = 'Compra en línea desde el portal';

    public static function onlineCoupon(Tenant $tenant, Customer $customer, object $plan, Branch $branch, ?string $code): ?array
    {
        $code = trim((string) $code);

        if ($code === '') {
            return null;
        }

        $price = round((float) $plan->price, 2);

        return Coupons::check($tenant->id, $code, $price, Currency::of($tenant), [
            'branch_id'   => $branch->id,
            'customer_id' => $customer->id,
            'lines'       => [['item_type' => 'package', 'reference_id' => $plan->id, 'total' => $price]],
            'self'        => true,
        ]);
    }

    public static function sellOnline(Tenant $tenant, Customer $customer, object $plan, Branch $branch, ?string $couponCode = null): object
    {
        $c = Packages::conditionsOf($plan);

        if (!($plan->sell_online ?? false) || $plan->status !== 'active' || $c['booking_mode'] !== 'free') {
            Packages::fail('package', 'Este paquete ya no se vende en línea.');
        }

        if (($plan->currency ?? Currency::of($tenant)) !== Currency::of($tenant)) {
            Packages::fail('package', 'Este paquete no está disponible por ahora.');
        }

        $rules = Sales::rules($tenant);
        $price = round((float) $plan->price, 2);
        $applied = self::onlineCoupon($tenant, $customer, $plan, $branch, $couponCode);
        $lineTax = Taxes::forLine($tenant->id, 'package', $plan->id, (float) $rules['tax_rate']);
        $totals = Sales::totals($rules, $price, $applied['discount'] ?? 0, 0, [['amount' => $price] + $lineTax]);
        $tax = $totals['tax'];
        $total = $totals['total'];
        $id = (string) \Illuminate\Support\Str::uuid();

        DB::table('sales')->insert([
            'id'                 => $id,
            'tenant_id'          => $tenant->id,
            'branch_id'          => $branch->id,
            'customer_id'        => $customer->id,
            'code'               => Codes::next($tenant->id, 'sale'),
            'status'             => 'pending',
            'subtotal'           => $price,
            'discount'           => $totals['discount'],
            'tax'                => $tax,
            'total'              => $total,
            'paid'               => 0,
            'balance'            => $total,
            'tax_rate'           => $rules['tax_rate'],
            'prices_include_tax' => $rules['prices_include_tax'],
            'notes'              => self::ONLINE_NOTE,
            'created_by'         => null,
            'created_at'         => now(),
            'updated_at'         => now(),
        ] + Currency::column($tenant) + Taxes::saleColumns($totals));

        DB::table('sale_items')->insert([
            'id'           => (string) \Illuminate\Support\Str::uuid(),
            'tenant_id'    => $tenant->id,
            'sale_id'      => $id,
            'item_type'    => 'package',
            'reference_id' => $plan->id,
            'description'  => $plan->name,
            'quantity'     => 1,
            'unit_price'   => $price,
            'discount'     => 0,
            'total'        => $price,
        ] + Taxes::itemColumns($lineTax) + ['position' => 0, 'details' => json_encode(['plan' => self::snapshot($plan)])]);

        if ($applied) {
            Coupons::redeem($applied['coupon'], $id, $customer->id, $applied['discount']);
        }

        return DB::table('sales')->where('id', $id)->first();
    }

    public static function heldInSale(string $saleId): array
    {
        $packages = DB::table('customer_packages')->where('sale_id', $saleId)->whereIn('status', ['active', 'expired'])->get(['code', 'name', 'price', 'refunded_amount']);
        $amount = round((float) $packages->sum(fn ($p) => max(0, (float) $p->price - (float) $p->refunded_amount)), 2);
        $label = $packages->count() === 1
            ? "del {$packages->first()->name} ({$packages->first()->code})"
            : 'de los paquetes ' . $packages->pluck('code')->implode(', ');

        return ['amount' => $amount, 'label' => $label];
    }

    public static function paidShare(object $sale, object $line): float
    {
        $lines = (float) DB::table('sale_items')->where('sale_id', $sale->id)->sum('total');
        $charged = (float) $sale->total - (float) ($sale->tip ?? 0);
        $factor = $lines > 0 ? min(1, max(0, $charged / $lines)) : 1;

        return round((float) $line->total * $factor / max(1, (int) round((float) $line->quantity)), 2);
    }

    public static function snapshot(object $plan): array
    {
        return [
            'price'      => round((float) $plan->price, 2),
            'conditions' => Packages::conditionsOf($plan),
            'items'      => (Packages::planItems([$plan->id])[$plan->id] ?? collect())->map(fn ($i) => [
                'service_id' => $i->service_id,
                'sessions'   => (int) $i->sessions,
                'name'       => $i->name,
                'price'      => round((float) $i->price, 2),
            ])->values()->all(),
        ];
    }

    public static function afterSaleRefunded(Tenant $tenant, object $sale, ?User $user): void
    {
        if ($sale->status !== 'refunded') {
            return;
        }

        foreach (DB::table('customer_packages')->where('sale_id', $sale->id)->whereIn('status', ['active', 'expired'])->get() as $package) {
            $codes = PackageCancellation::cancelAppointments($tenant, $package, "Se devolvió la venta {$sale->code} del paquete {$package->code}", $user);

            DB::table('customer_packages')->where('id', $package->id)->update([
                'status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => "Se devolvió la venta {$sale->code}.", 'updated_at' => now(),
            ]);

            Packages::event($package, 'cancelled', "Se devolvió la venta {$sale->code}." . ($codes ? ' Se cancelaron las citas ' . implode(', ', $codes) . '.' : ''), $user);
        }
    }

    public static function issueForSale(Tenant $tenant, object $sale, ?User $user): array
    {
        if (!$sale->customer_id || DB::table('customer_packages')->where('sale_id', $sale->id)->exists()) {
            return [];
        }

        $lines = DB::table('sale_items')->where('sale_id', $sale->id)->where('item_type', 'package')->orderBy('position')->get();
        $results = [];

        foreach ($lines as $line) {
            $plan = DB::table('package_plans')->where('tenant_id', $tenant->id)->where('id', $line->reference_id)->first();

            if (!$plan) {
                continue;
            }

            $details = isset($line->details) && $line->details ? json_decode($line->details, true) : [];
            $kept = $details['plan'] ?? null;
            $c = $kept['conditions'] ?? Packages::conditionsOf($plan);
            $planItems = $kept
                ? collect($kept['items'])->map(fn ($i) => (object) $i)
                : (Packages::planItems([$plan->id])[$plan->id] ?? collect());
            $price = self::paidShare($sale, $line);
            $id = (string) \Illuminate\Support\Str::uuid();
            $purchased = now();

            DB::table('customer_packages')->insert([
                'id'              => $id,
                'tenant_id'       => $tenant->id,
                'code'            => Codes::next($tenant->id, 'package'),
                'package_plan_id' => $plan->id,
                'customer_id'     => $sale->customer_id,
                'branch_id'       => $sale->branch_id,
                'sale_id'         => $sale->id,
                'name'            => $plan->name,
                'price'           => $price,
                'currency'        => $sale->currency ?? Currency::of($tenant),
                'conditions'      => json_encode($c + ['terms_text' => Packages::terms($tenant, $c, $planItems->map(fn ($i) => ['name' => $i->name, 'sessions' => (int) $i->sessions, 'price' => (float) $i->price])->all(), $sale->currency ?? Currency::of($tenant))]),
                'professional_id' => $details['professional_id'] ?? null,
                'status'          => 'active',
                'purchased_at'    => $purchased,
                'expires_at'      => Packages::expiresFrom($tenant, $purchased, $c['validity_days']),
                'created_by'      => $user?->id ?? $sale->created_by,
                'created_at'      => now(),
                'updated_at'      => now(),
            ]);

            DB::table('customer_package_items')->insert($planItems->values()->map(fn ($i, $position) => [
                'id'                  => (string) \Illuminate\Support\Str::uuid(),
                'tenant_id'           => $tenant->id,
                'customer_package_id' => $id,
                'service_id'          => $i->service_id,
                'sessions_total'      => (int) $i->sessions,
                'sessions_used'       => 0,
                'unit_price'          => round((float) $i->price, 2),
                'position'            => $position,
            ])->all());

            $package = DB::table('customer_packages')->where('id', $id)->first();
            Packages::event($package, 'sold', $sale->notes === self::ONLINE_NOTE ? "Comprado en línea desde el portal (venta {$sale->code})." : "Vendido en la venta {$sale->code}.", $user, null, $price);

            if ($sale->notes === self::ONLINE_NOTE) {
                Messaging::packageBought($tenant, $package);
                Notifier::packageBought($tenant, $package, $sale);
            }

            $result = ['id' => $id, 'code' => $package->code, 'name' => $package->name, 'created' => [], 'failed' => []];

            if (!empty($details['slots'])) {
                $result = array_merge($result, PackageDates::book($tenant, $package, $details['slots'], $user, $details['branch_id'] ?? null));
            }

            $results[] = $result;
        }

        return $results;
    }

    public static function returnForVoidedSale(object $sale, ?User $user = null): int
    {
        $appointments = DB::table('sale_items')->where('sale_id', $sale->id)->whereNotNull('appointment_id')->pluck('appointment_id');

        if ($appointments->isEmpty()) {
            return 0;
        }

        $returned = 0;

        foreach (DB::table('package_usages')->whereIn('appointment_id', $appointments)->lockForUpdate()->get() as $usage) {
            $entries = DB::table('commission_entries')->where('package_usage_id', $usage->id);

            if ((clone $entries)->whereIn('status', ['approved', 'paid'])->exists()) {
                continue;
            }

            $entries->delete();
            DB::table('package_usages')->where('id', $usage->id)->delete();
            DB::table('customer_package_items')->where('customer_package_id', $usage->customer_package_id)->where('service_id', $usage->service_id)->where('sessions_used', '>', 0)->decrement('sessions_used', (int) $usage->sessions);

            $package = DB::table('customer_packages')->where('id', $usage->customer_package_id)->first();

            if ($package && $package->status === 'consumed' && DB::table('customer_package_items')->where('customer_package_id', $package->id)->whereColumn('sessions_used', '<', 'sessions_total')->exists()) {
                DB::table('customer_packages')->where('id', $package->id)->update(['status' => 'active', 'updated_at' => now()]);
            }

            if ($package) {
                $code = DB::table('appointments')->where('id', $usage->appointment_id)->value('code');
                Packages::event($package, 'unscheduled', "Se anuló la venta {$sale->code}: la sesión de la cita {$code} vuelve al paquete.", $user);
            }

            $returned++;
        }

        return $returned;
    }
}
