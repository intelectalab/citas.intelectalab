<?php

namespace App\Support;

use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Professional;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class NextVisit
{
    public const DEFAULT_DAYS = 30;
    public const VISITS = 6;
    public const WINDOW = 14;
    public const OPTIONS = 3;

    public static function forSale(Tenant $tenant, object $sale, User $user): array
    {
        $empty = ['existing' => null, 'service_id' => null, 'options' => []];

        if (!$sale->customer_id || in_array($sale->status, ['void', 'refunded'], true)) {
            return $empty;
        }

        $visit = Appointment::where('tenant_id', $tenant->id)
            ->where('customer_id', $sale->customer_id)
            ->whereIn('id', DB::table('sale_items')->where('sale_id', $sale->id)->whereNotNull('appointment_id')->select('appointment_id'))
            ->whereNotIn('status', AppointmentFlow::RELEASED)
            ->with(['service.status', 'branch', 'customer'])
            ->orderByDesc('starts_at')
            ->first();

        $done = $visit?->service;
        $branch = $visit?->branch;

        if (!$visit || !$done instanceof Service || !$branch instanceof Branch || $done->kind === Service::KIND_GROUP) {
            return $empty;
        }

        if ($existing = self::upcoming($tenant, $sale)) {
            return ['existing' => $existing, 'service_id' => null, 'options' => []];
        }

        $service = self::service($tenant, $done, $branch);

        if (!$service) {
            return $empty;
        }

        $zone = AppointmentScheduler::timezone($branch, $tenant);
        $visits = Appointment::where('tenant_id', $tenant->id)
            ->where('customer_id', $visit->customer_id)
            ->where('service_id', $visit->service_id)
            ->where('status', AppointmentFlow::COMPLETED)
            ->when($visit->customer_dependent_id, fn ($q, $id) => $q->where('customer_dependent_id', $id))
            ->orderByDesc('starts_at')
            ->limit(self::VISITS)
            ->get(['id', 'starts_at'])
            ->map(fn (Appointment $a) => $a->starts_at->copy()->setTimezone($zone));

        $days = (int) ($done->recall_days ?: 0) ?: self::usualDays($visits->map(fn ($at) => $at->copy()->startOfDay())->all());
        $time = self::usualTime($visits->isEmpty() ? [$visit->starts_at->copy()->setTimezone($zone)] : $visits->all());
        $tomorrow = now($zone)->startOfDay()->addDay();
        $from = Carbon::instance($visit->starts_at->copy()->setTimezone($zone)->startOfDay()->addDays($days)->max($tomorrow));
        $own = Access::ownProfessionalId($user);

        if ($own !== null && $own !== $visit->professional_id) {
            return $empty;
        }

        $professional = Professional::where('tenant_id', $tenant->id)->with('status')->find($visit->professional_id);
        $options = $professional ? self::search($tenant, $service, $branch, $from, $time, $professional) : [];

        if ($options === [] && $own === null) {
            $options = self::search($tenant, $service, $branch, $from, $time, null);
        }

        return [
            'existing'              => null,
            'service_id'            => $options ? $service->id : null,
            'service_name'          => $service->name,
            'customer_id'           => $visit->customer_id,
            'customer_name'         => Person::name($visit->customer),
            'customer_dependent_id' => $visit->customer_dependent_id,
            'currency'              => Currency::of($tenant),
            'options'               => $options,
        ];
    }

    private static function upcoming(Tenant $tenant, object $sale): ?array
    {
        $next = Appointment::where('tenant_id', $tenant->id)
            ->where('customer_id', $sale->customer_id)
            ->whereNotIn('id', DB::table('sale_items')->where('sale_id', $sale->id)->whereNotNull('appointment_id')->select('appointment_id'))
            ->whereIn('status', [AppointmentFlow::PENDING, AppointmentFlow::CONFIRMED])
            ->where('starts_at', '>', now()->toIso8601String())
            ->with(['service:id,name', 'professional:id,display_name', 'branch'])
            ->orderBy('starts_at')
            ->first();

        $branch = $next?->branch;
        $service = $next?->service;
        $professional = $next?->professional;

        return $next ? [
            'id'           => $next->id,
            'code'         => $next->code,
            'starts_at'    => $next->starts_at->toIso8601String(),
            'starts_local' => $next->starts_at->copy()->setTimezone(AppointmentScheduler::timezone($branch instanceof Branch ? $branch : new Branch(), $tenant))->format('Y-m-d\TH:i'),
            'service'      => $service instanceof Service ? $service->name : null,
            'professional' => $professional instanceof Professional ? $professional->display_name : null,
        ] : null;
    }

    private static function service(Tenant $tenant, Service $same, Branch $branch): ?Service
    {
        $control = $same->recall_service_id ? Service::where('tenant_id', $tenant->id)->find($same->recall_service_id) : null;

        foreach ([$control, $same] as $candidate) {
            if ($candidate && $candidate->kind !== Service::KIND_GROUP && !Inactive::is($candidate) && $candidate->offeredAt($branch->id)) {
                return $candidate;
            }
        }

        return null;
    }

    public static function usualDays(array $dates): int
    {
        $gaps = [];

        for ($i = 0; $i < count($dates) - 1; $i++) {
            $gap = (int) round(abs($dates[$i]->diffInDays($dates[$i + 1])));

            if ($gap >= 3 && $gap <= 365) {
                $gaps[] = $gap;
            }
        }

        return count($gaps) >= 2 ? (int) round((float) collect($gaps)->median()) : self::DEFAULT_DAYS;
    }

    private static function usualTime(array $dates): int
    {
        return (int) round((float) collect($dates)->map(fn ($at) => $at->hour * 60 + $at->minute)->median());
    }

    private static function search(Tenant $tenant, Service $service, Branch $branch, Carbon $from, int $time, ?Professional $professional): array
    {
        $scheduler = new AppointmentScheduler($tenant);
        $rules = OffPeak::rules($tenant->id, $branch->id);
        $minutes = fn (string $t) => ((int) substr($t, 0, 2)) * 60 + (int) substr($t, 3, 2);
        $options = [];

        for ($i = 0; $i < self::WINDOW && count($options) < self::OPTIONS; $i++) {
            $day = $from->copy()->addDays($i);
            $best = collect($scheduler->slots($service, $branch, $day, $professional))
                ->flatMap(fn (array $group) => array_map(fn (string $slot) => ['time' => $slot, 'professional' => $group['professional']], $group['slots']))
                ->sortBy(fn (array $slot) => abs($minutes($slot['time']) - $time) * 2 + ($minutes($slot['time']) < $time ? 1 : 0))
                ->first();

            if (!$best) {
                continue;
            }

            $start = $day->copy()->setTimeFromTimeString($best['time']);
            $quote = OffPeak::quote($tenant, $service, $branch, $start, $rules);
            $options[] = [
                'starts_at'         => $start->toIso8601String(),
                'ends_at'           => $start->copy()->addMinutes((int) $service->duration_minutes)->toIso8601String(),
                'starts_local'      => $start->format('Y-m-d\TH:i'),
                'professional_id'   => $best['professional']['id'],
                'professional_name' => $best['professional']['display_name'],
                'branch_id'         => $branch->id,
                'price'             => number_format($quote['price'], 2, '.', ''),
                'list_price'        => $quote['list_price'] !== null ? number_format($quote['list_price'], 2, '.', '') : null,
                'off_peak_percent'  => $quote['off_peak_percent'],
            ];
        }

        return $options;
    }
}
