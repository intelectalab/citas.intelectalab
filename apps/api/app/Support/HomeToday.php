<?php

namespace App\Support;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Professional;
use App\Models\ProfessionalSchedule;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Flows\TeamTasks;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class HomeToday
{
    public const NEXT = 6;

    public const TO_CONFIRM = 3;

    public const MIN_TURN = 15;

    public const TASKS = 6;

    private Carbon $start;

    private Carbon $end;

    private ?Collection $loaded = null;

    public function __construct(private Tenant $tenant, private User $user, private ?string $branchId, private ?string $own, private Carbon $now)
    {
        $this->start = $now->copy()->startOfDay();
        $this->end = $this->start->copy()->addDay();
    }

    public static function photo(Tenant $tenant): ?array
    {
        if ($cover = HomeMenu::photo($tenant)) {
            return ['url' => $cover, 'srcset' => null, 'focus_x' => 50, 'focus_y' => 50];
        }

        $slug = $tenant->businessType?->getAttribute('slug');
        $image = $slug ? SiteImages::one(SiteImages::RUBRO . $slug) : null;

        return $image && $image['url'] ? ['url' => $image['url'], 'srcset' => $image['srcset'] ?? null, 'focus_x' => (int) $image['focus_x'], 'focus_y' => (int) $image['focus_y']] : null;
    }

    private function hour(CarbonInterface $at): string
    {
        return $at->copy()->setTimezone($this->tenant->zone())->format('H:i');
    }

    private function local(CarbonInterface $at): string
    {
        return $at->copy()->setTimezone($this->tenant->zone())->format('Y-m-d\TH:i');
    }

    private function scope(): Builder
    {
        return Appointment::where('appointments.tenant_id', $this->tenant->id)
            ->when($this->own, fn ($q, $id) => $q->where('appointments.professional_id', $id))
            ->when($this->branchId, fn ($q, $id) => $q->where('appointments.branch_id', $id))
            ->with(['customer', 'dependent', 'service', 'professional', 'branch']);
    }

    private function today(): Collection
    {
        return $this->loaded ??= $this->scope()
            ->where('appointments.starts_at', '>=', $this->start->toIso8601String())->where('appointments.starts_at', '<', $this->end->toIso8601String())
            ->whereNotIn('appointments.status', AppointmentFlow::RELEASED)
            ->orderBy('appointments.starts_at')->get();
    }

    private function who(Appointment $a): string
    {
        return $a->dependent?->getAttribute('name') ?? ($a->customer ? Person::name($a->customer) : (string) ($this->tenant->vocabulary()['client'] ?? 'Cliente'));
    }

    private function attending(Appointment $a): bool
    {
        if ($a->status === AppointmentStatus::InProgress) {
            return true;
        }

        return !AppointmentFlow::rule($this->tenant, 'agenda.checkin_step') && $a->status === AppointmentStatus::Confirmed
            && $a->starts_at->lte($this->now) && $a->ends_at->gt($this->now);
    }

    private function toCome(): Collection
    {
        return $this->today()->filter(fn (Appointment $a) => in_array($a->status, [AppointmentStatus::Pending, AppointmentStatus::Confirmed], true)
            && $a->starts_at->gt($this->now))->values();
    }

    private function row(Appointment $a): array
    {
        return [
            'id'           => $a->id,
            'starts_at'    => $this->local($a->starts_at),
            'who'          => $this->who($a),
            'service'      => $a->service?->getAttribute('name'),
            'professional' => $this->own ? null : $a->professional?->getAttribute('display_name'),
            'branch'       => $a->branch?->getAttribute('name'),
            'status'       => $a->status->value,
            'status_name'  => AppointmentFlow::name($this->tenant, $a->status),
        ];
    }

    private function closedDay(): ?object
    {
        return DB::table('holidays')->where('tenant_id', $this->tenant->id)->where('closed', true)->where('date', $this->start->toDateString())
            ->where(fn ($q) => $q->whereNull('branch_id')->when($this->branchId, fn ($w, $id) => $w->orWhere('branch_id', $id)))->first(['name']);
    }

    private function headline(int $scheduled): array
    {
        $today = $this->today();
        $busy = $today->filter(fn (Appointment $a) => $this->attending($a))->values();
        $next = $this->toCome()->first();
        $done = $today->where('status', AppointmentStatus::Completed)->count();

        if ($today->isEmpty()) {
            if ($holiday = $this->closedDay()) {
                return ['closed', 'Hoy no se atiende' . (trim((string) $holiday->name) !== '' ? ': ' . $holiday->name : '') . '.'];
            }

            if ($scheduled <= 0) {
                return ['closed', $this->own ? 'Hoy no tienes horario de atención.' : 'Hoy no hay horario de atención.'];
            }

            return ['empty', $this->own ? 'Hoy todavía no tienes citas.' : 'Hoy todavía no hay citas agendadas.'];
        }

        if ($this->own) {
            $follows = $next ? 'Lo que sigue: ' . $this->who($next) . ' a las ' . $this->hour($next->starts_at) . ($next->service ? ', ' . Str::lcfirst((string) $next->service->getAttribute('name')) : '') . '.' : null;

            return match (true) {
                $busy->isNotEmpty() => ['busy', 'Ahora atiendes a ' . $this->who($busy[0]) . '.' . ($follows ? " {$follows}" : '')],
                $follows !== null   => ['next', $follows],
                default             => ['done', 'No tienes más citas por empezar hoy.'],
            };
        }

        $parts = [];

        if ($busy->isNotEmpty()) {
            $more = $busy->count() - 1;
            $parts[] = 'Ahora se atiende a ' . $this->who($busy[0]) . ($more > 0 ? " y {$more} más" : '') . '.';
        } elseif ($done > 0) {
            $parts[] = $done === 1 ? 'Ya se atendió 1 cita.' : "Ya se atendieron {$done} citas.";
        }

        $parts[] = $next ? 'La próxima en llegar es ' . $this->who($next) . ', a las ' . $this->hour($next->starts_at) . '.' : 'No quedan citas por llegar hoy.';

        return [$busy->isNotEmpty() ? 'busy' : ($next ? 'next' : 'done'), implode(' ', $parts)];
    }

    private function team(array $work): array
    {
        $zone = $this->tenant->zone();
        $date = $this->start->toDateString();
        $holidays = DB::table('holidays')->where('tenant_id', $this->tenant->id)->where('closed', true)->where('date', $date)->pluck('branch_id')->all();
        $shiftsOf = [];

        foreach (ProfessionalSchedule::effective(DB::table('professional_schedules as ps')->join('branches as b', 'b.id', '=', 'ps.branch_id')
            ->where('ps.tenant_id', $this->tenant->id)->where('b.status', 'active')
            ->when($this->branchId, fn ($q, $id) => $q->where('ps.branch_id', $id))
            ->orderBy('ps.starts_local')
            ->get(['ps.professional_id', 'ps.branch_id', 'ps.weekday', 'ps.starts_local', 'ps.ends_local', 'ps.valid_from', 'ps.valid_until']), $date) as $row) {
            if (!in_array(null, $holidays, true) && !in_array($row->branch_id, $holidays, true)) {
                $shiftsOf[(string) $row->professional_id][] = ['branch' => (string) $row->branch_id, 'from' => Carbon::parse("{$date} {$row->starts_local}", $zone), 'to' => Carbon::parse("{$date} {$row->ends_local}", $zone)];
            }
        }

        $blocks = DB::table('availability_blocks')->where('tenant_id', $this->tenant->id)
            ->where('starts_at', '<', $this->end->toIso8601String())->where('ends_at', '>', $this->now->toIso8601String())
            ->get(['professional_id', 'branch_id', 'starts_at', 'ends_at']);
        $classes = ClassSessions::enabled($this->tenant) ? DB::table('class_sessions')->where('tenant_id', $this->tenant->id)->where('status', 'scheduled')
            ->when($this->branchId, fn ($q, $id) => $q->where('branch_id', $id))
            ->where('starts_at', '<', $this->end->toIso8601String())->where('ends_at', '>', $this->now->toIso8601String())
            ->orderBy('starts_at')->get(['professional_id', 'title', 'starts_at', 'ends_at']) : collect();
        $byPro = $this->today()->groupBy('professional_id');
        $ids = collect(array_keys($shiftsOf))->merge($byPro->keys())->merge($classes->pluck('professional_id'))->filter()->unique()->values();
        $step = max(5, (int) AppointmentFlow::rule($this->tenant, 'agenda.slot_interval'));
        $rank = ['busy' => 0, 'waiting' => 1, 'free' => 2, 'blocked' => 3, 'later' => 4, 'off' => 5];

        $rows = Professional::where('tenant_id', $this->tenant->id)->whereIn('id', $ids)->orderBy('display_name')->get()
            ->map(function (Professional $pro) use ($shiftsOf, $blocks, $classes, $byPro, $work, $step) {
                $mine = $byPro->get($pro->id, collect());
                $shift = $later = null;

                foreach ($shiftsOf[$pro->id] ?? [] as $turn) {
                    if ($turn['from']->lte($this->now) && $turn['to']->gt($this->now)) {
                        $shift ??= $turn;
                    } elseif ($turn['from']->gt($this->now)) {
                        $later ??= $turn;
                    }
                }

                $busy = $mine->first(fn (Appointment $a) => $this->attending($a));
                $here = $mine->first(fn (Appointment $a) => $a->status === AppointmentStatus::CheckedIn)
                    ?? $mine->first(fn (Appointment $a) => $a->status->isOpen() && $a->starts_at->lte($this->now) && $a->ends_at->gt($this->now));
                $class = $classes->first(fn (object $c) => $c->professional_id === $pro->id && Carbon::parse($c->starts_at)->lte($this->now));
                $next = $mine->first(fn (Appointment $a) => $a->starts_at->gt($this->now) && in_array($a->status, [AppointmentStatus::Pending, AppointmentStatus::Confirmed], true));
                $off = $blocks->filter(fn (object $b) => $b->professional_id === $pro->id || ($b->professional_id === null && $shift && ($b->branch_id === null || $b->branch_id === $shift['branch'])))
                    ->sortBy('starts_at')->values();
                $block = $off->first(fn (object $b) => Carbon::parse($b->starts_at)->lte($this->now));
                $minutes = (int) ($work['by_pro'][$pro->id] ?? 0);
                $booked = $mine->sum(fn (Appointment $a) => $a->starts_at->diffInMinutes($a->ends_at));
                $state = ['state' => 'off', 'until' => null, 'late' => false, 'who' => null, 'service' => null, 'appointment_id' => null, 'give' => null];

                if ($busy) {
                    $state = ['state' => 'busy', 'until' => $this->hour($busy->ends_at), 'late' => $busy->ends_at->lte($this->now), 'who' => $this->who($busy), 'service' => $busy->service?->getAttribute('name'), 'appointment_id' => $busy->id] + $state;
                } elseif ($class) {
                    $state = ['state' => 'busy', 'until' => $this->hour(Carbon::parse($class->ends_at)), 'who' => $class->title, 'service' => 'Clase'] + $state;
                } elseif ($here) {
                    $state = ['state' => 'waiting', 'until' => $this->hour($here->starts_at), 'who' => $this->who($here), 'service' => $here->service?->getAttribute('name'), 'appointment_id' => $here->id] + $state;
                } elseif ($block) {
                    $until = Carbon::parse($block->ends_at);
                    $state = ['state' => 'blocked', 'until' => $until->lt($this->end) ? $this->hour($until) : null] + $state;
                } elseif ($shift) {
                    $until = collect([$shift['to'], $next?->starts_at, ...$off->map(fn (object $b) => Carbon::parse($b->starts_at)), ...$classes->where('professional_id', $pro->id)->map(fn (object $c) => Carbon::parse($c->starts_at))])
                        ->filter()->sortBy(fn (Carbon $at) => $at->getTimestamp())->first();
                    $from = $this->now->copy()->setTimezone($this->tenant->zone())->startOfMinute();
                    $from->addMinutes(($step - $from->minute % $step) % $step);
                    $give = $this->user->allows('agenda.create') && $from->diffInMinutes($until, false) >= self::MIN_TURN;
                    $state = ['state' => 'free', 'until' => $this->hour($until), 'give' => $give ? ['date' => $from->toDateString(), 'time' => $from->format('H:i'), 'branch_id' => $shift['branch']] : null] + $state;
                } elseif ($later) {
                    $state = ['state' => 'later', 'until' => $this->hour($later['from'])] + $state;
                }

                return [
                    'id'        => $pro->id,
                    'name'      => $pro->display_name,
                    'photo'     => $pro->photo_url,
                    'count'     => $mine->count(),
                    'occupancy' => $minutes > 0 ? min(100, (int) round($booked * 100 / $minutes)) : null,
                    'next'      => $next ? ['who' => $this->who($next), 'at' => $this->hour($next->starts_at)] : null,
                ] + $state;
            })->all();
        usort($rows, fn (array $a, array $b) => $rank[$a['state']] <=> $rank[$b['state']]);

        return $rows;
    }

    private function pending(): array
    {
        $items = HomeBoard::pending($this->tenant, $this->user, $this->own, $this->branchId, $this->now);
        $items[] = ['key' => 'messages', 'count' => HomeMenu::messages($this->tenant, $this->user), 'href' => '/messages'];
        $items[] = ['key' => 'comments', 'count' => HomeMenu::comments($this->tenant, $this->user, $this->branchId), 'href' => '/surveys'];

        return array_values(array_filter($items, fn (array $item) => $item['count'] > 0));
    }

    private function toConfirm(): array
    {
        return $this->scope()->where('appointments.status', AppointmentFlow::PENDING)
            ->where('appointments.starts_at', '>=', $this->now->toIso8601String())->where('appointments.starts_at', '<', $this->end->copy()->addDay()->toIso8601String())
            ->orderBy('appointments.starts_at')->limit(self::TO_CONFIRM)->get()
            ->map(fn ($a) => $a instanceof Appointment ? $this->row($a) : [])->all();
    }

    private function commission(): ?float
    {
        if (!$this->own || !Commissions::enabled($this->tenant)) {
            return null;
        }

        return (float) (Commissions::byProfessional($this->tenant->id, $this->start->copy()->utc()->toIso8601String(), $this->end->copy()->utc()->toIso8601String(), null, $this->own)[$this->own] ?? 0);
    }

    public function present(): array
    {
        $agenda = $this->tenant->hasModule('agenda') && $this->user->allows('agenda.view');
        $growth = HomeGrowth::for($this->user);
        $work = $agenda ? WorkMinutes::compute($this->tenant, $this->start, $this->end, $this->branchId, $this->own) : ['total' => 0, 'by_pro' => []];
        $booked = $agenda ? $this->today()->sum(fn (Appointment $a) => $a->starts_at->diffInMinutes($a->ends_at)) : 0;
        [$moment, $headline] = $agenda ? $this->headline($work['total']) : ['none', 'Esto es lo que tienes por resolver hoy.'];

        return [
            'scope'         => $this->own ? 'own' : ($growth ? 'admin' : 'team'),
            'now'           => $this->local($this->now),
            'headline'      => $headline,
            'moment'        => $moment,
            'photo'         => self::photo($this->tenant),
            'agenda'        => $agenda,
            'figures'       => [
                'appointments' => $agenda ? $this->today()->count() : null,
                'collected'    => !$this->own && HomeGrowth::money($this->tenant, $this->user) ? HomeBoard::collected($this->tenant->id, Currency::of($this->tenant), $this->branchId, $this->start, $this->end) : null,
                'commission'   => $this->commission(),
                'occupancy'    => $agenda && $work['total'] > 0 ? min(100, (int) round($booked * 100 / $work['total'])) : null,
            ],
            'team'          => $agenda && !$this->own ? $this->team($work) : [],
            'upcoming'      => $agenda && !$this->own ? $this->toCome()->take(self::NEXT)->map(fn (Appointment $a) => $this->row($a))->all() : [],
            'pending'       => $this->pending(),
            'to_confirm'    => $agenda ? $this->toConfirm() : [],
            'tasks'         => TeamTasks::list($this->user, ['open' => true, 'limit' => self::TASKS]),
            'can_confirm'   => $this->user->allows('agenda.confirm'),
            'my_day'        => $agenda && $this->own ? HomeBoard::myDay($this->tenant, $this->user, $this->own, $this->branchId, $this->now) : null,
            'opportunities' => $growth ? array_column(HomeGrowth::opportunities($this->tenant, $this->user, $this->branchId), 'key') : null,
            'progress'      => $growth && $this->user->allows('reports.money'),
        ];
    }
}
