<?php

namespace App\Support;

use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Professional;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PackageDates
{
    public static function generate(array $c, Carbon $first, ?string $time, int $count): array
    {
        $count = max(0, min(Packages::MAX_SLOTS, $count));
        $slots = [];

        if ($c['frequency'] === 'custom') {
            $days = collect($c['custom_days'])->keyBy(fn ($d) => (int) $d['weekday']);
            $step = max(1, (int) $c['repeat_weeks']);
            $weekStart = $first->copy()->startOfWeek(Carbon::SUNDAY);
            $cursor = $first->copy();

            for ($guard = 0; count($slots) < $count && $guard < 800 && $days->isNotEmpty(); $guard++, $cursor->addDay()) {
                $week = intdiv((int) $weekStart->diffInDays($cursor->copy()->startOfWeek(Carbon::SUNDAY)), 7);

                if ($week % $step === 0 && $days->has($cursor->dayOfWeek)) {
                    $slots[] = ['date' => $cursor->format('Y-m-d'), 'time' => ($days[$cursor->dayOfWeek]['time'] ?? null) ?: $time]
                        + (!empty($days[$cursor->dayOfWeek]['professional_id']) ? ['professional_id' => $days[$cursor->dayOfWeek]['professional_id']] : []);
                }
            }

            return $slots;
        }

        $cursor = $first->copy();

        for ($i = 0; $i < $count; $i++) {
            $slots[] = ['date' => $cursor->format('Y-m-d'), 'time' => $time];

            match ($c['frequency']) {
                'twice_weekly' => $cursor->addDays($i % 2 === 0 ? 3 : 4),
                'biweekly'     => $cursor->addDays(14),
                'monthly'      => $cursor->addMonthNoOverflow(),
                default        => $cursor->addDays(7),
            };
        }

        return $slots;
    }

    private static function candidates(Tenant $tenant, Service $service, Branch $branch): Collection
    {
        $assigned = DB::table('service_professionals')->where('service_id', $service->id)->pluck('professional_id')->all();

        return Professional::where('tenant_id', $tenant->id)
            ->whereIn('id', Access::professionalsAt($branch->id))
            ->when($assigned, fn ($q) => $q->whereIn('id', $assigned))
            ->with('status')
            ->orderBy('display_name')
            ->get()
            ->reject(Inactive::is(...))
            ->values();
    }

    private static function customerBusy(Tenant $tenant, string $customerId, Carbon $start, Carbon $end): ?string
    {
        if (!AppointmentFlow::rule($tenant, 'agenda.client_overlap')) {
            return null;
        }

        return Appointment::where('tenant_id', $tenant->id)
            ->where('customer_id', $customerId)
            ->whereIn('status', [AppointmentFlow::PENDING, AppointmentFlow::CONFIRMED, AppointmentFlow::CHECKED_IN, AppointmentFlow::IN_PROGRESS])
            ->where('starts_at', '<', $end->toIso8601String())
            ->where('ends_at', '>', $start->toIso8601String())
            ->value('code');
    }

    public static function check(Tenant $tenant, Branch $branch, Service $service, string $customerId, array $slots, ?string $professionalId, Carbon $expiresAt): array
    {
        $timezone = AppointmentScheduler::timezone($branch, $tenant);
        $scheduler = new AppointmentScheduler($tenant);
        $duration = (int) $service->duration_minutes;
        $candidates = self::candidates($tenant, $service, $branch);
        $chosen = $professionalId ? Professional::where('tenant_id', $tenant->id)->with('status')->find($professionalId) : null;
        $taken = [];
        $result = [];

        foreach (array_slice($slots, 0, Packages::MAX_SLOTS) as $index => $slot) {
            $date = $slot['date'] ?? null;
            $time = $slot['time'] ?? null;
            $row = ['index' => $index, 'date' => $date, 'time' => $time, 'ok' => false, 'professional' => null, 'reasons' => []];

            if (!$date || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                $row['reasons'][] = ['code' => 'NO_DATE', 'message' => 'Falta el día'];
                $result[] = $row;
                continue;
            }

            $row['weekday'] = Packages::WEEKDAYS[Carbon::parse($date)->dayOfWeek];

            if (!$time || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
                $row['reasons'][] = ['code' => 'NO_TIME', 'message' => 'Falta la hora'];
                $result[] = $row;
                continue;
            }

            $start = Carbon::createFromFormat('Y-m-d H:i', "{$date} {$time}", $timezone);
            $end = $start->copy()->addMinutes($duration);
            $wanted = !empty($slot['professional_id']) ? $candidates->firstWhere('id', $slot['professional_id']) ?? Professional::where('tenant_id', $tenant->id)->with('status')->find($slot['professional_id']) : $chosen;
            $reasons = [];
            $picked = null;

            if ($start->gt($expiresAt)) {
                $reasons[] = ['code' => 'AFTER_EXPIRY', 'message' => 'Es después del vencimiento del paquete (' . $expiresAt->copy()->setTimezone($timezone)->format('d/m/Y') . ')'];
            }

            foreach ($taken as $other) {
                if ($other[0]->lt($end) && $start->lt($other[1])) {
                    $reasons[] = ['code' => 'SAME_LIST', 'message' => 'Se cruza con otra sesión de esta lista'];
                    break;
                }
            }

            if ($busy = self::customerBusy($tenant, $customerId, $start, $end)) {
                $reasons[] = ['code' => 'CLIENT_OVERLAP', 'message' => "El cliente ya tiene la cita {$busy} a esa hora"];
            }

            if ($wanted) {
                $check = $scheduler->check($service, $wanted, $branch, $start, $duration);
                $picked = $wanted;
                $reasons = array_merge($reasons, array_map(fn ($r) => ['code' => $r['code'], 'message' => $r['message'] . ($r['detail'] ? " ({$r['detail']})" : '')], $check['reasons']));
            } else {
                $first = null;

                foreach ($candidates as $candidate) {
                    $check = $scheduler->check($service, $candidate, $branch, $start, $duration);
                    $first ??= $check;

                    if ($check['ok']) {
                        $picked = $candidate;
                        break;
                    }
                }

                if (!$picked) {
                    $reasons[] = ['code' => 'NOBODY_FREE', 'message' => $candidates->isEmpty() ? 'Nadie de esta sede hace este servicio' : 'No hay nadie libre a esa hora'];
                }
            }

            $row['ok'] = $reasons === [] && $picked !== null;
            $row['professional'] = $picked ? ['id' => $picked->id, 'name' => $picked->display_name] : null;
            $row['reasons'] = $reasons;
            $row['starts_at'] = $start->format('Y-m-d\TH:i');

            if ($row['ok']) {
                $taken[] = [$start, $end];
            }

            $result[] = $row;
        }

        return $result;
    }

    public static function freeTimes(Tenant $tenant, Branch $branch, Service $service, Carbon $date, ?Professional $professional, ?string $customerId = null): array
    {
        $scheduler = new AppointmentScheduler($tenant);
        $duration = (int) $service->duration_minutes;
        $watchCustomer = $customerId && AppointmentFlow::rule($tenant, 'agenda.client_overlap');

        $collect = function (Carbon $day) use ($scheduler, $service, $branch, $professional, $tenant, $customerId, $watchCustomer, $duration) {
            $groups = $professional ? $scheduler->slots($service, $branch, $day, $professional) : collect($scheduler->slots($service, $branch, $day))->all();
            $busy = $watchCustomer
                ? Appointment::where('tenant_id', $tenant->id)->where('customer_id', $customerId)
                    ->whereIn('status', [AppointmentFlow::PENDING, AppointmentFlow::CONFIRMED, AppointmentFlow::CHECKED_IN, AppointmentFlow::IN_PROGRESS])
                    ->where('starts_at', '<', $day->copy()->addDay()->toIso8601String())
                    ->where('ends_at', '>', $day->toIso8601String())
                    ->get(['starts_at', 'ends_at'])
                : collect();
            $times = [];

            foreach ($groups as $group) {
                foreach ($group['slots'] as $time) {
                    $start = $day->copy()->setTimeFromTimeString($time);
                    $end = $start->copy()->addMinutes($duration);

                    if ($busy->contains(fn ($a) => $a->starts_at->lt($end) && $start->lt($a->ends_at))) {
                        continue;
                    }

                    $times[$time][] = ['id' => $group['professional']['id'], 'name' => $group['professional']['display_name']];
                }
            }

            ksort($times);

            return collect($times)->map(fn ($pros, $time) => ['time' => $time, 'label' => Packages::hour($time), 'professionals' => $pros])->values()->all();
        };

        $times = $collect($date);
        $next = [];

        if ($times === []) {
            $cursor = $date->copy()->addDay();

            for ($i = 0; $i < 21 && count($next) < 4; $i++, $cursor->addDay()) {
                $found = $collect($cursor);

                if ($found) {
                    $next[] = [
                        'date'    => $cursor->format('Y-m-d'),
                        'weekday' => Packages::WEEKDAYS[$cursor->dayOfWeek],
                        'count'   => count($found),
                        'first'   => array_slice($found, 0, 4),
                    ];
                }
            }
        }

        return ['date' => $date->format('Y-m-d'), 'weekday' => Packages::WEEKDAYS[$date->dayOfWeek], 'times' => $times, 'next_days' => $next];
    }

    public static function book(Tenant $tenant, object $package, array $slots, ?User $user, ?string $branchId = null): array
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['appointments:' . $tenant->id]);

        $items = Packages::present($package, Packages::items([$package->id])[$package->id] ?? collect(), Packages::scheduledCounts([$package->id]))['items'];
        $item = $items[0] ?? null;
        $branch = Branch::where('tenant_id', $tenant->id)->find($branchId ?? $package->branch_id);

        if (!$item || !$branch) {
            return ['created' => [], 'failed' => array_map(fn ($s) => ['date' => $s['date'] ?? null, 'time' => $s['time'] ?? null, 'message' => 'No se encontró la sede o el servicio del paquete'], $slots)];
        }

        $service = Service::where('tenant_id', $tenant->id)->with('status')->find($item['service_id']);
        $slots = array_slice(array_values($slots), 0, $item['available']);
        $checked = self::check($tenant, $branch, $service, $package->customer_id, $slots, $package->professional_id, Carbon::parse($package->expires_at));
        $timezone = AppointmentScheduler::timezone($branch, $tenant);
        $created = [];
        $failed = [];

        foreach ($checked as $row) {
            if ($row['ok'] && ($reached = AppointmentEvents::monthLimit($tenant, Carbon::createFromFormat('Y-m-d\TH:i', $row['starts_at'], $timezone)))) {
                $row['ok'] = false;
                $row['reasons'][] = ['code' => 'PLAN_LIMIT', 'message' => "Tu plan permite {$reached['limit']} citas por mes y ese mes ya las tiene"];
            }

            if (!$row['ok']) {
                $failed[] = ['date' => $row['date'], 'time' => $row['time'], 'message' => collect($row['reasons'])->pluck('message')->implode(' · ')];
                continue;
            }

            $start = Carbon::createFromFormat('Y-m-d\TH:i', $row['starts_at'], $timezone);

            $appointment = Appointment::create([
                'tenant_id'           => $tenant->id,
                'code'                => Appointment::nextCode($tenant->id),
                'branch_id'           => $branch->id,
                'customer_id'         => $package->customer_id,
                'service_id'          => $service->id,
                'professional_id'     => $row['professional']['id'],
                'starts_at'           => $start,
                'ends_at'             => $start->copy()->addMinutes((int) $service->duration_minutes),
                'status'              => AppointmentFlow::CONFIRMED,
                'source'              => 'package',
                'price'               => $service->price,
            ] + Currency::column($tenant) + [
                'confirmed_at'        => now(),
                'created_by'          => $user?->id,
                'customer_package_id' => $package->id,
            ]);

            AppointmentEvents::record($appointment, null, AppointmentFlow::CONFIRMED, $user, "Sesión del paquete {$package->code}", ['packages', 'messaging']);

            $created[] = ['id' => $appointment->id, 'code' => $appointment->code, 'starts_at' => $row['starts_at'], 'professional' => $row['professional']['name']];
        }

        if ($created) {
            Packages::event($package, 'scheduled', 'Se agendaron ' . Packages::sessions(count($created)) . ': ' . implode(', ', array_column($created, 'code')) . '.', $user);
        }

        if ($failed) {
            Packages::event($package, 'scheduled', 'No se pudieron agendar ' . Packages::sessions(count($failed)) . ' porque el horario ya no estaba libre. Agéndalas desde el paquete.', $user);
        }

        return ['created' => $created, 'failed' => $failed];
    }
}
