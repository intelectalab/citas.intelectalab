<?php

namespace App\Support\Inbox;

use App\Models\Tenant;
use App\Models\User;
use App\Support\Access;
use App\Support\RuleCatalog;
use Illuminate\Support\Facades\DB;

class Visibility
{
    public const PERMISSIONS = 'messages.view|messages.own';

    public static function onlyOwn(User $user): bool
    {
        return !$user->allows('messages.view');
    }

    public static function scope(mixed $query, User $user, string $alias = 'c'): mixed
    {
        if (self::onlyOwn($user)) {
            return $query->where(fn ($q) => $q->whereNull("{$alias}.assigned_to")->orWhere("{$alias}.assigned_to", $user->id));
        }

        if (!self::byBranch($user)) {
            return $query;
        }

        $visit = fn (string $when, string $order) => "(SELECT v.branch_id FROM appointments v WHERE v.tenant_id = {$alias}.tenant_id AND v.customer_id = {$alias}.customer_id AND v.status <> '" . \App\Support\AppointmentFlow::CANCELLED . "'{$when} ORDER BY v.starts_at {$order} LIMIT 1)";
        $branch = 'coalesce(' . $visit(' AND v.starts_at >= now()', 'ASC') . ', ' . $visit('', 'DESC') . ')';

        return $query->where(fn ($q) => $q->where("{$alias}.assigned_to", $user->id)->orWhereRaw("{$branch} IS NULL")
            ->when(Access::branchesOf($user), fn ($or, $ids) => $or->orWhereRaw("{$branch} IN (" . implode(',', array_fill(0, count($ids), '?')) . ')', $ids)));
    }

    private static function byBranch(User $user): bool
    {
        $tenant = Access::scopeOf($user) === 'branch' ? $user->tenant : null;

        return $tenant instanceof Tenant && (bool) RuleCatalog::value($tenant, 'crm.own_branch_chats');
    }

    public static function find(Tenant $tenant, User $user, string $id): object
    {
        abort_unless($user->allows('messages.view') || $user->allows('messages.own'), 404);
        $row = self::scope(DB::table('whatsapp_conversations as c')->where('c.tenant_id', $tenant->id)->where('c.id', $id), $user)->first(['c.*']);
        abort_unless($row, 404);

        return $row;
    }

    public static function branchOf(object $conversation): ?string
    {
        if (!$conversation->customer_id) {
            return null;
        }

        $visits = fn () => DB::table('appointments')->where('tenant_id', $conversation->tenant_id)->where('customer_id', $conversation->customer_id)->where('status', '!=', \App\Support\AppointmentFlow::CANCELLED);

        return $visits()->where('starts_at', '>=', now()->toIso8601String())->orderBy('starts_at')->value('branch_id')
            ?? $visits()->orderByDesc('starts_at')->value('branch_id');
    }

    public static function inBranch(User $user, ?string $branchId): bool
    {
        if ($branchId === null || Access::scopeOf($user) === 'tenant' || Access::worksInBranch($user, $branchId)) {
            return true;
        }

        $professional = DB::table('professionals')->where('tenant_id', $user->tenant_id)->where('user_id', $user->id)->value('id');

        return $professional && Access::worksAt($professional, $branchId);
    }

    public static function canAttend(User $user, ?string $branchId): bool
    {
        return $user->status === 'active' && $user->allows('messages.reply') && ($user->allows('messages.view') || $user->allows('messages.own'))
            && !$user->hasInactiveProfessional() && self::inBranch($user, $branchId);
    }

    public static function team(Tenant $tenant, ?string $branchId = null): \Illuminate\Support\Collection
    {
        return User::where('tenant_id', $tenant->id)->where('status', 'active')->orderBy('id')->get()
            ->filter(fn (User $user) => self::canAttend($user, $branchId))->values();
    }

    public static function audience(Tenant $tenant, object $conversation): array
    {
        $assigned = $conversation->assigned_to ?? null;
        $branch = RuleCatalog::value($tenant, 'crm.own_branch_chats') ? self::branchOf($conversation) : null;

        return User::where('tenant_id', $tenant->id)->where('status', 'active')->get()
            ->filter(fn (User $user) => $user->allows('messages.reply') && ($user->id === $assigned || ($user->allows('messages.view') && Access::scopeOf($user) !== 'own') || (!$assigned && $user->allows('messages.own'))))
            ->filter(fn (User $user) => $branch === null || $user->id === $assigned || Access::scopeOf($user) !== 'branch' || Access::worksInBranch($user, $branch))
            ->pluck('id')->values()->all();
    }
}
