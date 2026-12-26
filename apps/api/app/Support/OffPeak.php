<?php

namespace App\Support;

use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Service;
use App\Models\Tenant;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class OffPeak
{
    public static function rules(string $tenantId, ?string $branchId): Collection
    {
        return DB::table('off_peak_prices')
            ->where('tenant_id', $tenantId)
            ->where('active', true)
            ->where(fn ($q) => $q->whereNull('branch_id')->when($branchId, fn ($q) => $q->orWhere('branch_id', $branchId)))
            ->get()
            ->map(function (object $rule) {
                $rule->weekdays = array_map('intval', (array) json_decode((string) $rule->weekdays, true));
                $rule->service_ids = $rule->service_ids === null ? null : (array) json_decode((string) $rule->service_ids, true);

                return $rule;
            });
    }

    public static function percentAt(Collection $rules, string $serviceId, CarbonInterface $local): ?int
    {
        $time = $local->format('H:i');
        $date = $local->format('Y-m-d');
        $best = $rules
            ->filter(fn (object $rule) => in_array($local->dayOfWeek, $rule->weekdays, true)
                && $rule->starts_local <= $time && $time < $rule->ends_local
                && ($rule->ends_on === null || $date <= substr((string) $rule->ends_on, 0, 10))
                && ($rule->service_ids === null || in_array($serviceId, $rule->service_ids, true)))
            ->max('percent');

        return $best ? (int) $best : null;
    }

    public static function discounted(float $price, int $percent): float
    {
        return round((int) round($price * 100) * (100 - $percent) / 100) / 100;
    }

    public static function quote(Tenant $tenant, object $service, Branch $branch, CarbonInterface $start, ?Collection $rules = null, ?float $list = null): array
    {
        $list ??= PaymentLinks::priceAt($service, $branch->id);
        $local = $start->copy()->setTimezone(AppointmentScheduler::timezone($branch, $tenant));
        $percent = $list > 0 ? self::percentAt($rules ?? self::rules($tenant->id, $branch->id), $service->id, $local) : null;

        return [
            'price'            => $percent ? self::discounted($list, $percent) : round($list, 2),
            'list_price'       => $percent ? round($list, 2) : null,
            'off_peak_percent' => $percent,
        ];
    }

    public static function offers(Tenant $tenant, object $service, Branch $branch, string $date, iterable $times, ?callable $deposit = null): object
    {
        $rules = self::rules($tenant->id, $branch->id);

        if ($rules->isEmpty()) {
            return (object) [];
        }

        $zone = AppointmentScheduler::timezone($branch, $tenant);
        $list = PaymentLinks::priceAt($service, $branch->id);
        $offers = [];

        foreach ($times as $time) {
            $quote = self::quote($tenant, $service, $branch, Carbon::createFromFormat('Y-m-d H:i', "{$date} {$time}", $zone), $rules, $list);

            if ($quote['off_peak_percent']) {
                $offers[$time] = $quote + ($deposit ? ['deposit_amount' => $deposit($quote['price'])] : []);
            }
        }

        return (object) $offers;
    }

    public static function pricedByHand(Appointment $appointment, Service $service): bool
    {
        $price = (float) $appointment->price;
        $expected = $appointment->off_peak_percent && $appointment->list_price !== null
            ? self::discounted((float) $appointment->list_price, $appointment->off_peak_percent)
            : (float) $service->priceAt($appointment->branch_id);

        return abs($price - $expected) >= 0.005;
    }

    public static function recalculates(Appointment $appointment, Service $service): bool
    {
        return !$appointment->customer_package_id
            && !Sales::ofAppointment($appointment->tenant_id, $appointment->id)
            && !self::pricedByHand($appointment, $service);
    }

    public static function moved(Tenant $tenant, Appointment $appointment, Service $service, Branch $branch, CarbonInterface $start): array
    {
        $nothing = ['columns' => [], 'change' => null];
        $otherBranch = $branch->id !== $appointment->branch_id;

        if ($appointment->customer_package_id || (!$otherBranch && self::pricedByHand($appointment, $service))) {
            return $nothing;
        }

        $old = round((float) $appointment->price, 2);
        $quote = self::quote($tenant, $service, $branch, $start, null, $otherBranch ? null : (float) ($appointment->list_price ?? $appointment->price));
        $new = $quote['price'];
        $currency = Currency::of($tenant);
        $before = Currency::format($old, $currency);
        $after = Currency::format($new, $currency);

        if (abs($old - $new) < 0.005) {
            return Sales::ofAppointment($tenant->id, $appointment->id) ? $nothing : ['columns' => $quote, 'change' => null];
        }

        if ($sale = Sales::ofAppointment($tenant->id, $appointment->id)) {
            $why = (float) ($sale->paid ?? 0) > 0
                ? 'ya hay un cobro'
                : "ya tiene la venta {$sale->code} abierta con ese precio";

            return ['columns' => [], 'change' => [
                'kept'      => true,
                'old_price' => $old,
                'new_price' => $new,
                'message'   => "El precio se mantuvo en {$before} porque {$why}; " . ($otherBranch ? 'en la sede nueva' : 'a la hora nueva') . " cuesta {$after}.",
            ]];
        }

        $reason = match (true) {
            $quote['off_peak_percent'] !== null => ", porque a esa hora se aplica {$quote['off_peak_percent']} % de descuento",
            $otherBranch                        => ', que es lo que cuesta en la sede nueva',
            default                             => ', porque a esa hora ya no se aplica el descuento',
        };

        return ['columns' => $quote, 'change' => [
            'kept'      => false,
            'old_price' => $old,
            'new_price' => $new,
            'message'   => "El precio cambió de {$before} a {$after}{$reason}.",
        ]];
    }
}
