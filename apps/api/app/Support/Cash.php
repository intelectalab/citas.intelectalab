<?php

namespace App\Support;

use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Cash
{
    public const DEFAULT_NAME = 'Caja principal';

    public const MANUAL = ['income' => 'Ingreso', 'expense' => 'Gasto', 'withdrawal' => 'Retiro'];
    public const SIGNS = ['sale' => 1, 'income' => 1, 'expense' => -1, 'withdrawal' => -1, 'refund' => -1];
    public const TYPE_LABELS = ['sale' => 'Cobro', 'refund' => 'Devolución'] + self::MANUAL;

    public static function ensureRegisters(Tenant $tenant): void
    {
        if (!AppointmentFlow::rule($tenant, 'cash.auto_register')) {
            return;
        }

        $branches = DB::table('branches')
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->whereNotIn('id', DB::table('cash_registers')->where('tenant_id', $tenant->id)->select('branch_id'))
            ->pluck('id');

        foreach ($branches as $branchId) {
            DB::table('cash_registers')->insertOrIgnore([
                'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'branch_id' => $branchId,
                'name' => self::DEFAULT_NAME, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public const REVIEW_LABELS = ['pending' => 'En revisión', 'approved' => 'Aprobado', 'observed' => 'Observado'];

    public static function openSessions(string $tenantId, string $branchId): Collection
    {
        return DB::table('cash_sessions as s')
            ->join('cash_registers as r', 'r.id', '=', 's.cash_register_id')
            ->where('s.tenant_id', $tenantId)
            ->where('s.branch_id', $branchId)
            ->where('s.status', 'open')
            ->orderBy('s.opened_at')
            ->get(['s.id', 's.opened_by', 'r.name as register_name']);
    }

    public static function choices(string $tenantId, string $branchId): array
    {
        $sessions = self::openSessions($tenantId, $branchId);
        $names = DB::table('users')->where('tenant_id', $tenantId)->whereIn('id', $sessions->pluck('opened_by')->filter()->unique())->get(['id', 'first_name', 'last_name'])->keyBy('id');

        return $sessions->map(fn ($s) => [
            'id' => $s->id, 'register_name' => $s->register_name, 'opened_by_name' => isset($names[$s->opened_by]) ? Person::name($names[$s->opened_by]) : null,
        ])->values()->all();
    }

    public static function present(object $session, bool $withMovements = false): array
    {
        $currency = $session->currency ?? Currency::DEFAULT;
        $movements = DB::table('cash_movements')->where('cash_session_id', $session->id)->orderByDesc('created_at')->get();
        $sum = fn (string $type) => round((float) $movements->where('type', $type)->sum('amount'), 2);

        $expected = round((float) $session->opening_amount + $movements->sum(fn ($m) => (self::SIGNS[$m->type] ?? 0) * (float) $m->amount), 2);

        $byMethod = DB::table('payments')
            ->where('tenant_id', $session->tenant_id)
            ->where('branch_id', $session->branch_id)
            ->whereIn('status', ['confirmed', 'refunded'])
            ->where('created_at', '>=', $session->opened_at)
            ->when($session->closed_at, fn ($q) => $q->where('created_at', '<=', $session->closed_at))
            ->where(fn ($q) => $q->where('method', '!=', 'cash')->orWhere('cash_session_id', $session->id))
            ->groupBy('method')
            ->selectRaw('method, sum(amount) as total, count(*) as count')
            ->get();

        $online = $byMethod->whereIn('method', OnlineCash::METHODS);
        $byMethod = $byMethod->whereNotIn('method', OnlineCash::METHODS)
            ->map(fn ($row) => ['method' => $row->method, 'label' => Sales::METHODS[$row->method] ?? Sales::OTHER_METHODS[$row->method] ?? $row->method, 'total' => round((float) $row->total, 2), 'count' => (int) $row->count])
            ->values();

        $names = DB::table('users')
            ->whereIn('id', array_filter([$session->opened_by, $session->closed_by, $session->reviewed_by ?? null, ...$movements->pluck('created_by')->all()]))
            ->get(['id', 'first_name', 'last_name'])
            ->mapWithKeys(fn ($u) => [$u->id => \App\Support\Person::name($u)]);

        $iso = fn ($value) => $value ? Carbon::parse($value)->toIso8601String() : null;

        $data = [
            'id'              => $session->id,
            'register_id'     => $session->cash_register_id,
            'branch_id'       => $session->branch_id,
            'currency'        => $currency,
            'status'          => $session->status,
            'opened_at'       => $iso($session->opened_at),
            'closed_at'       => $iso($session->closed_at),
            'opened_by'       => $names[$session->opened_by] ?? null,
            'closed_by'       => $session->closed_by ? ($names[$session->closed_by] ?? null) : null,
            'opening_amount'  => round((float) $session->opening_amount, 2),
            'sales'           => $sum('sale'),
            'income'          => $sum('income'),
            'expense'         => $sum('expense'),
            'withdrawal'      => $sum('withdrawal'),
            'refund'          => $sum('refund'),
            'expected_amount' => $session->status === 'closed' && $session->expected_amount !== null ? round((float) $session->expected_amount, 2) : $expected,
            'closing_amount'  => $session->closing_amount !== null ? round((float) $session->closing_amount, 2) : null,
            'difference'      => $session->difference !== null ? round((float) $session->difference, 2) : null,
            'closing_notes'   => $session->closing_notes,
            'closing_count'   => isset($session->closing_count) && $session->closing_count ? (json_decode($session->closing_count, true) ?: null) : null,
            'movement_count'  => $movements->count(),
            'by_method'       => $byMethod,
            'online'          => ['total' => round((float) $online->sum('total'), 2), 'count' => (int) $online->where('method', '!=', 'gateway')->sum('count')],
            'review_status'   => $session->review_status ?? null,
            'review_label'    => isset($session->review_status) ? (self::REVIEW_LABELS[$session->review_status] ?? null) : null,
            'reviewed_by'     => !empty($session->reviewed_by) ? ($names[$session->reviewed_by] ?? null) : null,
            'reviewed_at'     => $iso($session->reviewed_at ?? null),
            'review_notes'    => $session->review_notes ?? null,
        ];

        if ($withMovements) {
            $data['movements'] = $movements->map(fn ($m) => [
                'id'          => $m->id,
                'type'        => $m->type,
                'type_label'  => self::TYPE_LABELS[$m->type] ?? $m->type,
                'sign'        => self::SIGNS[$m->type] ?? 1,
                'amount'      => round((float) $m->amount, 2),
                'description' => $m->description,
                'by'          => $m->created_by ? ($names[$m->created_by] ?? null) : null,
                'at'          => $iso($m->created_at),
            ])->values();
        }

        return $data;
    }
}
