<?php

namespace App\Support\Inbox;

use App\Models\Tenant;
use App\Models\User;
use App\Support\Access;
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
        return self::onlyOwn($user)
            ? $query->where(fn ($q) => $q->whereNull("{$alias}.assigned_to")->orWhere("{$alias}.assigned_to", $user->id))
            : $query;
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

        return User::where('tenant_id', $tenant->id)->where('status', 'active')->get()
            ->filter(fn (User $user) => $user->allows('messages.reply') && ($user->id === $assigned || ($user->allows('messages.view') && Access::scopeOf($user) !== 'own') || (!$assigned && $user->allows('messages.own'))))
            ->pluck('id')->values()->all();
    }
}
