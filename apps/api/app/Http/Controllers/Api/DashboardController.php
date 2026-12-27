<?php

namespace App\Http\Controllers\Api;

use App\Enums\AppointmentStatus;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\AppointmentStatusHistory;
use App\Models\Customer;
use App\Models\Professional;
use App\Models\Tenant;
use App\Models\User;
use App\Support\AppointmentFlow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use App\Support\Access;
use App\Support\Currency;

class DashboardController extends Controller
{
    public const PERIODS = [7, 30, 90];

    private const LOCAL_FORMAT = 'Y-m-d\TH:i';

    public function show(Request $request)
    {
        $user = $request->user();
        $tenant = $user->tenant;
        abort_unless($tenant instanceof Tenant, 403, 'Esta cuenta no pertenece a una empresa.');
        $tenant->loadMissing(['settings', 'activeSubscription.plan']);

        $timezone = $tenant->zone();
        $own = $this->ownProfessionalId($user);
        $limit = Access::branchLimit($user);
        $requested = $request->query('branch_id');
        if (!$limit && is_string($requested) && \Illuminate\Support\Str::isUuid($requested) && \App\Models\Branch::where('tenant_id', $tenant->id)->whereKey($requested)->exists()) {
            $limit = $requested;
        }
        $days = in_array((int) $request->query('days'), self::PERIODS, true) ? (int) $request->query('days') : 30;
        $now = now($timezone);
        $dayStart = $now->copy()->startOfDay();
        $dayEnd = $dayStart->copy()->addDay();
        $local = fn (?Carbon $date) => $date?->copy()->setTimezone($timezone)->format(self::LOCAL_FORMAT);

        $appointments = fn (): Builder => Appointment::where('appointments.tenant_id', $tenant->id)
            ->when($own, fn ($q) => $q->where('appointments.professional_id', $own))
            ->when($limit, fn ($q, $id) => $q->where('appointments.branch_id', $id));
        $between = fn (Builder $q, Carbon $from, Carbon $to): Builder => $q->where('appointments.starts_at', '>=', $from->toIso8601String())->where('appointments.starts_at', '<', $to->toIso8601String());
        $who = fn (?Appointment $a) => $a ? ($a->dependent?->name ?? ($a->customer ? \App\Support\Person::name($a->customer) : null)) : null;

        $today = $between($appointments(), $dayStart, $dayEnd)->with(['customer', 'dependent', 'service', 'professional', 'branch'])->orderBy('starts_at')->get();
        $active = $today->whereNotIn('status', AppointmentStatus::RELEASED);
        $completed = $today->where('status', AppointmentFlow::COMPLETED);
        $lastWeek = $between($appointments(), $dayStart->copy()->subWeek(), $dayEnd->copy()->subWeek())->whereNotIn('status', AppointmentFlow::RELEASED)->count();

        $work = \App\Support\WorkMinutes::compute($tenant, $dayStart, $dayStart->copy()->addDay(), $limit, $own);
        $scheduled = $work['total'];
        $booked = $active->sum(fn (Appointment $a) => $a->starts_at->diffInMinutes($a->ends_at));
        $bookedByPro = [];

        foreach ($active as $a) {
            if ($a instanceof Appointment) {
                $bookedByPro[$a->professional_id] = ($bookedByPro[$a->professional_id] ?? 0) + $a->starts_at->diffInMinutes($a->ends_at);
            }
        }

        $proIds = collect(array_keys($work['by_pro']))->merge(array_keys($bookedByPro))->filter()->unique()->values();
        $proNames = $own ? collect() : \App\Models\Professional::where('tenant_id', $tenant->id)->whereIn('id', $proIds)->pluck('display_name', 'id');
        $byProfessional = $own ? [] : $proIds->map(fn ($id) => [
            'id'        => $id,
            'name'      => $proNames[$id] ?? null,
            'scheduled' => (int) ($work['by_pro'][$id] ?? 0),
            'booked'    => (int) ($bookedByPro[$id] ?? 0),
            'occupancy' => ($work['by_pro'][$id] ?? 0) > 0 ? min(100, (int) round(($bookedByPro[$id] ?? 0) * 100 / $work['by_pro'][$id])) : null,
        ])->filter(fn ($row) => $row['name'] !== null)->sortByDesc(fn ($row) => $row['occupancy'] ?? -1)->values()->all();

        $upcoming = $today->filter(fn (Appointment $a) => $a->status->isOpen() && $a->ends_at->gte($now))->take(8)->values();
        $branches = $own ? collect() : $active->groupBy('branch_id')->map(fn ($group) => ['name' => $group->first()->branch?->name, 'count' => $group->count()])->sortByDesc('count')->values();

        $monthAgo = $dayStart->copy()->subDays($days - 1);
        $currency = Currency::of($tenant);
        $value = "coalesce(sum(price) filter (where appointments.currency = '{$currency}'), 0) as value";
        $byStatus = $between($appointments(), $monthAgo, $now)->select('appointments.status', DB::raw('count(*) as total'), DB::raw($value))->groupBy('status')->get()->keyBy('status');
        $attended = (int) ($byStatus[AppointmentFlow::COMPLETED]->total ?? 0);
        $noShow = (int) ($byStatus[AppointmentFlow::NO_SHOW]->total ?? 0);
        $cancelled = (int) ($byStatus[AppointmentFlow::CANCELLED]->total ?? 0);

        $topServices = $between($appointments(), $monthAgo, $now)->whereNotIn('appointments.status', AppointmentFlow::RELEASED)
            ->join('services', 'services.id', '=', 'appointments.service_id')
            ->select('services.name', DB::raw('count(*) as total'))
            ->groupBy('services.name')->orderByDesc('total')->orderBy('services.name')->limit(3)->get();

        $monthStart = $now->copy()->startOfMonth();
        $newCustomers = Customer::where('tenant_id', $tenant->id)->where('created_at', '>=', $monthStart->toIso8601String())->count();
        $newCustomersBefore = Customer::where('tenant_id', $tenant->id)
            ->where('created_at', '>=', $monthStart->copy()->subMonthNoOverflow()->toIso8601String())
            ->where('created_at', '<', $monthStart->toIso8601String())->count();

        $agenda = $user->allows('agenda.view');
        $pending = \App\Support\HomeBoard::pending($tenant, $user, $own, $limit, $now, $days);

        $activity = AppointmentStatusHistory::where('tenant_id', $tenant->id)
            ->where('created_at', '<=', $now->toIso8601String())
            ->when($own, fn ($q) => $q->whereHas('appointment', fn ($q) => $q->where('professional_id', $own)))
            ->with(['appointment.customer', 'appointment.dependent', 'appointment.service', 'actor', 'customerActor'])
            ->orderByDesc('created_at')->limit(8)->get();

        $money = $own || $user->allows('reports.money') || $user->allows('sales.view');
        $revenue = !$own && $money && $tenant->hasModule('pos') ? \App\Support\HomeBoard::revenue($tenant, $limit, $dayStart) : null;
        $stockList = $tenant->hasModule('inventory') && ($user->allows('products.view') || $user->allows('inventory.view')) && AppointmentFlow::rule($tenant, 'inventory.alert_min_stock') ? \App\Support\HomeBoard::lowStock($tenant, $limit) : [];

        return response()->json([
            'scope' => $own ? 'own' : 'company',
            'period_days' => $days,
            'branch_id' => $limit,
            'branch_locked' => Access::branchLimit($user) !== null,
            'agenda' => $agenda,
            'money' => $money,
            'today' => [
                'total'        => $active->count(),
                'last_week'    => $lastWeek,
                'completed'    => $completed->count(),
                'value'        => !$money ? null : ($own ? round((float) $completed->filter(fn ($a) => ($a->currency ?? $currency) === $currency)->sum('price'), 2) : \App\Support\HomeBoard::collected($tenant->id, $currency, $limit, $dayStart, $dayEnd)),
                'waiting'      => $today->where('status', AppointmentFlow::CHECKED_IN)->count(),
                'in_progress'  => $today->where('status', AppointmentFlow::IN_PROGRESS)->count(),
                'to_confirm'   => $today->where('status', AppointmentFlow::PENDING)->filter(fn (Appointment $a) => $a->starts_at->gte($now))->count(),
                'released'     => $today->whereIn('status', AppointmentStatus::RELEASED)->count(),
                'occupancy'    => $scheduled > 0 ? min(100, (int) round($booked * 100 / $scheduled)) : null,
                'occupancy_by_professional' => $byProfessional,
                'branches'     => $branches,
                'upcoming'     => ($agenda ? $upcoming : $upcoming->take(0))->map(fn (Appointment $a) => [
                    'id'           => $a->id,
                    'starts_at'    => $local($a->starts_at),
                    'who'          => $who($a),
                    'service'      => $a->service?->name,
                    'professional' => $a->professional?->display_name,
                    'branch'       => $a->branch?->name,
                    'status'       => $a->status->value,
                    'status_name'  => AppointmentFlow::name($tenant, $a->status),
                    'source'       => \App\Support\HomeBoard::source($a->source),
                    'customer_id'  => $a->customer_id,
                ]),
            ],
            'month' => [
                'attended'             => $attended,
                'no_show'              => $noShow,
                'cancelled'            => $cancelled,
                'attendance'           => $attended + $noShow > 0 ? (int) round($attended * 100 / ($attended + $noShow)) : null,
                'value'                => !$money ? null : ($own ? round((float) ($byStatus[AppointmentFlow::COMPLETED]->value ?? 0), 2) : \App\Support\HomeBoard::collected($tenant->id, $currency, $limit, $monthAgo, $dayEnd)),
                'new_customers'        => $newCustomers,
                'new_customers_before' => $newCustomersBefore,
                'top_services'         => $topServices->map(fn ($row) => ['name' => $row->name, 'count' => (int) $row->total]),
                'ticket'               => $revenue['ticket'] ?? null,
                'sales'                => $revenue['sales'] ?? null,
                'other_currencies'     => $money && !$own ? $this->otherCollected((string) $user->tenant_id, $currency, $limit, $monthAgo, $dayEnd) : [],
            ],
            'revenue'   => $revenue['days'] ?? null,
            'low_stock' => $stockList,
            'marketing' => $own ? null : \App\Support\HomeBoard::marketing($tenant, $user),
            'assistant' => $own ? null : \App\Support\HomeBoard::assistant($tenant, $user),
            'my_day'    => $own ? \App\Support\HomeBoard::myDay($tenant, $user, $own, $limit, $now) : null,
            'pending'  => $pending,
            'activity' => ($agenda ? $activity : $activity->take(0))->map(fn (AppointmentStatusHistory $event) => [
                'at'      => $local($event->created_at),
                'from'    => $event->from_status,
                'to'      => $event->to_status,
                'to_name' => AppointmentFlow::name($tenant, $event->to_status),
                'by'      => $event->actor ? \App\Support\Person::name($event->actor) : null,
                'by_customer' => (bool) $event->actor_customer_id,
                'code'    => $event->appointment?->code,
                'who'     => $who($event->appointment),
                'customer_id' => $event->appointment?->customer_id,
                'service' => $event->appointment?->service?->name,
            ]),
        ]);
    }

