<?php

namespace App\Support;

use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class Coupons
{
    public const PERCENT = 'percent';
    public const AMOUNT = 'amount';

    public static function who(string $tenantId): array
    {
        $words = Tenant::find($tenantId)?->vocabulary() ?? ['client' => 'Cliente', 'clients' => 'Clientes', 'client_gender' => 'm'];
        $one = mb_strtolower($words['client'] ?? 'cliente');
        $many = mb_strtolower($words['clients'] ?? 'clientes');
        $female = ($words['client_gender'] ?? 'm') === 'f';

        return [
            'one'    => $one,
            'the'    => ($female ? 'la ' : 'el ') . $one,
            'to_the' => ($female ? 'a la ' : 'al ') . $one,
            'this'   => ($female ? 'esta ' : 'este ') . $one,
            'new'    => $many . ($female ? ' nuevas' : ' nuevos'),
        ];
    }

    public static function state(object $coupon): string
    {
        $now = now();

        return match (true) {
            $coupon->status !== 'active' => 'inactive',
            $coupon->ends_at && Carbon::parse($coupon->ends_at)->lt($now) => 'expired',
            $coupon->max_uses !== null && $coupon->used_count >= $coupon->max_uses => 'used_up',
            $coupon->starts_at && Carbon::parse($coupon->starts_at)->gt($now) => 'scheduled',
            default => 'valid',
        };
    }

    public static function check(string $tenantId, string $code, float $gross, ?string $currency = null, array $context = []): array
    {
        $fail = fn (string $message) => throw ValidationException::withMessages(['coupon_code' => $message]);

        $coupon = DB::table('coupons')->where('tenant_id', $tenantId)->whereRaw('upper(code) = ?', [mb_strtoupper(trim($code))])->first();

        if (!$coupon) {
            $fail('No existe un cupón con ese código.');
        }

        match (self::state($coupon)) {
            'inactive'  => $fail('Ese cupón está desactivado.'),
            'expired'   => $fail('Ese cupón ya venció.'),
            'used_up'   => $fail('Ese cupón ya agotó sus usos.'),
            'scheduled' => $fail('Ese cupón todavía no empieza a regir.'),
            default     => null,
        };

        if ($gross < (float) $coupon->min_purchase) {
            $fail('Ese cupón pide una compra mínima de ' . Currency::format((float) $coupon->min_purchase, $currency) . '.');
        }

        $branches = self::ids($coupon->branch_ids ?? null);
        $branchId = $context['branch_id'] ?? null;

        if ($branches && $branchId && !in_array($branchId, $branches, true)) {
            $names = DB::table('branches')->whereIn('id', $branches)->orderBy('name')->pluck('name')->implode(', ');
            $fail("Ese cupón vale solo en {$names}.");
        }

        $customerId = $context['customer_id'] ?? null;
        $saleId = $context['sale_id'] ?? null;
        $limit = (int) ($coupon->per_customer_limit ?? 0);
        $newOnly = (bool) ($coupon->new_customers_only ?? false);
        $self = (bool) ($context['self'] ?? false);

        if (($limit > 0 || $newOnly) && !$customerId) {
            $who = self::who($tenantId);
            $fail("Ese cupón es por {$who['one']}: elige primero {$who['to_the']}.");
        }

        if ($limit > 0) {
            $used = DB::table('coupon_redemptions as r')
                ->join('sales as s', 's.id', '=', 'r.sale_id')
                ->where('r.coupon_id', $coupon->id)
                ->where('r.customer_id', $customerId)
                ->where('s.status', '!=', 'void')
                ->when($saleId, fn ($q, $id) => $q->where('r.sale_id', '!=', $id))
                ->count();

            if ($used >= $limit) {
                $who = self::who($tenantId);
                $fail($self
                    ? ($limit === 1 ? 'Ya usaste ese cupón.' : "Ya usaste ese cupón {$limit} veces, que es el máximo por persona.")
                    : ($limit === 1 ? ucfirst($who['this']) . ' ya usó ese cupón.' : ucfirst($who['this']) . " ya usó ese cupón {$limit} veces, que es el máximo por {$who['one']}."));
            }
        }

        if ($newOnly && self::boughtBefore($tenantId, $customerId, $saleId)) {
            $who = self::who($tenantId);
            $fail($self ? 'Ese cupón es solo para tu primera compra, y ya compraste antes.' : "Ese cupón es solo para {$who['new']}, y {$who['this']} ya compró antes.");
        }

        $base = $gross;
        $services = self::ids($coupon->service_ids ?? null);

        if ($services && array_key_exists('lines', $context)) {
            $base = round((float) collect($context['lines'])
                ->filter(fn ($l) => ($l['item_type'] ?? null) === 'service' && in_array($l['reference_id'] ?? null, $services, true))
                ->sum(fn ($l) => (float) ($l['total'] ?? 0)), 2);

            if ($base <= 0) {
                $names = DB::table('services')->whereIn('id', $services)->orderBy('name')->pluck('name')->implode(', ');
                $fail("Ese cupón vale solo para: {$names}.");
            }
        }

        $discount = $coupon->discount_type === self::PERCENT
            ? round($base * (float) $coupon->discount_value / 100, 2)
            : round(min($base, (float) $coupon->discount_value), 2);
        $discount = min($discount, round($gross, 2));

        if ($discount >= $gross && empty($context['allow_full'])) {
            $fail('Ese cupón cubre todo el monto: regístralo desde el punto de venta, donde queda como venta sin cobro.');
        }

        return ['coupon' => $coupon, 'discount' => $discount];
    }

    public static function ids(mixed $raw): array
    {
        $list = is_string($raw) ? json_decode($raw, true) : $raw;

        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    public static function boughtBefore(string $tenantId, string $customerId, ?string $saleId = null): bool
    {
        return DB::table('sales')
            ->where('tenant_id', $tenantId)
            ->where('customer_id', $customerId)
            ->whereIn('status', ['paid', 'partial', 'partially_refunded', 'refunded'])
            ->when($saleId, fn ($q, $id) => $q->where('id', '!=', $id))
            ->exists();
    }

    public static function restrictions(object $coupon): array
    {
        return [
            'per_customer_limit' => isset($coupon->per_customer_limit) ? (int) $coupon->per_customer_limit : null,
            'new_customers_only' => (bool) ($coupon->new_customers_only ?? false),
            'service_ids'        => self::ids($coupon->service_ids ?? null),
            'branch_ids'         => self::ids($coupon->branch_ids ?? null),
        ];
    }

    public static function redeem(object $coupon, string $saleId, ?string $customerId, float $discount): void
    {
        $taken = DB::table('coupons')
            ->where('id', $coupon->id)
            ->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('max_uses')->orWhereColumn('used_count', '<', 'max_uses'))
            ->increment('used_count');

        if ($taken === 0) {
            throw ValidationException::withMessages(['coupon_code' => 'Ese cupón ya agotó sus usos.']);
        }

        DB::table('coupon_redemptions')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $coupon->tenant_id, 'coupon_id' => $coupon->id,
            'sale_id' => $saleId, 'customer_id' => $customerId, 'discount_amount' => $discount, 'created_at' => now(),
        ]);
    }

    public static function ofSale(string $saleId, ?string $currency = null): ?array
    {
        $row = DB::table('coupon_redemptions as r')
            ->join('coupons as c', 'c.id', '=', 'r.coupon_id')
            ->where('r.sale_id', $saleId)
            ->first(['c.code', 'c.description', 'c.discount_type', 'c.discount_value', 'r.discount_amount']);

        return $row ? self::summary($row, (float) $row->discount_amount, $currency) : null;
    }

    public static function summary(object $coupon, float $discount, ?string $currency = null): array
    {
        return [
            'code'        => $coupon->code,
            'description' => $coupon->description,
            'benefit'     => $coupon->discount_type === self::PERCENT ? rtrim(rtrim(number_format((float) $coupon->discount_value, 2), '0'), '.') . ' %' : Currency::format((float) $coupon->discount_value, $currency),
            'discount'    => round($discount, 2),
        ];
    }
}
