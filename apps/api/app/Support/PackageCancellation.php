<?php

namespace App\Support;

use App\Models\Appointment;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class PackageCancellation
{
    public static function cancelPlan(Tenant $tenant, object $package, string $reason, ?User $user): array
    {
        $codes = self::cancelAppointments($tenant, $package, "Se anuló el {$package->name}", $user);

        DB::table('customer_packages')->where('id', $package->id)->update([
            'status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => mb_substr($reason, 0, 255), 'updated_at' => now(),
        ]);

        Packages::event($package, 'cancelled', $reason . ($codes ? ' · Se cancelaron las citas ' . implode(', ', $codes) . '.' : ''), $user);

        return $codes;
    }

    public static function refundQuote(Tenant $tenant, object $package): array
    {
        $items = Packages::items([$package->id])[$package->id] ?? collect();
        $c = Packages::conditions($package);
        $price = round((float) $package->price, 2);
        $currency = $package->currency ?? Currency::of($tenant);
        $total = (int) $items->sum('sessions_total');
        $used = (int) $items->sum('sessions_used');
        $usedValue = round((float) $items->sum(fn ($i) => (int) $i->sessions_used * (float) $i->unit_price), 2);
        $format = fn (float $v) => Currency::format($v, $currency);

        [$amount, $explain] = match ($c['refund_policy']) {
            'none' => [0.0, 'Este paquete se vendió sin devolución de dinero.'],
            'unused_package' => [
                $total > 0 ? round($price * ($total - $used) / $total, 2) : 0.0,
                "Pagó {$format($price)} por " . Packages::sessions($total) . ' y usó ' . $used . '. Se devuelven las ' . ($total - $used) . " que faltan, al precio del paquete.",
            ],
            default => [
                max(0.0, round($price - $usedValue, 2)),
                "Pagó {$format($price)}. " . ($used > 0
                    ? 'Usó ' . Packages::sessions($used) . ' a su precio normal: ' . $format($usedValue) . '. Se devuelve el resto.'
                    : 'Aún no usó ninguna sesión: se devuelve todo.'),
            ],
        };

        $sale = $package->sale_id ? DB::table('sales')->where('id', $package->sale_id)->first() : null;
        $blocked = null;
        $max = $amount;

        if ($amount > 0) {
            if (!$sale) {
                $blocked = 'Este paquete no tiene una venta registrada en el sistema: si corresponde devolver dinero, hazlo por fuera y anúlalo sin devolución.';
            } else {
                $state = Refunds::availability($tenant, $sale);
                $blocked = $state['blocked'];
                $max = min($amount, $state['available']);
            }
        }

        return [
            'policy'       => $c['refund_policy'],
            'policy_label' => Packages::REFUND_POLICIES[$c['refund_policy']] ?? $c['refund_policy'],
            'amount'       => round(max(0, $max), 2),
            'suggested'    => $amount,
            'explain'      => $explain,
            'currency'     => $currency,
            'blocked'      => $blocked,
            'sale'         => $sale ? ['id' => $sale->id, 'code' => $sale->code] : null,
        ];
    }

    public static function cancelAppointments(Tenant $tenant, object $package, string $reason, ?User $user): array
    {
        $codes = [];

        $appointments = Appointment::where('customer_package_id', $package->id)
            ->whereNotIn('status', array_merge(AppointmentFlow::RELEASED, [AppointmentFlow::COMPLETED]))
            ->whereNotIn('id', DB::table('package_usages')->whereNotNull('appointment_id')->select('appointment_id'))
            ->get();

        foreach ($appointments as $appointment) {
            $from = $appointment->status->value;
            $appointment->update([
                'customer_package_id' => null,
                'status'              => AppointmentFlow::CANCELLED,
                'cancelled_at'        => now(),
                'cancel_reason'       => mb_substr($reason, 0, 255),
                'cancelled_by'        => 'staff',
            ]);

            AppointmentEvents::record($appointment, $from, AppointmentFlow::CANCELLED, $user, $reason, AppointmentEvents::QUIET);

            $codes[] = $appointment->code;
        }

        return $codes;
    }

    public static function cancel(Tenant $tenant, string $packageId, array $data, User $user): array
    {
        $package = Packages::lock($tenant->id, $packageId);

        if (!empty($package->quote_id)) {
            Packages::fail('reason', "El {$package->name} se anula desde su presupuesto: ahí se calcula qué se devuelve o se cobra según la regla de tu empresa.");
        }

        if (!in_array($package->status, ['active', 'expired'], true)) {
            Packages::fail('reason', "El paquete {$package->code} está " . mb_strtolower(Packages::STATUS_LABELS[$package->status] ?? $package->status) . ': no se anula.');
        }

        $reason = trim($data['reason']);
        $amount = !empty($data['refund']) ? round((float) ($data['amount'] ?? 0), 2) : 0.0;

        if ($amount > 0 && ($blocked = self::refundQuote($tenant, $package)['blocked'])) {
            Packages::fail('amount', $blocked);
        }

        $sale = $amount > 0 && $package->sale_id ? DB::table('sales')->where('id', $package->sale_id)->first() : null;
        $max = $sale ? round(min(max(0, (float) $package->price - (float) $package->refunded_amount), Refunds::availability($tenant, $sale)['available']), 2) : 0.0;

        if ($amount > $max + 0.001) {
            Packages::fail('amount', "Por el {$package->name} se pagó " . Currency::format((float) $package->price, $package->currency ?? Currency::of($tenant)) . ': se puede devolver hasta ' . Currency::format($max, $package->currency ?? Currency::of($tenant)) . '.');
        }

        $codes = self::cancelAppointments($tenant, $package, "Se anuló el paquete {$package->code}", $user);

        DB::table('customer_packages')->where('id', $package->id)->update([
            'status'          => 'cancelled',
            'cancelled_at'    => now(),
            'cancel_reason'   => mb_substr($reason, 0, 255),
            'refunded_amount' => round((float) $package->refunded_amount + $amount, 2),
            'updated_at'      => now(),
        ]);

        if ($amount > 0) {
            Refunds::refund($tenant, $package->sale_id, [
                'amount'          => $amount,
                'method'          => $data['method'],
                'reason'          => "Anulación del paquete {$package->code}: {$reason}",
                'cash_session_id' => $data['cash_session_id'] ?? null,
                'from_package'    => true,
            ], $user);
        }

        Packages::event($package, 'cancelled', $reason . ($codes ? ' · Se cancelaron las citas ' . implode(', ', $codes) . '.' : ''), $user);

        if ($amount > 0) {
            Packages::event($package, 'refunded', 'Devolución de ' . Currency::format($amount, $package->currency) . ' por ' . (Sales::METHODS[$data['method']] ?? Sales::OTHER_METHODS[$data['method']] ?? $data['method']) . '.', $user, null, $amount);
        }

        return ['cancelled_appointments' => $codes, 'refunded' => $amount];
    }
}
