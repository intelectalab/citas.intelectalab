<?php

namespace App\Support\Flows;

use App\Models\Tenant;
use App\Models\User;
use App\Support\Notifier;
use App\Support\Person;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TeamTasks
{
    public const NOTICE = 'customer.task';

    public static function create(Tenant $tenant, array $values): string
    {
        $id = (string) Str::uuid();
        DB::table('team_tasks')->insert($values + ['id' => $id, 'tenant_id' => $tenant->id, 'created_at' => now()]);

        if ($values['assigned_to'] ?? null) {
            self::tell($tenant->id, $id, $values['assigned_to'], $values['title'], $values['customer_id'] ?? null);
        }

        return $id;
    }

    public static function tell(string $tenantId, string $id, string $userId, string $title, ?string $customerId): void
    {
        try {
            $customer = $customerId ? DB::table('customers')->where('id', $customerId)->first(['first_name', 'last_name']) : null;
            Notifier::send($tenantId, $userId, self::NOTICE, 'Tienes una tarea: ' . $title, $customer ? Person::name($customer) : null, $customerId ? "/customers/{$customerId}" : '/dashboard', 'customer', $customerId, "task:{$id}:{$userId}");
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function seesAll(User $user): bool
    {
        return $user->allows('automations.view');
    }

    public static function visible(User $user): Builder
    {
        return DB::table('team_tasks as t')->where('t.tenant_id', $user->tenant_id)
            ->when(!self::seesAll($user), fn ($q) => $q->where('t.assigned_to', $user->id));
    }

    public static function list(User $user, array $filters = []): array
    {
        $rows = self::visible($user)
            ->leftJoin('customers as c', 'c.id', '=', 't.customer_id')
            ->leftJoin('users as u', 'u.id', '=', 't.assigned_to')
            ->leftJoin('users as d', 'd.id', '=', 't.done_by')
            ->leftJoin('automation_rules as r', 'r.id', '=', 't.automation_rule_id')
            ->when($filters['customer_id'] ?? null, fn ($q, $id) => $q->where('t.customer_id', $id))
            ->when(!empty($filters['mine']), fn ($q) => $q->where('t.assigned_to', $user->id))
            ->when(!empty($filters['open']), fn ($q) => $q->whereNull('t.done_at'))
            ->orderByRaw('t.done_at IS NOT NULL, t.due_at NULLS LAST, t.created_at DESC')
            ->limit(min(200, max(1, (int) ($filters['limit'] ?? 100))))
            ->get(['t.*', 'c.first_name', 'c.last_name', 'u.first_name as who_first', 'u.last_name as who_last', 'd.first_name as done_first', 'd.last_name as done_last', 'r.name as automation']);

        return $rows->map(fn ($row) => self::present($row, $user))->all();
    }

    public static function present(object $row, User $user): array
    {
        $iso = fn ($value) => $value ? Carbon::parse($value)->toIso8601String() : null;
        $name = fn ($first, $last) => trim("{$first} {$last}") ?: null;

        return [
            'id'          => $row->id,
            'title'       => $row->title,
            'customer'    => $row->customer_id ? ['id' => $row->customer_id, 'name' => (string) $name($row->first_name, $row->last_name)] : null,
            'assigned_to' => $row->assigned_to ? ['id' => $row->assigned_to, 'name' => (string) $name($row->who_first, $row->who_last)] : null,
            'automation'  => $row->automation,
            'due_at'      => $iso($row->due_at),
            'done_at'     => $iso($row->done_at),
            'done_by'     => $name($row->done_first, $row->done_last),
            'overdue'     => !$row->done_at && $row->due_at && Carbon::parse($row->due_at)->isPast(),
            'can_edit'    => $row->assigned_to === $user->id || $user->allows('automations.edit'),
        ];
    }
}
