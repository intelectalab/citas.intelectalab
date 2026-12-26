<?php

namespace App\Support;

use App\Models\Appointment;
use App\Models\AvailabilityBlock;
use App\Models\Branch;
use App\Models\Professional;
use App\Models\ProfessionalSchedule;
use App\Models\Service;
use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AppointmentScheduler
{
    public const MESSAGES = [
        'SERVICE_INACTIVE' => 'El servicio no está activo',
        'SERVICE_NOT_BRANCH' => 'Este servicio no se da en esta sede',
        'PRO_INACTIVE'     => ':name no está disponible para agendar',
        'PRO_NO_SERVICE'   => ':name no realiza este servicio',
        'PAST'             => 'El horario ya pasó',
        'NOT_ONLINE'       => 'Este servicio no se reserva en línea',
        'PRO_NOT_ONLINE'   => 'No atiende reservas en línea',
        'LEAD_TIME'        => 'Ese horario está demasiado cerca para reservarlo en línea',
        'TOO_FAR'          => 'Aún no se puede reservar con tanta anticipación',
        'BRANCH_CLOSED'    => 'La sede está cerrada a esa hora',
        'OUT_OF_SCHEDULE'  => ':name no atiende a esa hora',
        'HOLIDAY'          => 'Es feriado',
        'BLOCKED'          => 'Horario bloqueado',
        'BLOCKED_SOFT'     => 'Horario bloqueado',
        'DOUBLE_BOOKING'   => ':name ya tiene una cita en ese intervalo',
        'CLASS_BUSY'       => ':name tiene una clase grupal en ese intervalo',
        'BUFFER'           => 'Choca con el tiempo de preparación o limpieza de otra cita',
    ];

    public const OVERRIDABLE = ['BRANCH_CLOSED', 'OUT_OF_SCHEDULE', 'BUFFER', 'BLOCKED_SOFT'];

    public static ?string $ignoreLink = null;

    private ?string $holdsOwner = null;

    public function __construct(private Tenant $tenant, private bool $online = false)
    {
    }

    public function ignoringHoldsOf(?string $customerId): static
    {
        $this->holdsOwner = $customerId;

        return $this;
    }

    public static function timezone(Branch $branch, Tenant $tenant): string
    {
        return $branch->timezone ?: ($tenant->zone());
    }

    public function check(Service $service, Professional $professional, Branch $branch, Carbon $start, int $duration, ?string $ignoreId = null): array
    {
        $day = $this->dayContext($professional, $branch, $start->copy()->startOfDay(), $ignoreId);
        $result = $this->evaluate($day, $service, $professional, $start, $duration);

        if (!$service->offeredAt($branch->id)) {
            $result['ok'] = false;
            $result['overridable'] = false;
            $result['reasons'][] = ['code' => 'SERVICE_NOT_BRANCH', 'message' => self::MESSAGES['SERVICE_NOT_BRANCH'], 'detail' => $branch->name];
        }

        return $result;
    }

    public function nextDays(Service $service, Branch $branch, Carbon $from, ?Professional $professional = null, ?string $ignoreId = null, int $days = 21, int $limit = 4): array
    {
        $found = [];

        for ($i = 1; $i <= $days && count($found) < $limit; $i++) {
            $day = $from->copy()->startOfDay()->addDays($i);
            $count = collect($this->slots($service, $branch, $day, $professional, $ignoreId))->sum(fn (array $group) => count($group['slots']));

            if ($count > 0) {
                $found[] = ['date' => $day->format('Y-m-d'), 'count' => $count];
            }
        }

        return $found;
    }

    public function slots(Service $service, Branch $branch, Carbon $date, ?Professional $professional = null, ?string $ignoreId = null, ?int $interval = null, bool $withBusy = false): array
    {
        if (!$service->offeredAt($branch->id)) {
            return [];
        }

        $interval = max(5, $interval ?? (int) AppointmentFlow::rule($this->tenant, 'agenda.slot_interval'));
        $duration = $service->duration_minutes;
        $date = $date->copy()->startOfDay();

        $professionals = $professional
            ? collect([$professional])
            : Professional::where('tenant_id', $this->tenant->id)
                ->whereIn('id', ProfessionalSchedule::where('branch_id', $branch->id)->where('weekday', $date->dayOfWeek)->select('professional_id'))
                ->with('status')
                ->orderBy('display_name')
                ->get();

        $result = [];

        foreach ($professionals as $candidate) {
            $day = $this->dayContext($candidate, $branch, $date, $ignoreId);
            $slots = [];
            $busy = [];

            foreach ($day['schedules'] as $range) {
                $cursor = $date->copy()->setTimeFromTimeString($range['starts']);
                $limit = $date->copy()->setTimeFromTimeString($range['ends']);

                while ($cursor->copy()->addMinutes($duration)->lte($limit)) {
                    $check = $this->evaluate($day, $service, $candidate, $cursor, $duration);

                    if ($check['ok']) {
                        $slots[] = $cursor->format('H:i');
                    } elseif ($withBusy && !collect($check['reasons'])->contains(fn (array $r) => in_array($r['code'], ['PAST', 'SERVICE_INACTIVE', 'PRO_INACTIVE', 'PRO_NO_SERVICE'], true))) {
                        $first = $check['reasons'][0];
                        $busy[] = ['time' => $cursor->format('H:i'), 'reason' => $first['message'] . ($first['detail'] !== '' ? " ({$first['detail']})" : '')];
                    }
                    $cursor->addMinutes($interval);
                }
            }

            if ($slots || $professional || ($withBusy && $busy)) {
                $result[] = [
                    'professional' => ['id' => $candidate->id, 'display_name' => $candidate->display_name],
                    'slots'        => $slots,
                ] + ($withBusy ? ['busy' => $busy] : []);
            }
        }

        return $result;
    }

    private function dayContext(Professional $professional, Branch $branch, Carbon $dayStart, ?string $ignoreId): array
    {
        $timezone = $dayStart->getTimezone();
        $dayEnd = $dayStart->copy()->addDay();

        $schedules = ProfessionalSchedule::effective(ProfessionalSchedule::where('professional_id', $professional->id)
            ->where('branch_id', $branch->id)
            ->orderBy('starts_local')
            ->get(), $dayStart->format('Y-m-d'))
            ->map(fn (ProfessionalSchedule $s) => ['starts' => substr($s->starts_local, 0, 5), 'ends' => substr($s->ends_local, 0, 5)])
            ->all();

        $blocks = AvailabilityBlock::where('tenant_id', $this->tenant->id)
            ->where(fn ($q) => $q->where('professional_id', $professional->id)
                ->orWhere(fn ($q) => $q->whereNull('professional_id')->where('branch_id', $branch->id)))
            ->where('starts_at', '<', $dayEnd->toIso8601String())
            ->where('ends_at', '>', $dayStart->toIso8601String())
            ->get()
            ->map(fn (AvailabilityBlock $b) => [
                'starts' => Carbon::parse($b->starts_at)->setTimezone($timezone),
                'ends'   => Carbon::parse($b->ends_at)->setTimezone($timezone),
                'reason' => (string) $b->reason,
                'soft'   => $b->isOverridable(),
            ])
            ->all();

        $appointments = Appointment::where('tenant_id', $this->tenant->id)
            ->where('professional_id', $professional->id)
            ->whereNotIn('status', AppointmentFlow::RELEASED)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->where('starts_at', '<', $dayEnd->toIso8601String())
            ->where('ends_at', '>', $dayStart->toIso8601String())
            ->with('service:id,buffer_before_minutes,buffer_after_minutes')
            ->get()
            ->map(fn (Appointment $a) => [
                'code'   => $a->code,
                'starts' => $a->starts_at->copy()->setTimezone($timezone),
                'ends'   => AppointmentTiming::occupiedUntil($a)->copy()->setTimezone($timezone),
                'before' => (int) ($a->service?->buffer_before_minutes ?? 0),
                'after'  => (int) ($a->service?->buffer_after_minutes ?? 0),
                'rest'   => $a->rest_starts_at && $a->rest_ends_at
                    ? [$a->rest_starts_at->copy()->setTimezone($timezone), $a->rest_ends_at->copy()->setTimezone($timezone)]
                    : null,
            ])
            ->all();

        $held = \Illuminate\Support\Facades\DB::table('payment_links')
            ->where('tenant_id', $this->tenant->id)
            ->where('professional_id', $professional->id)
            ->where('purpose', 'deposit')
            ->where(fn ($q) => $q->whereIn('status', ['review', 'confirming'])
                ->orWhere(fn ($q) => $q->where('status', 'pending')->where('expires_at', '>', now())))
            ->where('held_until', '>', now())
            ->when(self::$ignoreLink, fn ($q, $id) => $q->where('id', '!=', $id))
            ->when($this->holdsOwner, fn ($q, $id) => $q->where(fn ($q) => $q->whereIn('status', ['review', 'confirming'])->orWhereNull('customer_id')->orWhere('customer_id', '!=', $id)))
            ->where('starts_at', '<', $dayEnd->toIso8601String())
            ->where('ends_at', '>', $dayStart->toIso8601String())
            ->get(['starts_at', 'ends_at']);

        foreach ($held as $link) {
            $appointments[] = [
                'code'   => 'Reserva por confirmar',
                'starts' => Carbon::parse($link->starts_at)->setTimezone($timezone),
                'ends'   => Carbon::parse($link->ends_at)->setTimezone($timezone),
                'before' => 0,
                'after'  => 0,
            ];
        }

        foreach (SlotHolds::busy($this->tenant->id, $professional->id, $dayStart, $dayEnd, $this->holdsOwner) as $hold) {
            $appointments[] = [
                'code'   => SlotHolds::LABEL,
                'starts' => Carbon::parse($hold->starts_at)->setTimezone($timezone),
                'ends'   => Carbon::parse($hold->ends_at)->setTimezone($timezone),
                'before' => 0,
                'after'  => 0,
            ];
        }

        foreach (ClassSessions::busy($this->tenant->id, [$professional->id], $dayStart, $dayEnd) as $class) {
            $appointments[] = [
                'code'   => "Clase {$class->title}",
                'starts' => Carbon::parse($class->starts_at)->setTimezone($timezone),
                'ends'   => Carbon::parse($class->ends_at)->setTimezone($timezone),
                'before' => 0,
                'after'  => 0,
                'class'  => true,
            ];
        }

        $holiday = Holidays::closure($this->tenant, $branch->id, $dayStart->format('Y-m-d'));

        $branchHours = BranchHours::of($branch->id);

        $branchId = $branch->id;
        $ignore = $ignoreId;

        return compact('schedules', 'blocks', 'appointments', 'holiday', 'branchHours', 'branchId', 'dayStart', 'ignore');
    }

    private array $roomContexts = [];

    private function roomContext(array $day, Service $service): ?array
    {
        if (!isset($day['branchId'], $day['dayStart'])) {
            return null;
        }

        $key = implode(':', [$service->id, $day['branchId'], $day['dayStart']->format('Y-m-d'), $day['ignore'] ?? '']);

        if (!array_key_exists($key, $this->roomContexts)) {
            $this->roomContexts[$key] = RoomBooking::context($this->tenant, $service, $day['branchId'], $day['dayStart'], $day['dayStart']->copy()->addDay(), $day['ignore'] ?? null);
        }

        return $this->roomContexts[$key];
    }

    private function evaluate(array $day, Service $service, Professional $professional, Carbon $start, int $duration): array
    {
        $reasons = [];
        $add = function (string $code, string $detail = '') use (&$reasons, $professional) {
            $reasons[] = [
                'code'    => $code,
                'message' => str_replace(':name', $professional->display_name, self::MESSAGES[$code]),
                'detail'  => $detail,
            ];
        };

        $end = $start->copy()->addMinutes($duration);

        if (Inactive::is($service)) {
            $add('SERVICE_INACTIVE');
        }

        if (Inactive::is($professional)) {
            $add('PRO_INACTIVE');
        }

        $assigned = $this->assignedProfessionals($service);
        if ($assigned && !in_array($professional->id, $assigned, true)) {
            $add('PRO_NO_SERVICE');
        }

        if ($start->lt(now())) {
            $add('PAST');
        } elseif ($this->online) {
            $lead = (int) AppointmentFlow::rule($this->tenant, 'booking.min_lead_minutes');
            $maxDays = (int) AppointmentFlow::rule($this->tenant, 'booking.max_days_ahead');

            if ($professional->online_booking === false) {
                $add('PRO_NOT_ONLINE');
            }
            if (!$service->online_booking) {
                $add('NOT_ONLINE');
            }
            if ($start->lt(now()->addMinutes($lead))) {
                $add('LEAD_TIME', "mínimo {$lead} min");
            }
            if ($maxDays > 0 && $start->gt(now()->addDays($maxDays)->endOfDay())) {
                $add('TOO_FAR', "máximo {$maxDays} días");
            }
        }

        $startTime = $start->format('H:i');
        $endTime = $end->format('H:i');
        $sameDay = $end->isSameDay($start) || $endTime === '00:00';
        $inSchedule = $sameDay && collect($day['schedules'])->contains(
            fn (array $range) => $range['starts'] <= $startTime && ($endTime === '00:00' ? '24:00' : $endTime) <= $range['ends'],
        );

        if (!$inSchedule) {
            $add('OUT_OF_SCHEDULE', $day['schedules']
                ? 'su horario es ' . collect($day['schedules'])->map(fn (array $range) => "{$range['starts']}–{$range['ends']}")->join(' y ')
                : 'ese día no atiende en esta sede');
        }

        if (!empty($day['holiday']) && !($sameDay && Holidays::allows($day['holiday'], $startTime, $endTime === '00:00' ? '24:00' : $endTime))) {
            $add('HOLIDAY', Holidays::describe($day['holiday']));
        }

        $branchHours = $day['branchHours'] ?? [];
        if ($branchHours !== [] && !($sameDay && BranchHours::covers($branchHours, $start->dayOfWeek, $startTime, $endTime === '00:00' ? '24:00' : $endTime))) {
            $add('BRANCH_CLOSED', 'abre ' . BranchHours::describe($branchHours, $start->dayOfWeek));
        }

        foreach ($day['blocks'] as $block) {
            if ($block['starts']->lt($end) && $start->lt($block['ends'])) {
                $add($block['soft'] ? 'BLOCKED_SOFT' : 'BLOCKED', $block['reason']);
            }
        }

        $buffers = (bool) AppointmentFlow::rule($this->tenant, 'agenda.respect_buffers');
        $from = $start->copy()->subMinutes($buffers ? (int) $service->buffer_before_minutes : 0);
        $to = $end->copy()->addMinutes($buffers ? (int) $service->buffer_after_minutes : 0);

        $rest = $service->restAt($start, $duration);

        foreach ($day['appointments'] as $other) {
            if (self::clash($start, $end, $rest, $other['starts'], $other['ends'], $other['rest'] ?? null)) {
                $add(empty($other['class']) ? 'DOUBLE_BOOKING' : 'CLASS_BUSY', trim(($other['code'] ?? '') . " {$other['starts']->format('H:i')}–{$other['ends']->format('H:i')}"));
                continue;
            }

            if ($buffers
                && self::clash($from, $to, $rest, $other['starts']->copy()->subMinutes($other['before']), $other['ends']->copy()->addMinutes($other['after']), $other['rest'] ?? null)) {
                $add('BUFFER', $other['code']);
            }
        }

        if (RoomBooking::checks($this->tenant) && ($rooms = $this->roomContext($day, $service)) !== null && RoomBooking::freeIn($rooms, $service, $start, $end) === []) {
            $reasons[] = RoomBooking::reason($rooms);
        }

        return [
            'ok'          => $reasons === [],
            'reasons'     => $reasons,
            'overridable' => $reasons !== [] && collect($reasons)->every(fn (array $r) => in_array($r['code'], self::OVERRIDABLE, true)),
        ];
    }

    private static function clash(Carbon $start, Carbon $end, ?array $rest, Carbon $otherStart, Carbon $otherEnd, ?array $otherRest): bool
    {
        foreach (self::busyParts($start, $end, $rest) as [$from, $to]) {
            foreach (self::busyParts($otherStart, $otherEnd, $otherRest) as [$otherFrom, $otherTo]) {
                if ($otherFrom->lt($to) && $from->lt($otherTo)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function busyParts(Carbon $start, Carbon $end, ?array $rest): array
    {
        if (!$rest || $rest[0]->gte($end)) {
            return [[$start, $end]];
        }

        return $rest[1]->lt($end) ? [[$start, $rest[0]], [$rest[1], $end]] : [[$start, $rest[0]]];
    }

    private array $assigned = [];

    private function assignedProfessionals(Service $service): array
    {
        return $this->assigned[$service->id] ??= DB::table('service_professionals')
            ->where('service_id', $service->id)
            ->pluck('professional_id')
            ->all();
    }
}