    private function otherCollected(string $tenantId, string $currency, ?string $branchId, Carbon $from, Carbon $to): array
    {
        return DB::table('payments')
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['confirmed', 'refunded'])
            ->where('currency', '!=', $currency)
            ->when($branchId, fn ($q, $id) => $q->where('branch_id', $id))
            ->whereRaw('coalesce(confirmed_at, created_at) >= ?', [$from->copy()->utc()->toIso8601String()])
            ->whereRaw('coalesce(confirmed_at, created_at) < ?', [$to->copy()->utc()->toIso8601String()])
            ->groupBy('currency')->selectRaw('currency, sum(amount) AS amount')->get()
            ->filter(fn ($row) => round((float) $row->amount, 2) != 0)
            ->map(function ($row) use ($tenantId, $currency) {
                $code = trim($row->currency);
                $rate = Currency::rateBetween($tenantId, $code, $currency);
                $amount = round((float) $row->amount, 2);

                return Currency::present($code) + ['amount' => $amount, 'equivalent' => $rate !== null ? round($amount * $rate, 2) : null];
            })->values()->all();
    }

    private function ownProfessionalId(User $user): ?string
    {
        if ($user->isTenantAdmin() || !$user->roles()->where('slug', 'professional')->exists()) {
            return null;
        }

        return Professional::where('tenant_id', $user->tenant_id)->where('user_id', $user->id)->value('id')
            ?? '00000000-0000-0000-0000-000000000000';
    }
}
