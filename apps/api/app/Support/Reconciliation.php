<?php

namespace App\Support;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class Reconciliation
{
    public const METHODS = ['card', 'transfer', 'yape', 'plin', 'link', 'deposit'];

    public const STATUSES = ['pending' => 'Por conciliar', 'reconciled' => 'Conciliados', 'difference' => 'Con diferencia', 'all' => 'Todos'];

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasColumn('payments', 'reconciled_at');
    }

    public static function forget(): void
    {
        self::$ready = null;
    }

    public static function label(string $method): string
    {
        return (Sales::METHODS + Sales::OTHER_METHODS)[$method] ?? $method;
    }

    public static function query(Tenant $tenant, ?string $branchId, Carbon $from, Carbon $to, ?string $method)
    {
        return DB::table('payments as p')
            ->where('p.tenant_id', $tenant->id)
            ->whereIn('p.method', $method ? [$method] : self::METHODS)
            ->whereIn('p.status', ['confirmed', 'refunded'])
            ->where('p.amount', '>', 0)
            ->when($branchId, fn ($q, $id) => $q->where('p.branch_id', $id))
            ->whereRaw('coalesce(p.confirmed_at, p.created_at) >= ?', [$from->copy()->utc()->toIso8601String()])
            ->whereRaw('coalesce(p.confirmed_at, p.created_at) < ?', [$to->copy()->utc()->toIso8601String()]);
    }

    private static function filtered($query, string $status)
    {
        return match ($status) {
            'pending'    => $query->whereNull('p.reconciled_at'),
            'reconciled' => $query->whereNotNull('p.reconciled_at'),
            'difference' => $query->whereNotNull('p.reconciled_at')->whereRaw('round(p.reconciled_amount - (p.amount - coalesce(p.fee_amount, 0)), 2) <> 0'),
            default      => $query,
        };
    }

    public static function summary($query): array
    {
        return (clone $query)
            ->groupBy('p.method', 'p.currency')
            ->selectRaw('p.method, p.currency, count(*) AS count, sum(p.amount) AS amount, coalesce(sum(p.fee_amount), 0) AS fees')
            ->selectRaw('count(*) FILTER (WHERE p.reconciled_at IS NOT NULL) AS reconciled_count')
            ->selectRaw('coalesce(sum(p.amount - coalesce(p.fee_amount, 0)) FILTER (WHERE p.reconciled_at IS NULL), 0) AS pending')
            ->selectRaw('coalesce(sum(p.reconciled_amount) FILTER (WHERE p.reconciled_at IS NOT NULL), 0) AS received')
            ->selectRaw('coalesce(sum(p.reconciled_amount - (p.amount - coalesce(p.fee_amount, 0))) FILTER (WHERE p.reconciled_at IS NOT NULL), 0) AS difference')
            ->orderBy('p.currency')->orderBy('p.method')
            ->get()
            ->map(fn ($row) => [
                'method'           => $row->method,
                'method_label'     => self::label($row->method),
                'currency'         => trim($row->currency),
                'count'            => (int) $row->count,
                'amount'           => round((float) $row->amount, 2),
                'fees'             => round((float) $row->fees, 2),
                'net'              => round((float) $row->amount - (float) $row->fees, 2),
                'reconciled_count' => (int) $row->reconciled_count,
                'pending'          => round((float) $row->pending, 2),
                'received'         => round((float) $row->received, 2),
                'difference'       => round((float) $row->difference, 2),
            ])->values()->all();
    }

    public static function rows($query, string $status, int $limit = 500): array
    {
        return self::filtered(clone $query, $status)
            ->leftJoin('sales as s', 's.id', '=', 'p.sale_id')
            ->leftJoin('customers as c', 'c.id', '=', 'p.customer_id')
            ->leftJoin('branches as b', 'b.id', '=', 'p.branch_id')
            ->leftJoin('users as u', 'u.id', '=', 'p.reconciled_by')
            ->orderByRaw('coalesce(p.confirmed_at, p.created_at) DESC')
            ->limit($limit)
            ->get(['p.id', 'p.method', 'p.amount', 'p.currency', 'p.provider', 'p.external_reference', 'p.fee_amount', 'p.reconciled_at', 'p.reconciled_amount', 'p.reconcile_note', 'p.confirmed_at', 'p.created_at', 'p.sale_id', 's.code as sale_code', 'c.first_name', 'c.last_name', 'b.name as branch_name', 'u.first_name as by_first', 'u.last_name as by_last'])
            ->map(function ($row) {
                $fee = $row->fee_amount !== null ? round((float) $row->fee_amount, 2) : null;
                $net = round((float) $row->amount - (float) ($fee ?? 0), 2);
                $received = $row->reconciled_amount !== null ? round((float) $row->reconciled_amount, 2) : null;

                return [
                    'id'           => $row->id,
                    'at'           => Carbon::parse($row->confirmed_at ?? $row->created_at)->toIso8601String(),
                    'method'       => $row->method,
                    'method_label' => self::label($row->method),
                    'provider'     => $row->provider ? (PaymentLinks::PROVIDERS[$row->provider]['label'] ?? $row->provider) : null,
                    'reference'    => $row->external_reference,
                    'currency'     => trim($row->currency),
                    'amount'       => round((float) $row->amount, 2),
                    'fee'          => $fee,
                    'net'          => $net,
                    'reconciled'   => $row->reconciled_at !== null,
                    'reconciled_at' => $row->reconciled_at ? Carbon::parse($row->reconciled_at)->toIso8601String() : null,
                    'reconciled_by' => $row->reconciled_at ? (trim(($row->by_first ?? '') . ' ' . ($row->by_last ?? '')) ?: null) : null,
                    'received'     => $received,
                    'difference'   => $row->reconciled_at && $received !== null ? round($received - $net, 2) : null,
                    'note'         => $row->reconcile_note,
                    'sale_id'      => $row->sale_id,
                    'sale_code'    => $row->sale_code,
                    'customer'     => $row->first_name !== null ? Person::name($row) : null,
                    'branch'       => $row->branch_name,
                ];
            })->values()->all();
    }

    public static function mark(Tenant $tenant, array $ids, ?float $received, ?float $fee, ?string $note, User $user): int
    {
        return DB::transaction(function () use ($tenant, $ids, $received, $fee, $note, $user) {
            $rows = DB::table('payments')->where('tenant_id', $tenant->id)->whereIn('id', $ids)
                ->whereIn('method', self::METHODS)->where('amount', '>', 0)->lockForUpdate()->get();

            foreach ($rows as $row) {
                $rowFee = $fee !== null ? $fee : ($row->fee_amount !== null ? (float) $row->fee_amount : null);
                $expected = round((float) $row->amount - (float) ($rowFee ?? 0), 2);

                DB::table('payments')->where('id', $row->id)->update([
                    'fee_amount'        => $rowFee,
                    'reconciled_at'     => now(),
                    'reconciled_by'     => $user->id,
                    'reconciled_amount' => $received !== null && $rows->count() === 1 ? $received : $expected,
                    'reconcile_note'    => $note,
                ]);
            }

            return $rows->count();
        });
    }

    public static function unmark(Tenant $tenant, array $ids): int
    {
        return DB::table('payments')->where('tenant_id', $tenant->id)->whereIn('id', $ids)->whereNotNull('reconciled_at')
            ->update(['reconciled_at' => null, 'reconciled_by' => null, 'reconciled_amount' => null, 'reconcile_note' => null]);
    }
}
