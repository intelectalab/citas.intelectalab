<?php

namespace App\Support\Inbox;

use App\Models\ProfessionalSchedule;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Access;
use App\Support\BranchHours;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class Shifts
{
    public static function working(Tenant $tenant, User $user, ?Carbon $at = null): bool
    {
        $now = ($at ?? now())->copy()->setTimezone($tenant->zone());
        $professional = DB::table('professionals')->where('tenant_id', $tenant->id)->where('user_id', $user->id)->value('id');
        $schedules = $professional ? DB::table('professional_schedules')->where('tenant_id', $tenant->id)->where('professional_id', $professional)->get() : collect();

        if ($schedules->isEmpty()) {
            return self::open($tenant, Access::scopeOf($user) === 'tenant' ? [] : Access::branchesOf($user), $now);
        }

        $time = $now->format('H:i:s');
        $away = DB::table('availability_blocks')->where('tenant_id', $tenant->id)->where('professional_id', $professional)
            ->where('starts_at', '<=', $now->copy()->utc()->toIso8601String())->where('ends_at', '>', $now->copy()->utc()->toIso8601String())->exists();

        return !$away && ProfessionalSchedule::effective($schedules, $now->toDateString())
            ->contains(fn ($row) => $row->starts_local <= $time && $time < $row->ends_local && !self::holiday($tenant->id, $row->branch_id, $now->toDateString()));
    }

    private static function holiday(string $tenantId, string $branchId, string $date): bool
    {
        return DB::table('holidays')->where('tenant_id', $tenantId)->where('closed', true)->where('date', $date)
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branchId))->exists();
    }

    private static function branches(Tenant $tenant, array $ids): array
    {
        return DB::table('branches')->where('tenant_id', $tenant->id)->where('status', 'active')->when($ids, fn ($q) => $q->whereIn('id', $ids))->pluck('id')->all();
    }

    public static function open(Tenant $tenant, array $branchIds, Carbon $now): bool
    {
        $time = $now->format('H:i');

        foreach (self::branches($tenant, $branchIds) as $id) {
            if (!self::holiday($tenant->id, $id, $now->toDateString()) && BranchHours::covers(BranchHours::of($id), (int) $now->dayOfWeek, $time, $time)) {
                return true;
            }
        }

        return false;
    }

    public static function calendar(Tenant $tenant, array $branchIds = []): array
    {
        $ids = self::branches($tenant, $branchIds);

        return [
            'zone'     => $tenant->zone(),
            'hours'    => array_combine($ids, array_map(fn ($id) => BranchHours::of($id), $ids)),
            'holidays' => DB::table('holidays')->where('tenant_id', $tenant->id)->where('closed', true)->get(['date', 'branch_id'])
                ->map(fn ($h) => substr((string) $h->date, 0, 10) . '|' . $h->branch_id)->flip()->all(),
        ];
    }

    public static function minutes(array $calendar, Carbon $from, Carbon $to): float
    {
        $from = $from->copy()->setTimezone($calendar['zone']);
        $to = $to->copy()->setTimezone($calendar['zone']);
        $seconds = 0;

        for ($day = $from->copy()->startOfDay(); $day->lt($to) && $from->diffInDays($day) < 60; $day->addDay()) {
            $date = $day->toDateString();
            $ranges = [];

            foreach ($calendar['hours'] as $branchId => $hours) {
                if (isset($calendar['holidays']["{$date}|"]) || isset($calendar['holidays']["{$date}|{$branchId}"])) {
                    continue;
                }

                $today = $hours === [] ? [['opens' => '00:00', 'closes' => '24:00']] : ($hours[(int) $day->dayOfWeek] ?? []);

                foreach ($today as $range) {
                    $start = max($from->getTimestamp(), Carbon::parse($date . ' ' . $range['opens'], $calendar['zone'])->getTimestamp());
                    $end = min($to->getTimestamp(), $range['closes'] === '24:00' ? $day->copy()->addDay()->getTimestamp() : Carbon::parse($date . ' ' . $range['closes'], $calendar['zone'])->getTimestamp());

                    if ($end > $start) {
                        $ranges[] = [$start, $end];
                    }
                }
            }

            sort($ranges);
            $cursor = 0;

            foreach ($ranges as [$start, $end]) {
                $seconds += max(0, $end - max($start, $cursor));
                $cursor = max($cursor, $end);
            }
        }

        return $seconds / 60;
    }
}
