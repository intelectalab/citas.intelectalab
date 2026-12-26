<?php

namespace App\Support;

use App\Enums\SubscriptionStatus;
use App\Models\SaaSPlan;
use App\Models\Subscription;
use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class PlanChanges
{
    public const LIMITS = [
        'users'         => ['label' => 'Usuarios', 'fix' => 'desactiva cuentas en Usuarios y roles'],
        'branches'      => ['label' => 'Sedes', 'fix' => 'desactiva sedes en Sedes'],
        'professionals' => ['label' => 'Profesionales', 'fix' => 'desactiva profesionales en Profesionales'],
    ];

    public static function monthly(?SaaSPlan $plan, string $cycle): float
    {
        $price = Subscriptions::price($plan, $cycle);

        return round($cycle === 'yearly' ? $price / 12 : $price, 2);
    }

    public static function exceeded(Tenant $tenant, SaaSPlan $plan): array
    {
        $usage = $tenant->usage();
        $pros = $tenant->vocabulary()['pros'] ?? 'Profesionales';
        $out = [];
        $limits = Addons::extend($tenant->id, $plan->limits);

        foreach (self::LIMITS as $key => $info) {
            $limit = $limits[$key] ?? null;

            if (is_numeric($limit) && (int) $limit >= 0 && ($usage[$key] ?? 0) > (int) $limit) {
                $out[] = ['key' => $key, 'label' => $key === 'professionals' ? $pros : $info['label'], 'used' => (int) $usage[$key], 'limit' => (int) $limit, 'fix' => $key === 'professionals' ? 'desactiva a alguien en ' . $pros : $info['fix']];
            }
        }

        return $out;
    }

    public const MONTHLY = [
        'appointments_month' => ['label' => 'Citas del mes', 'unit' => 'citas'],
        'whatsapp_month'     => ['label' => 'Envíos por WhatsApp del mes', 'unit' => 'envíos por WhatsApp'],
    ];

    public static function monthlyExceeded(Tenant $tenant, SaaSPlan $plan): array
    {
        $usage = $tenant->usage();
        $limits = Addons::extend($tenant->id, $plan->limits);
        $out = [];

        foreach (self::MONTHLY as $key => $info) {
            $limit = $limits[$key] ?? null;

            if (is_numeric($limit) && (int) $limit >= 0 && ($usage[$key] ?? 0) > (int) $limit) {
                $out[] = ['key' => $key, 'label' => $info['label'], 'used' => (int) $usage[$key], 'limit' => (int) $limit, 'fix' => 'espera al próximo mes o elige un plan que alcance'];
            }
        }

        return $out;
    }

    public static function modulesOff(?SaaSPlan $from, SaaSPlan $to, ?string $tenantId = null): array
    {
        $keys = array_values(array_diff($from?->moduleKeys() ?? [], $to->moduleKeys(), $tenantId ? Addons::moduleKeys($tenantId) : []));

        if (!$keys) {
            return [];
        }

        $names = DB::table('saas_modules')->whereIn('key', $keys)->pluck('name', 'key')->all();

        return array_map(fn ($key) => ['key' => $key, 'name' => $names[$key] ?? $key], $keys);
    }

    public static function preview(Subscription $subscription, SaaSPlan $plan, string $cycle): array
    {
        $tenant = Tenant::find($subscription->tenant_id);
        $current = $subscription->plan;
        $state = Subscriptions::state($subscription->tenant_id)['state'];
        $same = $plan->id === $subscription->plan_id && $cycle === $subscription->billing_cycle;
        $newMonthly = self::monthly($plan, $cycle);
        $curMonthly = self::monthly($current, $subscription->billing_cycle ?: 'monthly');
        $price = Subscriptions::price($plan, $cycle);
        $end = Subscriptions::endOf($subscription);
        $zone = $tenant?->zone() ?? 'America/Lima';
        $day = fn (?Carbon $value) => $value?->copy()->setTimezone($zone)->format('Y-m-d');
        $exceeded = $tenant ? self::exceeded($tenant, $plan) : [];
        $monthly = $tenant && !$same ? self::monthlyExceeded($tenant, $plan) : [];
        $modulesOff = self::modulesOff($current, $plan, $subscription->tenant_id);
        $paidPeriod = $state === 'active' && $subscription->status === SubscriptionStatus::Active && $end && $end->isFuture() && $curMonthly > 0;

        $kind = match (true) {
            $same                               => 'same',
            $state === 'trial'                  => 'trial',
            in_array($state, ['grace', 'locked', 'none'], true) || $subscription->status === SubscriptionStatus::Canceled => 'pay',
            $price <= 0                         => 'free',
            $paidPeriod && $cycle === $subscription->billing_cycle && $newMonthly > $curMonthly => 'upgrade',
            $paidPeriod && $subscription->billing_cycle === 'monthly' && $cycle === 'yearly' && $newMonthly >= $curMonthly * 10 / 12 - 0.01 => 'yearly_now',
            default                             => 'scheduled',
        };

        $today = 0.0;
        $daysLeft = null;
        $daysPeriod = null;
        $credit = 0.0;

        if ($kind === 'upgrade') {
            $periodStart = $cycle === 'yearly' ? $end->copy()->subYear() : $end->copy()->subMonth();
            $daysPeriod = max(1, (int) round($periodStart->diffInSeconds($end) / 86400));
            $daysLeft = max(0, (int) ceil(now()->diffInSeconds($end, false) / 86400));
            $diff = Subscriptions::charge($subscription, $plan, $cycle) - Subscriptions::charge($subscription, $current, $cycle);
            $today = max(0, round($diff * min($daysLeft, $daysPeriod) / $daysPeriod, 2));
        } elseif ($kind === 'yearly_now') {
            $periodStart = $end->copy()->subMonth();
            $daysPeriod = max(1, (int) round($periodStart->diffInSeconds($end) / 86400));
            $daysLeft = max(0, (int) ceil(now()->diffInSeconds($end, false) / 86400));
            $credit = round(Subscriptions::charge($subscription, $current, 'monthly') * min($daysLeft, $daysPeriod) / $daysPeriod, 2);
            $today = max(0, round(Cancellations::chargeFor($subscription, $plan, 'yearly') - $credit, 2));
        } elseif ($kind === 'pay') {
            $today = Cancellations::chargeFor($subscription, $plan, $cycle);
        }

        $nextDate = match ($kind) {
            'trial', 'upgrade', 'scheduled' => $end,
            'yearly_now'                    => now()->addYear(),
            'pay'                           => $cycle === 'yearly' ? now()->addYear() : now()->addMonth(),
            default                         => null,
        };

        $warnings = $monthly ? self::monthlyWarnings($plan, $monthly, in_array($kind, ['trial', 'pay', 'free'], true)) : [];

        foreach ($kind === 'same' ? [] : Addons::includedBy($subscription->tenant_id, $plan) as $row) {
            $warnings[] = "El plan {$plan->name} ya incluye «{$row->name}»: al cambiar, ese complemento se quita solo y deja de cobrarse aparte.";
        }

        $offers = in_array($kind, ['trial', 'scheduled'], true) && !PlanBilling::mpRecurring($subscription) && $modulesOff ? Addons::offers($subscription->tenant_id, SaaSPlan::find($subscription->plan_id), $plan, $cycle) : [];

        if (array_intersect(array_column($modulesOff, 'key'), ['marketing', 'automations'])) {
            $warnings[] = 'Al empezar ese plan se cancelan las campañas programadas y se detienen las automatizaciones. No se borra nada, y los recordatorios de cita siguen saliendo.' . ($offers ? ' Puedes conservarlas sumando el complemento.' : '');
        }

        $blocked = $exceeded && !in_array($kind, ['same'], true);
        $immediate = in_array($kind, ['upgrade', 'yearly_now'], true) && PlanBilling::savedCard($subscription);
        $transfer = $kind === 'yearly_now' && !$blocked && !$immediate && $today > 0 && PlanTransfers::enabled();

        return [
            'kind'          => $kind,
            'plan'          => ['id' => $plan->id, 'name' => $plan->name, 'currency' => $plan->currency ?? 'PEN'],
            'billing_cycle' => $cycle,
            'today'         => in_array($kind, ['upgrade', 'yearly_now'], true) && !$immediate ? 0.0 : $today,
            'prorated'      => $kind === 'upgrade' ? ['amount' => $today, 'days_left' => $daysLeft, 'days_period' => $daysPeriod] : null,
            'credit'        => $kind === 'yearly_now' ? ['amount' => $credit, 'days_left' => $daysLeft, 'days_period' => $daysPeriod, 'total' => $today] : null,
            'warnings'      => $warnings,
            'immediate'     => $immediate,
            'transfer'      => $transfer ? ['amount' => $today, 'intent' => 'yearly_now'] : null,
            'next_charge'   => $price > 0 && $nextDate ? ['amount' => Cancellations::chargeFor($subscription, $plan, $cycle), 'date' => $day($nextDate)] : null,
            'modules_off'   => $modulesOff,
            'addon_offers'  => $offers,
            'exceeded'      => $exceeded,
            'blocked'       => $blocked,
            'message'       => $kind === 'scheduled' && !$blocked && !$paidPeriod ? "El plan {$plan->name} empieza cuando pagues el próximo periodo." : self::message($kind, $plan, $immediate, $blocked, $exceeded, $transfer),
        ];
    }

    private static function monthlyWarnings(SaaSPlan $plan, array $rows, bool $now): array
    {
        return array_map(function ($row) use ($plan, $now) {
            $unit = self::MONTHLY[$row['key']]['unit'];
            $top = $row['key'] === 'whatsapp_month' ? 'los recordatorios salen por correo' : 'no podrás agendar más citas';

            return $now
                ? "Este mes van {$row['used']} {$unit} y el plan {$plan->name} incluye {$row['limit']} al mes. Puedes cambiarte igual: lo que ya pasó no se pierde, pero hasta que empiece el próximo mes {$top}."
                : "Este mes van {$row['used']} {$unit} y el plan {$plan->name} incluye {$row['limit']} al mes. El conteo vuelve a cero cada mes; si en tu primer mes con ese plan pasa lo mismo, al llegar al tope {$top} ese mes.";
        }, $rows);
    }

    private static function message(string $kind, SaaSPlan $plan, bool $immediate, bool $blocked, array $exceeded, bool $transfer = false): string
    {
        if ($blocked) {
            return "Para pasar al plan {$plan->name} primero ajusta lo que usas: " . implode('; ', array_map(fn ($row) => "{$row['label']}: usas {$row['used']} y el plan permite {$row['limit']} ({$row['fix']})", $exceeded)) . '.';
        }

        return match ($kind) {
            'same'      => "Ya estás en el plan {$plan->name}.",
            'trial'     => "Tu prueba sigue con el plan {$plan->name}. No se cobra nada hasta que lo actives.",
            'pay'       => "Pagas el plan {$plan->name} ahora y empieza de inmediato.",
            'free'      => "Tu empresa pasa al plan {$plan->name}, sin costo.",
            'yearly_now' => $immediate
                ? "Pasas hoy al pago anual del plan {$plan->name}. Descontamos lo que te quedaba del mes ya pagado y tu nuevo año empieza hoy."
                : ($transfer
                    ? "Puedes pasar hoy al pago anual con el descuento de los días que te quedan: paga por transferencia, Yape o Plin y envía tu comprobante, o guarda una tarjeta. Si solo confirmas, el pago anual empieza en el próximo periodo."
                    : "Guarda una tarjeta para pasar hoy al pago anual con el descuento de los días que te quedan; si no, el pago anual empieza en el próximo periodo."),
            'upgrade'   => $immediate
                ? "El plan {$plan->name} empieza hoy. Cobramos a tu tarjeta solo la diferencia por los días que faltan."
                : "Guarda una tarjeta para pasar hoy al plan {$plan->name} pagando solo la diferencia; si no, empieza en el próximo periodo.",
            default     => "El plan {$plan->name} empieza en el próximo periodo, cuando termine el que ya pagaste.",
        };
    }

    public static function limitResponse(array $preview)
    {
        return response()->json([
            'message' => $preview['message'],
            'code'    => 'PLAN_LIMIT',
            'limits'  => $preview['exceeded'],
        ], 402);
    }
}
