<?php

namespace App\Support;

use App\Models\ProfessionalSchedule;
use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class QuietHours
{
    public const DAYS = 56;
    public const BELOW = 40;
    public const MIN_HOURS = 2;
    public const LIMIT = 5;
    public const HEAT_MIN = 20;
    public const HEAT_SLOT = 2;

    public static function suggestions(Tenant $tenant, ?string $branchId = null): array
    {
        [$open, $busy] = self::minutes($tenant, $branchId);

        if (array_sum(array_map('array_sum', $busy)) <= 0) {
            return [];
        }

        $covered = OffPeak::rules($tenant->id, $branchId)->filter(fn (object $rule) => $rule->service_ids === null
            && ($rule->branch_id === null || $rule->branch_id === $branchId)
            && ($rule->ends_on === null || substr((string) $rule->ends_on, 0, 10) >= now($tenant->zone())->toDateString()));
        $found = [];

        foreach ($open as $weekday => $hours) {
            $run = [];

            for ($hour = 0; $hour <= 24; $hour++) {
                $total = $hours[$hour] ?? 0;
                $time = sprintf('%02d:00', $hour);
                $quiet = $total > 0
                    && min($total, $busy[$weekday][$hour] ?? 0) * 100 < self::BELOW * $total
                    && !$covered->contains(fn (object $rule) => in_array($weekday, $rule->weekdays, true) && $rule->starts_local <= $time && $time < $rule->ends_local);

                if ($quiet) {
                    $run[] = $hour;
                    continue;
                }

                if (count($run) >= self::MIN_HOURS) {
                    $free = array_sum(array_map(fn (int $h) => $hours[$h], $run));
                    $used = array_sum(array_map(fn (int $h) => min($hours[$h], $busy[$weekday][$h] ?? 0), $run));
                    $last = end($run) + 1;
                    $found[] = [
                        'weekday'      => $weekday,
                        'starts_local' => sprintf('%02d:00', $run[0]),
                        'ends_local'   => $last === 24 ? '23:59' : sprintf('%02d:00', $last),
                        'occupancy'    => (int) round($used * 100 / $free),
                        'hours'        => count($run),
                        'ratio'        => $used / $free,
                    ];
                }

                $run = [];
            }
        }

        usort($found, fn (array $a, array $b) => [$a['ratio'], -$a['hours'], $a['weekday']] <=> [$b['ratio'], -$b['hours'], $b['weekday']]);

        return array_map(fn (array $row) => array_diff_key($row, ['hours' => 1, 'ratio' => 1]), array_slice($found, 0, self::LIMIT));
    }

    public static function heat(Tenant $tenant, ?string $branchId = null): array
    {
        $since = now($tenant->zone())->startOfDay();
        $count = DB::table('appointments')->where('tenant_id', $tenant->id)
            ->when($branchId, fn ($q, $id) => $q->where('branch_id', $id))
            ->whereNotIn('status', AppointmentFlow::RELEASED)
            ->where('starts_at', '>=', $since->copy()->subDays(self::DAYS)->toIso8601String())->where('starts_at', '<', $since->toIso8601String())
            ->count();

        if ($count < self::HEAT_MIN) {
            return [];
        }

        [$open, $busy] = self::minutes($tenant, $branchId);
        $open = array_filter(array_map('array_filter', $open));

        if (!$open) {
            return [];
        }

        $first = min(array_map(fn (array $hours) => min(array_keys($hours)), $open));
        $last = max(array_map(fn (array $hours) => max(array_keys($hours)), $open));
        $cells = [];

        foreach ([1, 2, 3, 4, 5, 6, 0] as $weekday) {
            if (!isset($open[$weekday])) {
                continue;
            }

            for ($hour = $first; $hour <= $last; $hour += self::HEAT_SLOT) {
                $total = $used = 0;

                for ($h = $hour; $h < $hour + self::HEAT_SLOT; $h++) {
                    $minutes = $open[$weekday][$h] ?? 0;
                    $total += $minutes;
                    $used += min($minutes, $busy[$weekday][$h] ?? 0);
                }

                $cells[] = ['weekday' => $weekday, 'slot' => $hour . ' a ' . min(24, $hour + self::HEAT_SLOT), 'percent' => $total > 0 ? (int) round($used * 100 / $total) : null];
            }
        }

        return $cells;
    }

    private static function minutes(Tenant $tenant, ?string $branchId): array
    {
        $zone = $tenant->zone();
        $to = now($zone)->startOfDay();
        $from = $to->copy()->subDays(self::DAYS);
        $open = [];
        $busy = [];

        $schedules = DB::table('professional_schedules as ps')
            ->join('branches as b', 'b.id', '=', 'ps.branch_id')
            ->where('ps.tenant_id', $tenant->id)
            ->where('b.status', 'active')
            ->when($branchId, fn ($q, $id) => $q->where('ps.branch_id', $id))
            ->get(['ps.professional_id', 'ps.branch_id', 'ps.weekday', 'ps.starts_local', 'ps.ends_local', 'ps.valid_from', 'ps.valid_until']);

        $closed = DB::table('holidays')->where('tenant_id', $tenant->id)->where('closed', true)
            ->where('date', '>=', $from->toDateString())->where('date', '<', $to->toDateString())
            ->get(['date', 'branch_id'])->groupBy(fn (object $h) => substr((string) $h->date, 0, 10));

        $blocks = DB::table('availability_blocks')->where('tenant_id', $tenant->id)
            ->where('starts_at', '<', $to->toIso8601String())->where('ends_at', '>', $from->toIso8601String())
            ->get(['professional_id', 'branch_id', 'starts_at', 'ends_at'])
            ->map(fn (object $b) => ['pro' => $b->professional_id, 'branch' => $b->branch_id, 'from' => Carbon::parse($b->starts_at)->getTimestamp(), 'to' => Carbon::parse($b->ends_at)->getTimestamp()]);

        $created = DB::table('tenants')->where('id', $tenant->id)->value('created_at');
        $oldest = DB::table('appointments')->where('tenant_id', $tenant->id)->min('starts_at');
        $first = collect([$created, $oldest])->filter()->map(fn ($at) => Carbon::parse($at)->setTimezone($zone)->startOfDay())->min() ?? $from;

        for ($day = $from->max($first)->copy(); $day->lt($to); $day->addDay()) {
            $date = $day->toDateString();
            $holidays = $closed->get($date, collect());

            foreach (ProfessionalSchedule::effective($schedules, $date) as $row) {
                if ($holidays->contains(fn (object $h) => $h->branch_id === null || $h->branch_id === $row->branch_id)) {
                    continue;
                }

                $start = Carbon::parse("{$date} {$row->starts_local}", $zone)->getTimestamp();
                $end = Carbon::parse("{$date} {$row->ends_local}", $zone)->getTimestamp();
                $cuts = $blocks->filter(fn (array $b) => ($b['pro'] === $row->professional_id || ($b['pro'] === null && $b['branch'] === $row->branch_id)) && $b['from'] < $end && $b['to'] > $start)->sortBy('from');

                foreach (self::without($start, $end, $cuts) as [$a, $b]) {
                    self::spread($open, $a, $b, $zone);
                }
            }
        }

        DB::table('appointments')->where('tenant_id', $tenant->id)
            ->when($branchId, fn ($q, $id) => $q->where('branch_id', $id))
            ->whereNotIn('status', AppointmentFlow::RELEASED)
            ->where('starts_at', '>=', $from->toIso8601String())->where('starts_at', '<', $to->toIso8601String())
            ->select(['id', 'starts_at', 'ends_at'])
            ->orderBy('id')
            ->chunk(2000, function ($rows) use (&$busy, $zone) {
                foreach ($rows as $row) {
                    self::spread($busy, Carbon::parse($row->starts_at)->getTimestamp(), Carbon::parse($row->ends_at)->getTimestamp(), $zone);
                }
            });

        return [$open, $busy];
    }

    private static function without(int $start, int $end, iterable $cuts): array
    {
        $parts = [];
        $cursor = $start;

        foreach ($cuts as $cut) {
            if ($cut['from'] > $cursor) {
                $parts[] = [$cursor, min($cut['from'], $end)];
            }

            $cursor = max($cursor, $cut['to']);
        }

        if ($cursor < $end) {
            $parts[] = [$cursor, $end];
        }

        return $parts;
    }

    private static function spread(array &$hours, int $from, int $to, string $zone): void
    {
        while ($from < $to) {
            $local = Carbon::createFromTimestamp($from, $zone);
            $next = min($to, $local->copy()->startOfHour()->addHour()->getTimestamp());
            $hours[$local->dayOfWeek][$local->hour] = ($hours[$local->dayOfWeek][$local->hour] ?? 0) + ($next - $from) / 60;
            $from = $next;
        }
    }
}
