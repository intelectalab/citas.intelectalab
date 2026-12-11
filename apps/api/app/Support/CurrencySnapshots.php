<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CurrencySnapshots
{
    public const COLUMNS = [
        'sales'                 => ['currency' => 'text', 'subtotal' => 'numeric', 'discount' => 'numeric', 'tax' => 'numeric', 'tip' => 'numeric', 'total' => 'numeric', 'paid' => 'numeric', 'balance' => 'numeric', 'converted_from' => 'text', 'exchange_rate' => 'numeric'],
        'sale_items'            => ['unit_price' => 'numeric', 'discount' => 'numeric', 'total' => 'numeric'],
        'sale_refunds'          => ['amount' => 'numeric'],
        'payments'              => ['currency' => 'text', 'amount' => 'numeric', 'change_amount' => 'numeric', 'fee_amount' => 'numeric', 'reconciled_amount' => 'numeric'],
        'appointments'          => ['currency' => 'text', 'price' => 'numeric'],
        'cash_sessions'         => ['currency' => 'text', 'opening_amount' => 'numeric', 'expected_amount' => 'numeric', 'closing_amount' => 'numeric', 'difference' => 'numeric'],
        'cash_movements'        => ['amount' => 'numeric'],
        'services'              => ['price' => 'numeric', 'deposit_value' => 'numeric'],
        'service_branch_prices' => ['price' => 'numeric'],
        'products'              => ['price' => 'numeric', 'cost' => 'numeric'],
        'package_plans'         => ['price' => 'numeric', 'currency' => 'text'],
        'membership_plans'      => ['price' => 'numeric'],
        'coupons'               => ['discount_value' => 'numeric', 'min_purchase' => 'numeric'],
    ];

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('currency_change_rows') && Schema::hasColumn('currency_changes', 'reverted_at');
    }

    public static function forget(): void
    {
        self::$ready = null;
    }

    private static function columns(string $table): array
    {
        return array_values(array_filter(array_keys(self::COLUMNS[$table]), fn ($column) => Schema::hasColumn($table, $column)));
    }

    private static function json(string $table, string $alias): string
    {
        return 'jsonb_build_object(' . collect(self::columns($table))->map(fn ($c) => "'{$c}', {$alias}.{$c}")->implode(', ') . ')';
    }

    private static function array(array $ids): string
    {
        return '{' . implode(',', array_map(fn ($id) => '"' . str_replace('"', '', (string) $id) . '"', $ids)) . '}';
    }

    public static function before(string $changeId, string $tenantId, string $table, array $ids, string $column = 'id'): void
    {
        if (!$ids || !self::ready()) {
            return;
        }

        DB::statement(
            "INSERT INTO currency_change_rows (id, tenant_id, currency_change_id, table_name, row_id, before)
             SELECT gen_random_uuid(), ?, ?, ?, t.id, " . self::json($table, 't') . " FROM {$table} t WHERE t.{$column} = ANY(?::uuid[])",
            [$tenantId, $changeId, $table, self::array($ids)]
        );
    }

    public static function after(string $changeId): void
    {
        if (!self::ready()) {
            return;
        }

        $tables = DB::table('currency_change_rows')->where('currency_change_id', $changeId)->distinct()->pluck('table_name');

        foreach ($tables as $table) {
            DB::statement(
                "UPDATE currency_change_rows r SET after = " . self::json($table, 't') . " FROM {$table} t WHERE r.currency_change_id = ? AND r.table_name = ? AND t.id = r.row_id",
                [$changeId, $table]
            );
        }
    }

    public static function has(string $changeId): bool
    {
        return self::ready() && DB::table('currency_change_rows')->where('currency_change_id', $changeId)->exists();
    }

    public static function drift(string $changeId): array
    {
        $tables = DB::table('currency_change_rows')->where('currency_change_id', $changeId)->distinct()->pluck('table_name');
        $drift = [];

        foreach ($tables as $table) {
            $count = (int) DB::selectOne(
                "SELECT count(*) AS total FROM currency_change_rows r JOIN {$table} t ON t.id = r.row_id
                 WHERE r.currency_change_id = ? AND r.table_name = ? AND " . self::json($table, 't') . ' IS DISTINCT FROM r.after',
                [$changeId, $table]
            )->total;

            if ($count > 0) {
                $drift[$table] = $count;
            }
        }

        return $drift;
    }

    public static function restore(string $changeId): array
    {
        $tables = DB::table('currency_change_rows')->where('currency_change_id', $changeId)->distinct()->pluck('table_name');
        $restored = [];

        foreach ($tables as $table) {
            $columns = self::columns($table);
            $set = collect($columns)->map(function ($c) use ($table) {
                $type = self::COLUMNS[$table][$c];

                return "{$c} = (r.before->>'{$c}')::{$type}";
            })->implode(', ');

            $restored[$table] = DB::affectingStatement(
                "UPDATE {$table} t SET {$set} FROM currency_change_rows r
                 WHERE r.currency_change_id = ? AND r.table_name = ? AND t.id = r.row_id AND " . self::json($table, 't') . ' IS NOT DISTINCT FROM r.after',
                [$changeId, $table]
            );
        }

        return $restored;
    }
}
