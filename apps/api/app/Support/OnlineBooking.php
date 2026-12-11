<?php

namespace App\Support;

use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class OnlineBooking
{
    public const NONE = 'none';
    public const NOTE = 'note';
    public const BLOCK = 'block';
    public const DEPOSIT = 'deposit';

    public static function canForgive(): bool
    {
        static $has = null;

        return $has ??= Schema::hasColumn('customers', 'booking_strikes_reset_at');
    }

    public static function policy(Tenant $tenant): array
    {
        $action = (string) AppointmentFlow::rule($tenant, 'booking.miss_action');

        return [
            'action'     => in_array($action, [self::NOTE, self::BLOCK, self::DEPOSIT], true) ? $action : self::NONE,
            'limit'      => max(1, (int) AppointmentFlow::rule($tenant, 'booking.miss_limit')),
            'block_days' => max(0, (int) AppointmentFlow::rule($tenant, 'booking.block_days')),
            'count_late_cancel' => (bool) AppointmentFlow::rule($tenant, 'booking.count_late_cancel'),
            'window_hours' => (int) AppointmentFlow::rule($tenant, 'cancel.window_hours'),
            'deposit_percent' => max(1, min(100, (int) AppointmentFlow::rule($tenant, 'booking.miss_deposit_percent'))),
        ];
    }

    public static function states(Tenant $tenant, array $customerIds): array
    {
        $policy = self::policy($tenant);

        if ($policy['action'] === self::NONE || $customerIds === []) {
            return [];
        }

        $rows = DB::table('appointments as a')
            ->join('customers as c', 'c.id', '=', 'a.customer_id')
            ->where('a.tenant_id', $tenant->id)
            ->whereIn('a.customer_id', $customerIds)
            ->where('a.source', 'online')
            ->where(fn ($q) => $q->where('a.status', AppointmentFlow::NO_SHOW)
                ->when($policy['count_late_cancel'], fn ($late) => $late->orWhere(fn ($w) => $w->where('a.status', AppointmentFlow::CANCELLED)
                    ->where('a.cancelled_by', 'customer')
                    ->whereRaw('a.cancelled_at > a.starts_at - make_interval(hours => ?)', [$policy['window_hours']]))))
            ->when(self::canForgive(), fn ($q) => $q->where(fn ($w) => $w->whereNull('c.booking_strikes_reset_at')->orWhereColumn('a.starts_at', '>', 'c.booking_strikes_reset_at')))
            ->groupBy('a.customer_id')
            ->selectRaw('a.customer_id, count(*) as misses, max(a.starts_at) as last_miss')
            ->get();

        $states = [];

        foreach ($rows as $row) {
            $last = Carbon::parse($row->last_miss);
            $limited = in_array($policy['action'], [self::BLOCK, self::DEPOSIT], true);
            $reached = $limited && (int) $row->misses >= $policy['limit'];
            $until = $reached && $policy['block_days'] > 0 ? $last->copy()->addDays($policy['block_days']) : null;
            $active = $reached && ($until === null || $until->isFuture());
            $blocked = $active && $policy['action'] === self::BLOCK;

            $states[$row->customer_id] = [
                'misses'        => (int) $row->misses,
                'last_miss_at'  => $last->toIso8601String(),
                'blocked'       => $blocked,
                'deposit_required' => $active && !$blocked,
                'blocked_until' => $active && $until ? $until->toIso8601String() : null,
                'limit'         => $limited ? $policy['limit'] : null,
            ];
        }

        return $states;
    }

    public static function lateCancelPreview(Tenant $tenant, \App\Models\Appointment $appointment): ?array
    {
        $policy = self::policy($tenant);
        $hoursLeft = now()->diffInMinutes($appointment->starts_at, false) / 60;

        if (!$policy['count_late_cancel'] || $policy['action'] === self::NONE || $appointment->source !== 'online'
            || !$appointment->customer_id || $hoursLeft <= 0 || $hoursLeft >= $policy['window_hours']
            || in_array($appointment->status, [...AppointmentFlow::RELEASED, AppointmentFlow::COMPLETED], true)) {
            return null;
        }

        $misses = (self::state($tenant, $appointment->customer_id)['misses'] ?? 0) + 1;

        return [
            'window_hours' => $policy['window_hours'],
            'misses'       => $misses,
            'limit'        => in_array($policy['action'], [self::BLOCK, self::DEPOSIT], true) ? $policy['limit'] : null,
            'block_days'   => $policy['block_days'],
            'would_block'  => $policy['action'] === self::BLOCK && $misses >= $policy['limit'],
            'would_deposit' => $policy['action'] === self::DEPOSIT && $misses >= $policy['limit'],
        ];
    }

    public static function strikeDeposit(Tenant $tenant, ?string $customerId, object $service, ?string $branchId = null): float
    {
        if (!$customerId || !(self::state($tenant, $customerId)['deposit_required'] ?? false)) {
            return 0.0;
        }

        $amount = PaymentLinks::depositAmount($service, $branchId);

        return $amount > 0 ? $amount : max(0, round(PaymentLinks::priceAt($service, $branchId) * self::policy($tenant)['deposit_percent'] / 100, 2));
    }

    public static function afterMiss(Tenant $tenant, \App\Models\Appointment $appointment, ?string $from, string $to, array $skip = []): void
    {
        try {
            if ($from === $to || $appointment->source !== 'online' || !$appointment->customer_id) {
                return;
            }

            $policy = self::policy($tenant);

            if ($policy['action'] === self::NONE) {
                return;
            }

            $late = $to === AppointmentFlow::CANCELLED && $policy['count_late_cancel'] && $appointment->cancelled_by === 'customer'
                && $appointment->cancelled_at && $appointment->cancelled_at->gt($appointment->starts_at->copy()->subHours($policy['window_hours']));

            if ($to !== AppointmentFlow::NO_SHOW && !$late) {
                return;
            }

            $state = self::state($tenant, $appointment->customer_id);

            if (!$state) {
                return;
            }

            $reached = $state['blocked'] || $state['deposit_required'];

            if (!in_array('messaging', $skip, true)) {
                $detail = $state['blocked'] ? self::blockedMessage($tenant, $state)
                    : ($state['deposit_required'] ? self::depositMessage($tenant, $state)
                    : ($state['limit'] ? 'Llevas ' . $state['misses'] . ' de ' . $state['limit'] . ' faltas permitidas a citas reservadas en línea. Si ya no puedes venir, cancela con tiempo desde el portal.' : 'Si ya no puedes venir a una cita, cancélala con tiempo desde el portal para darle el horario a otra persona.'));

                $customer = $appointment->customer()->first();

                Messaging::queue($tenant, 'booking_strike', $customer instanceof \App\Models\Customer ? $customer : null, ['Detalle' => $detail] + Messaging::appointmentVars($tenant, $appointment), [
                    'branch_id' => $appointment->branch_id, 'entity_type' => 'appointment', 'entity_id' => $appointment->id, 'dedupe_key' => "strike:{$appointment->id}",
                ]);
            }

            if ($reached && !in_array('notify', $skip, true) && Notifier::available()) {
                $customer = $appointment->customer()->first();
                $title = Person::name($customer) . ($state['blocked'] ? ' ya no puede reservar en línea' : ' deberá pagar adelanto para reservar en línea');
                $body = "Llegó a {$state['misses']} " . ($state['misses'] === 1 ? 'falta' : 'faltas') . ' en citas reservadas en línea. Puedes perdonarlas desde su ficha.';
                $users = array_unique([...Notifier::adminIds($tenant->id), ...Notifier::managerIds($tenant->id, $appointment->branch_id)]);

                foreach ($users as $userId) {
                    Notifier::send($tenant->id, $userId, 'customer.booking_blocked', $title, $body, "/customers/{$appointment->customer_id}", 'customer', $appointment->customer_id, "booking-blocked:{$appointment->customer_id}:{$state['misses']}");
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function depositMessage(Tenant $tenant, array $state): string
    {
        return 'Por ' . ($state['misses'] === 1 ? 'una inasistencia' : "{$state['misses']} inasistencias") . ' a citas reservadas en línea, para reservar por aquí debes pagar un adelanto. Se descuenta del total el día de tu cita.';
    }

    public static function state(Tenant $tenant, string $customerId): ?array
    {
        return self::states($tenant, [$customerId])[$customerId] ?? null;
    }

    public static function blockedMessage(Tenant $tenant, array $state): string
    {
        $until = $state['blocked_until'] ? Carbon::parse($state['blocked_until'])->setTimezone($tenant->timezone ?? 'America/Lima') : null;

        $late = self::policy($tenant)['count_late_cancel'];

        return 'Por ' . ($state['misses'] === 1 ? ($late ? 'una inasistencia o cancelación tardía' : 'una inasistencia') : ($late ? "{$state['misses']} inasistencias o cancelaciones tardías" : "{$state['misses']} inasistencias")) . ' a citas reservadas en línea, '
            . ($until ? 'no puedes reservar por aquí hasta el ' . $until->format('d/m/Y') . '.' : 'ya no puedes reservar por aquí.')
            . ' Comunícate con la sede para agendar.';
    }
}
