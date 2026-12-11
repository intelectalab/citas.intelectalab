<?php

namespace App\Support;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class CurrencyCatalog
{
    public const GROUPS = [
        'services'    => 'Servicios',
        'products'    => 'Productos',
        'packages'    => 'Paquetes',
        'memberships' => 'Membresías',
        'coupons'     => 'Cupones de monto fijo',
    ];

    public static function available(): array
    {
        return array_keys(array_filter([
            'services'    => Schema::hasTable('services'),
            'products'    => Schema::hasTable('products'),
            'packages'    => Schema::hasTable('package_plans'),
            'memberships' => Schema::hasTable('membership_plans'),
            'coupons'     => Schema::hasTable('coupons'),
        ]));
    }

    private static function sources(Tenant $tenant, string $to): array
    {
        $t = $tenant->id;
        $productsAlive = Schema::hasColumn('products', 'deleted_at');

        return [
            'services' => [
                ['table' => 'services', 'query' => fn () => DB::table('services')->where('tenant_id', $t)->where(fn ($q) => $q->where('price', '>', 0)->orWhere(fn ($w) => $w->where('deposit_type', 'amount')->where('deposit_value', '>', 0))), 'name' => 'name', 'amount' => 'price'],
                ['table' => 'service_branch_prices', 'query' => fn () => Schema::hasTable('service_branch_prices') ? DB::table('service_branch_prices')->where('tenant_id', $t)->where('price', '>', 0) : null, 'name' => null, 'amount' => 'price'],
            ],
            'products' => [
                ['table' => 'products', 'query' => fn () => DB::table('products')->where('tenant_id', $t)->when($productsAlive, fn ($q) => $q->whereNull('deleted_at'))->where(fn ($q) => $q->where('price', '>', 0)->orWhere('cost', '>', 0)), 'name' => 'name', 'amount' => 'price'],
            ],
            'packages' => [
                ['table' => 'package_plans', 'query' => fn () => DB::table('package_plans')->where('tenant_id', $t)->where('currency', '!=', $to), 'name' => 'name', 'amount' => 'price'],
            ],
            'memberships' => [
                ['table' => 'membership_plans', 'query' => fn () => DB::table('membership_plans')->where('tenant_id', $t)->where('price', '>', 0), 'name' => 'name', 'amount' => 'price'],
            ],
            'coupons' => [
                ['table' => 'coupons', 'query' => fn () => DB::table('coupons')->where('tenant_id', $t)->where(fn ($q) => $q->where('discount_type', 'amount')->orWhere('min_purchase', '>', 0)), 'name' => 'code', 'amount' => 'discount_value', 'only' => ['discount_type', 'amount']],
            ],
        ];
    }

    private static function round(float $value, float $factor, int $decimals): float
    {
        return round($value * $factor, $decimals);
    }

    public static function preview(Tenant $tenant, array $groups, string $from, string $to, float $factor): array
    {
        $decimals = (int) Currency::present($to)['decimals'];
        $sources = self::sources($tenant, $to);
        $result = [];

        foreach (array_intersect(self::available(), $groups) as $group) {
            $count = 0;
            $examples = [];

            foreach ($sources[$group] as $source) {
                $query = ($source['query'])();

                if (!$query) {
                    continue;
                }

                $count += (clone $query)->count();

                if ($source['name'] && count($examples) < 3) {
                    $rows = (clone $query)->when(isset($source['only']), fn ($q) => $q->where($source['only'][0], $source['only'][1]))
                        ->orderBy($source['name'])->limit(3 - count($examples))->get([$source['name'] . ' as name', $source['amount'] . ' as amount']);

                    foreach ($rows as $row) {
                        $examples[] = [
                            'name'   => (string) $row->name,
                            'before' => Currency::format((float) $row->amount, $from),
                            'after'  => Currency::format(self::round((float) $row->amount, $factor, $decimals), $to),
                        ];
                    }
                }
            }

            $result[] = ['key' => $group, 'label' => self::GROUPS[$group], 'count' => $count, 'examples' => $examples];
        }

        return $result;
    }

    public static function apply(Tenant $tenant, array $groups, string $from, string $to, float $factor, User $user): array
    {
        return DB::transaction(function () use ($tenant, $groups, $from, $to, $factor, $user) {
            $decimals = (int) Currency::present($to)['decimals'];
            $minimum = sprintf('%.8F', 10 ** -$decimals);
            $f = sprintf('%.8F', $factor);
            $scaled = fn (string $column) => DB::raw("round({$column} * {$f}, {$decimals})");
            $sources = self::sources($tenant, $to);
            $changeId = (string) Str::uuid();
            $groups = array_values(array_intersect(self::available(), $groups));
            $counts = [];
            $ids = [];

            foreach ($groups as $group) {
                foreach ($sources[$group] as $source) {
                    $query = ($source['query'])();

                    if ($query) {
                        $ids[$source['table']] = (clone $query)->pluck('id')->all();
                        $counts[$group] = ($counts[$group] ?? 0) + count($ids[$source['table']]);
                    }
                }
            }

            DB::table('currency_changes')->insert([
                'id'            => $changeId,
                'tenant_id'     => $tenant->id,
                'kind'          => 'catalog',
                'from_currency' => $from,
                'to_currency'   => $to,
                'exchange_rate' => $factor,
                'counts'        => json_encode($counts),
                'excluded'      => 0,
                'created_by'    => $user->id,
                'created_at'    => DB::raw('clock_timestamp()'),
            ]);

            foreach ($ids as $table => $rows) {
                CurrencySnapshots::before($changeId, $tenant->id, $table, $rows);
            }

            $update = fn (string $table, array $values) => !empty($ids[$table]) ? DB::table($table)->whereIn('id', $ids[$table])->update($values) : 0;

            $update('services', [
                'price'         => $scaled('price'),
                'deposit_value' => DB::raw("case when deposit_type = 'amount' then round(deposit_value * {$f}, {$decimals}) else deposit_value end"),
                'updated_at'    => now(),
            ]);
            $update('service_branch_prices', ['price' => $scaled('price'), 'updated_at' => now()]);
            $update('products', ['price' => $scaled('price'), 'cost' => $scaled('cost'), 'updated_at' => now()]);
            $update('package_plans', ['price' => $scaled('price'), 'currency' => $to] + (Schema::hasColumn('package_plans', 'updated_at') ? ['updated_at' => now()] : []));
            $update('membership_plans', ['price' => $scaled('price')] + (Schema::hasColumn('membership_plans', 'updated_at') ? ['updated_at' => now()] : []));
            $update('coupons', [
                'discount_value' => DB::raw("case when discount_type = 'amount' then greatest(round(discount_value * {$f}, {$decimals}), {$minimum}) else discount_value end"),
                'min_purchase'   => $scaled('min_purchase'),
                'updated_at'     => now(),
            ]);

            CurrencySnapshots::after($changeId);

            return ['id' => $changeId, 'counts' => $counts];
        });
    }
}
