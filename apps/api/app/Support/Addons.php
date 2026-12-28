<?php

namespace App\Support;

use App\Enums\SubscriptionStatus;
use App\Models\SaaSPlan;
use App\Models\Status;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class Addons
{
    public const LIMITS = [
        'branches'       => 'Sedes',
        'users'          => 'Usuarios',
        'professionals'  => 'Profesionales',
        'appointments_month' => 'Citas al mes',
        'campaign_emails_month' => 'Correos de campañas al mes',
        'sms_month' => 'SMS al mes',
        'campaign_emails_platform_month' => 'Correos de campaña incluidos al mes',
    ];

    public const RETIRED = ['whatsapp-500'];

    public const YEAR_MONTHS = 10;

    public static function catalog(bool $onlyActive = true): Collection
    {
        return DB::table('saas_addons')->when($onlyActive, fn ($q) => $q->where('status', 'active'))
            ->orderBy('presentation_order')->orderBy('name')->get();
    }

    public static function active(string $tenantId): Collection
    {
        return Rls::bypass(fn () => DB::table('tenant_addons as t')
            ->join('saas_addons as a', 'a.id', '=', 't.addon_id')
            ->where('t.tenant_id', $tenantId)
            ->where('t.status', 'active')
            ->where(fn ($q) => $q->whereNull('t.ends_at')->orWhere('t.ends_at', '>', now()))
            ->orderBy('a.presentation_order')
            ->get(['t.*', 'a.code', 'a.name', 'a.description', 'a.module_key', 'a.module_keys', 'a.limit_key', 'a.limit_amount', 'a.max_quantity', 'a.currency']));
    }

    public static function keysOf(object $addon): array
    {
        $several = $addon->module_keys ?? null;
        $several = is_string($several) ? (json_decode($several, true) ?: []) : (array) $several;

        return array_values(array_unique(array_filter([$addon->module_key ?? null, ...$several], fn ($key) => is_string($key) && $key !== '')));
    }

    private static function covered(object $addon, array $modules): bool
    {
        $keys = self::keysOf($addon);

        return $keys && !$addon->limit_key && !array_diff($keys, $modules);
    }

    public static function extend(string $tenantId, ?array $limits): array
    {
        $limits = array_diff_key($limits ?? [], ['whatsapp_month' => true]);

        foreach (self::active($tenantId) as $row) {
            $key = $row->limit_key;

            if (!$key || !isset($limits[$key]) || !is_numeric($limits[$key]) || (int) $limits[$key] < 0) {
                continue;
            }

            $limits[$key] = (int) $limits[$key] + (int) $row->limit_amount * (int) $row->quantity;
        }

        return $limits;
    }

    public static function moduleKeys(string $tenantId): array
    {
        return array_values(array_unique(array_merge(self::paidKeys($tenantId), Courtesies::moduleKeys($tenantId))));
    }

    public static function paidKeys(string $tenantId): array
    {
        return self::active($tenantId)->flatMap(fn ($row) => self::keysOf($row))->unique()->values()->all();
    }

    public static function unitPrice(float $monthly, string $cycle): float
    {
        return round($cycle === 'yearly' ? $monthly * self::YEAR_MONTHS : $monthly, 2);
    }

    public static function total(string $tenantId, string $cycle, ?SaaSPlan $plan = null, bool $withPending = false): float
    {
        $included = $plan ? $plan->moduleKeys() : [];

        return round(self::active($tenantId)->whereNull('ends_at')
            ->concat($withPending ? self::pending($tenantId) : [])
            ->reject(fn ($row) => self::covered($row, $included))
            ->sum(fn ($row) => self::unitPrice((float) $row->monthly_price, $cycle) * (int) $row->quantity), 2);
    }

    public static function monthlyTotal(string $tenantId): float
    {
        return self::total($tenantId, 'monthly');
    }

    private static function addon(string $addonId): object
    {
        $addon = DB::table('saas_addons')->where('id', $addonId)->first();

        if (!$addon || $addon->status !== 'active') {
            throw ValidationException::withMessages(['addon_id' => 'Ese complemento no está disponible.']);
        }

        return $addon;
    }

    private static function current(string $tenantId, string $addonId): ?object
    {
        return Rls::bypass(fn () => DB::table('tenant_addons')->where('tenant_id', $tenantId)->where('addon_id', $addonId)->first());
    }

    private static function owned(?object $row): int
    {
        return $row && $row->status === 'active' && (!$row->ends_at || Carbon::parse($row->ends_at)->isFuture()) ? (int) $row->quantity : 0;
    }

    public static function included(object $addon, ?SaaSPlan $plan): bool
    {
        return $plan !== null && self::covered($addon, $plan->moduleKeys());
    }

    public static function includedBy(string $tenantId, SaaSPlan $plan): Collection
    {
        $keys = $plan->moduleKeys();

        return self::active($tenantId)->filter(fn ($row) => self::covered($row, $keys))->values();
    }

    public static function dropIncluded(Subscription $subscription): array
    {
        $plan = SaaSPlan::find($subscription->plan_id);
        $rows = $plan ? self::includedBy($subscription->tenant_id, $plan) : collect();

        if ($rows->isEmpty()) {
            return [];
        }

        Rls::bypass(fn () => DB::table('tenant_addons')->whereIn('id', $rows->pluck('id')->all())
            ->update(['status' => 'removed', 'removed_at' => now(), 'ends_at' => now(), 'updated_at' => now(), 'removed_reason' => 'included']));
        Subscriptions::forget($subscription->tenant_id);

        foreach ($rows as $row) {
            PlanBilling::notify($subscription->tenant_id, 'subscription.addon_included', 'Quitamos un complemento que ya no necesitas', "Tu plan {$plan->name} ya incluye «{$row->name}». Lo quitamos de tu plan y ya no se cobra aparte.", 'addon-included:' . $row->id . ':' . now()->format('YmdHis'));
        }

        return $rows->pluck('name')->all();
    }

    public static function pending(string $tenantId): Collection
    {
        return Rls::bypass(fn () => DB::table('tenant_addons as t')
            ->join('saas_addons as a', 'a.id', '=', 't.addon_id')
            ->where('t.tenant_id', $tenantId)
            ->where('t.status', 'pending')
            ->orderBy('a.presentation_order')
            ->get(['t.*', 'a.code', 'a.name', 'a.description', 'a.module_key', 'a.module_keys', 'a.limit_key', 'a.limit_amount', 'a.max_quantity', 'a.currency']));
    }

    public static function offers(string $tenantId, ?SaaSPlan $from, SaaSPlan $to, string $cycle): array
    {
        $lost = array_diff($from?->moduleKeys() ?? [], $to->moduleKeys(), self::paidKeys($tenantId));
        $names = DB::table('saas_modules')->pluck('name', 'key');

        return self::catalog()
            ->reject(fn ($addon) => $addon->limit_key || in_array($addon->code, self::RETIRED, true) || self::covered($addon, $to->moduleKeys()) || !array_intersect(self::keysOf($addon), $lost))
            ->map(fn ($addon) => [
                'id'          => $addon->id,
                'name'        => $addon->name,
                'description' => $addon->description,
                'price'       => self::unitPrice((float) $addon->monthly_price, $cycle),
                'currency'    => $addon->currency ?: 'PEN',
                'modules'     => collect(self::keysOf($addon))->map(fn ($key) => $names[$key] ?? $key)->all(),
            ])->values()->all();
    }

    public static function schedule(string $tenantId, array $addonIds, User $user): void
    {
        Rls::bypass(function () use ($tenantId, $addonIds, $user) {
            self::dropPending($tenantId);

            foreach (array_unique($addonIds) as $addonId) {
                $addon = self::addon($addonId);
                $row = self::current($tenantId, $addon->id);

                if (self::owned($row)) {
                    continue;
                }

                $values = ['quantity' => 1, 'monthly_price' => $addon->monthly_price, 'status' => 'pending', 'requested_by' => $user->id, 'since' => now(), 'ends_at' => null, 'removed_at' => null, 'removed_reason' => null, 'plan_payment_id' => null, 'updated_at' => now()];
                $row
                    ? DB::table('tenant_addons')->where('id', $row->id)->update($values)
                    : DB::table('tenant_addons')->insert($values + ['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'addon_id' => $addon->id, 'created_at' => now()]);
            }
        });
    }

    public static function dropPending(string $tenantId): void
    {
        Rls::bypass(fn () => DB::table('tenant_addons')->where('tenant_id', $tenantId)->where('status', 'pending')
            ->update(['status' => 'removed', 'removed_at' => now(), 'ends_at' => now(), 'updated_at' => now()]));
    }

    public static function planChanged(Subscription $subscription, ?string $previousPending): void
    {
        $tenantId = $subscription->tenant_id;

        if ($subscription->wasChanged('plan_id')) {
            if (!$subscription->pending_plan_id) {
                Rls::bypass(fn () => DB::table('tenant_addons')->where('tenant_id', $tenantId)->where('status', 'pending')
                    ->update(['status' => 'active', 'since' => now(), 'ends_at' => null, 'updated_at' => now()]));
            }

            Subscriptions::forget($tenantId);
            self::dropIncluded($subscription);
            self::stopLost($tenantId, $subscription->plan_id);

            return;
        }

        if ($previousPending && $subscription->wasChanged('pending_plan_id')) {
            self::dropPending($tenantId);
        }
    }

    public static function stopLost(string $tenantId, ?string $planId = null): void
    {
        $plan = SaaSPlan::find($planId ?? Subscriptions::latest($tenantId)?->plan_id);

        if (!$plan) {
            return;
        }

        $modules = array_merge($plan->moduleKeys(), self::moduleKeys($tenantId));

        if (!in_array('marketing', $modules, true)) {
            $campaigns = Rls::bypass(fn () => collect(DB::select("UPDATE marketing_campaigns SET status = 'cancelled', updated_at = now() WHERE tenant_id = ? AND status = 'scheduled' RETURNING id", [$tenantId])));

            foreach ($campaigns as $campaign) {
                MessageWallet::releaseCampaign($tenantId, $campaign->id, 'La campaña se canceló porque tu plan ya no incluye campañas.');
            }
        }

        if (!in_array('automations', $modules, true)) {
            Rls::bypass(fn () => DB::table('automation_rules')->where('tenant_id', $tenantId)->where('is_active', true)
                ->update(['is_active' => false, 'enabled_at' => null, 'updated_at' => now()]));
            Flows\FlowEngine::stopTenant($tenantId);
        }
    }

    public static function retire(): int
    {
        $rows = Rls::bypass(fn () => DB::table('tenant_addons as t')->join('saas_addons as a', 'a.id', '=', 't.addon_id')
            ->whereIn('a.code', self::RETIRED)->where('a.status', 'inactive')->where('t.status', 'active')->whereNull('t.ends_at')
            ->get(['t.id', 't.tenant_id', 'a.name']));

        foreach ($rows as $row) {
            $subscription = Subscriptions::latest($row->tenant_id);
            $end = $subscription ? Subscriptions::endOf($subscription) : null;
            $end = $end && $end->isFuture() ? $end : now();
            Rls::bypass(fn () => DB::table('tenant_addons')->where('id', $row->id)->whereNull('ends_at')->update(['ends_at' => $end, 'updated_at' => now()]));
            Subscriptions::forget($row->tenant_id);

            if ($subscription) {
                PlanBilling::syncRecurring($subscription->fresh());
            }

            $day = $end->copy()->setTimezone(Tenant::find($row->tenant_id)?->zone() ?? 'America/Lima')->locale('es')->isoFormat('D [de] MMMM');
            PlanBilling::notify($row->tenant_id, 'subscription.addon_retired', 'Un complemento deja de ofrecerse', "«{$row->name}» sigue hasta el {$day} y ya no se cobra después. Los mensajes de WhatsApp los cobra Meta directamente a tu negocio: ese complemento solo ampliaba el límite de envíos desde el sistema.", 'addon-retired:' . $row->id);
        }

        return $rows->count();
    }

    public static function dropped(string $tenantId, int $days = 30): Collection
    {
        return collect(Rls::bypass(fn () => DB::table('tenant_addons as t')
            ->join('saas_addons as a', 'a.id', '=', 't.addon_id')
            ->where('t.tenant_id', $tenantId)
            ->where('t.status', 'removed')
            ->where('t.removed_reason', 'included')
            ->where('t.removed_at', '>=', now()->subDays($days))
            ->orderByDesc('t.removed_at')
            ->get(['t.addon_id', 't.removed_at', 'a.name'])
            ->all()));
    }

    public static function preview(Subscription $subscription, string $addonId, int $quantity): array
    {
        $addon = self::addon($addonId);
        $quantity = max(1, $quantity);
        $row = self::current($subscription->tenant_id, $addon->id);
        $owned = self::owned($row);
        $state = Subscriptions::state($subscription->tenant_id)['state'];
        $cycle = $subscription->billing_cycle ?: 'monthly';
        $end = Subscriptions::endOf($subscription);
        $currency = $addon->currency ?: 'PEN';
        $unit = self::unitPrice((float) $addon->monthly_price, $cycle);
        $base = ['addon' => ['id' => $addon->id, 'name' => $addon->name, 'currency' => $currency], 'quantity' => $quantity, 'owned' => $owned, 'today' => 0.0, 'next_charge' => round($unit * $quantity, 2), 'billing_cycle' => $cycle, 'days_left' => null, 'blocked' => false];

        if (!$owned && self::included($addon, SaaSPlan::find($subscription->plan_id))) {
            return ['kind' => 'blocked', 'blocked' => true, 'message' => "Tu plan ya incluye «{$addon->name}»: no necesitas sumarlo."] + $base;
        }

        if ($owned + $quantity > (int) $addon->max_quantity) {
            return ['kind' => 'blocked', 'blocked' => true, 'message' => "Puedes tener hasta {$addon->max_quantity} de «{$addon->name}». Ya tienes {$owned}."] + $base;
        }

        if ($subscription->status === SubscriptionStatus::Canceled || in_array($state, ['grace', 'locked', 'none'], true)) {
            return ['kind' => 'blocked', 'blocked' => true, 'message' => 'Primero paga tu plan; después puedes sumar complementos.'] + $base;
        }

        if ($state === 'trial') {
            return ['kind' => 'trial', 'message' => "Se suma hoy y no se cobra nada durante tu prueba. Cuando actives tu plan, se cobra junto con él: " . Currency::format($unit * $quantity, $currency) . ' ' . ($cycle === 'yearly' ? 'al año' : 'al mes') . '.'] + $base;
        }

        if (!$end || !$end->isFuture() || Subscriptions::price(SaaSPlan::find($subscription->plan_id), $cycle) <= 0) {
            return ['kind' => 'blocked', 'blocked' => true, 'message' => 'Tu plan no tiene un periodo pagado para sumarle complementos. Escribe a soporte de la plataforma.'] + $base;
        }

        $periodStart = $cycle === 'yearly' ? $end->copy()->subYear() : $end->copy()->subMonth();
        $daysPeriod = max(1, (int) round($periodStart->diffInSeconds($end) / 86400));
        $daysLeft = max(0, (int) ceil(now()->diffInSeconds($end, false) / 86400));
        $today = max(0, round($unit * $quantity * min($daysLeft, $daysPeriod) / $daysPeriod, 2));
        $card = PlanBilling::savedCard($subscription);

        if (!$card && PlanBilling::mpRecurring($subscription) && $today > 0) {
            return [
                'kind'      => 'charge',
                'checkout'  => true,
                'today'     => $today,
                'days_left' => $daysLeft,
                'message'   => 'Te llevamos a Mercado Pago para pagar ' . Currency::format($today, $currency) . " por los {$daysLeft} días que faltan de este periodo. Se suma apenas se confirme el pago; desde el próximo cobro automático se suma " . Currency::format($unit * $quantity, $currency) . '.',
            ] + $base;
        }

        return [
            'kind'      => 'charge',
            'today'     => $today,
            'days_left' => $daysLeft,
            'blocked'   => !$card,
            'message'   => $card
                ? 'Se suma hoy. Cobramos a tu tarjeta ' . Currency::format($today, $currency) . " por los {$daysLeft} días que faltan de este periodo; desde el próximo cobro se suma " . Currency::format($unit * $quantity, $currency) . '.'
                : 'Para sumar un complemento hoy, primero guarda una tarjeta en «Guardar tarjeta»: cobramos solo los días que faltan de este periodo.',
        ] + $base;
    }

    public static function contract(Subscription $subscription, string $addonId, int $quantity, User $user): array
    {
        return ChargeLock::run($subscription->tenant_id, "plan:{$subscription->id}", 'addon_id', fn () => self::contractNow($subscription, $addonId, $quantity, $user));
    }

    private static function contractNow(Subscription $subscription, string $addonId, int $quantity, User $user): array
    {
        $preview = self::preview($subscription, $addonId, $quantity);

        if ($preview['blocked']) {
            throw ValidationException::withMessages(['addon_id' => $preview['message']]);
        }

        $addon = self::addon($addonId);
        $result = [];

        if (!empty($preview['checkout'])) {
            $checkout = PlanBilling::addonCheckout($subscription, $user, $addon, $preview['quantity'], (float) $preview['today']);

            return ['message' => "Te llevamos a Mercado Pago para pagar «{$addon->name}». Se suma apenas se confirme el pago.", 'checkout_url' => $checkout['checkout_url'], 'preview' => $preview];
        }

        if ($preview['kind'] === 'charge' && $preview['today'] > 0) {
            $result = PlanBilling::chargeCard($subscription, SaaSPlan::findOrFail($subscription->plan_id), $subscription->billing_cycle ?: 'monthly', (float) $preview['today'], 'addon', ['addon_id' => $addon->id, 'quantity' => $preview['quantity'], 'label' => $addon->name, 'user_id' => $user->id]);

            if (!$result['ok']) {
                throw ValidationException::withMessages(['addon_id' => 'El cobro no pasó: ' . rtrim($result['message'], '.') . '. Cambia la tarjeta e inténtalo de nuevo.']);
            }

            self::linkPayment($result['payment_id'] ?? null, $addon->name, $preview['quantity']);
        }

        self::apply($subscription->tenant_id, $addon, $preview['quantity'], $user->id, $result['payment_id'] ?? null);
        Subscriptions::forget($subscription->tenant_id);
        PlanBilling::syncRecurring($subscription->fresh());
        SaasEvents::record($subscription->tenant_id, null, ['meta' => ['reason' => 'addon']]);
        PlanBilling::notify($subscription->tenant_id, 'subscription.addon', 'Sumaste un complemento', "«{$addon->name}» × {$preview['quantity']} ya está en tu plan.", 'addon:' . $addon->id . ':' . now()->format('YmdHis'));

        return ['message' => $preview['kind'] === 'charge' && $preview['today'] > 0
            ? "Listo: sumaste «{$addon->name}». Cobramos " . Currency::format((float) $preview['today'], $preview['addon']['currency']) . ' por los días que faltan.'
            : "Listo: sumaste «{$addon->name}».", 'preview' => $preview];
    }

    private static function linkPayment(?string $paymentId, string $name, int $quantity): void
    {
        if (!$paymentId) {
            return;
        }

        $invoiceId = DB::table('plan_payments')->where('id', $paymentId)->value('invoice_id');

        if ($invoiceId) {
            SubscriptionInvoice::where('id', $invoiceId)->update(['notes' => mb_substr("Complemento {$name} × {$quantity} por los días que faltan", 0, 255)]);
        }
    }

    public static function applyPaid(Subscription $subscription, object $payment): void
    {
        $meta = is_string($payment->meta ?? null) ? (json_decode($payment->meta, true) ?: []) : (array) ($payment->meta ?? []);
        $addon = !empty($meta['addon_id']) ? DB::table('saas_addons')->where('id', $meta['addon_id'])->first() : null;

        if (!$addon || (Rls::bypass(fn () => DB::table('tenant_addons')->where('tenant_id', $subscription->tenant_id)->where('plan_payment_id', $payment->id)->exists()))) {
            return;
        }

        $quantity = max(1, (int) ($meta['quantity'] ?? 1));
        $userId = $payment->created_by ?? ($meta['user_id'] ?? null);
        self::apply($subscription->tenant_id, $addon, $quantity, $userId, $payment->id);
        self::linkPayment($payment->id, $addon->name, $quantity);
        Subscriptions::forget($subscription->tenant_id);
        PlanBilling::syncRecurring($subscription->fresh());
        SaasEvents::record($subscription->tenant_id, null, ['meta' => ['reason' => 'addon']]);
        PlanBilling::notify($subscription->tenant_id, 'subscription.addon', 'Sumaste un complemento', "Pagaste " . Currency::format((float) $payment->amount, $payment->currency) . " y «{$addon->name}» × {$quantity} ya está en tu plan.", 'addon-paid:' . $payment->id);
    }

    private static function apply(string $tenantId, object $addon, int $quantity, ?string $userId, ?string $paymentId): void
    {
        Rls::bypass(function () use ($tenantId, $addon, $quantity, $userId, $paymentId) {
            $row = self::current($tenantId, $addon->id);
            $owned = self::owned($row);

            $values = [
                'quantity'        => $owned + $quantity,
                'status'          => 'active',
                'ends_at'         => null,
                'removed_at'      => null,
                'plan_payment_id' => $paymentId ?? $row?->plan_payment_id,
                'requested_by'    => $userId,
                'updated_at'      => now(),
                'removed_reason'  => null,
            ];

            if ($row) {
                DB::table('tenant_addons')->where('id', $row->id)->update($values + ($owned ? [] : ['since' => now(), 'monthly_price' => $addon->monthly_price]));
            } else {
                DB::table('tenant_addons')->insert($values + ['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'addon_id' => $addon->id, 'monthly_price' => $addon->monthly_price, 'since' => now(), 'created_at' => now()]);
            }
        });
    }

    public static function invoice(Subscription $subscription, object $payment, string $reference): SubscriptionInvoice
    {
        $paidStatusId = Status::whereHas('module', fn ($q) => $q->where('name', 'payments'))->whereNull('tenant_id')->where('slug', 'paid')->value('id');
        abort_unless($paidStatusId, 500, 'Falta el estado "Pagado" del módulo de pagos.');

        $invoice = SubscriptionInvoice::create([
            'subscription_id'     => $subscription->id,
            'tenant_id'           => $subscription->tenant_id,
            'status_id'           => $paidStatusId,
            'amount'              => (float) $payment->amount,
            'currency'            => $payment->currency,
            'billing_reason'      => 'addon',
            'invoice_date'        => now(),
            'paid_at'             => now(),
            'period_start'        => now(),
            'period_end'          => $subscription->ends_at,
            'external_invoice_id' => $reference,
            'notes'               => 'Complemento por los días que faltan',
        ]);

        Subscriptions::afterPaid($subscription, $invoice);

        return $invoice;
    }

    public static function remove(Subscription $subscription, string $addonId, User $user): array
    {
        $row = self::current($subscription->tenant_id, $addonId);
        abort_unless($row && self::owned($row) > 0, 404, 'Tu empresa no tiene ese complemento.');
        $name = DB::table('saas_addons')->where('id', $addonId)->value('name');
        $state = Subscriptions::state($subscription->tenant_id)['state'];
        $end = Subscriptions::endOf($subscription);
        $now = $state === 'trial' || !$end || !$end->isFuture();

        Rls::bypass(fn () => DB::table('tenant_addons')->where('id', $row->id)->update($now
            ? ['status' => 'removed', 'removed_at' => now(), 'ends_at' => now(), 'updated_at' => now()]
            : ['ends_at' => $end, 'updated_at' => now()]));

        Subscriptions::forget($subscription->tenant_id);

        if ($now) {
            self::stopLost($subscription->tenant_id, $subscription->plan_id);
        }

        PlanBilling::syncRecurring($subscription->fresh());
        SaasEvents::record($subscription->tenant_id, null, ['meta' => ['reason' => 'addon_removed']]);

        return [
            'message' => $now
                ? "Listo: quitaste «{$name}»."
                : "Listo: «{$name}» sigue hasta el " . $end->copy()->setTimezone(Tenant::find($subscription->tenant_id)?->zone() ?? 'America/Lima')->locale('es')->isoFormat('D [de] MMMM') . ' y ya no se cobra desde el próximo periodo. Lo pagado no se devuelve.',
            'name'    => $name,
            'now'     => $now,
        ];
    }

    public static function keep(Subscription $subscription, string $addonId): string
    {
        $row = self::current($subscription->tenant_id, $addonId);
        abort_unless($row && self::owned($row) > 0 && $row->ends_at, 422, 'Ese complemento no tiene un retiro programado.');
        abort_if(in_array(DB::table('saas_addons')->where('id', $addonId)->value('code'), self::RETIRED, true), 422, 'Ese complemento ya no se ofrece: termina en la fecha indicada.');
        Rls::bypass(fn () => DB::table('tenant_addons')->where('id', $row->id)->update(['ends_at' => null, 'updated_at' => now()]));
        Subscriptions::forget($subscription->tenant_id);
        PlanBilling::syncRecurring($subscription->fresh());
        SaasEvents::record($subscription->tenant_id, null, ['meta' => ['reason' => 'addon_kept']]);

        return (string) DB::table('saas_addons')->where('id', $addonId)->value('name');
    }

    public static function expireDue(): int
    {
        $tenants = Rls::bypass(fn () => collect(DB::select("UPDATE tenant_addons SET status = 'removed', removed_at = now(), updated_at = now() WHERE status = 'active' AND ends_at IS NOT NULL AND ends_at <= ? RETURNING tenant_id", [now()->toIso8601String()])));

        foreach ($tenants->pluck('tenant_id')->unique() as $tenantId) {
            Subscriptions::forget($tenantId);
            self::stopLost($tenantId);
        }

        return $tenants->count();
    }

    public static function present(Tenant $tenant, ?Subscription $subscription): ?array
    {
        $cycle = $subscription?->billing_cycle ?: 'monthly';
        $zone = $tenant->zone();
        $mine = self::active($tenant->id);

        return [
            'courtesies' => Courtesies::present($tenant),
            'mine' => $mine->map(fn ($row) => [
                'id'        => $row->addon_id,
                'name'      => $row->name,
                'quantity'  => (int) $row->quantity,
                'price'     => self::unitPrice((float) $row->monthly_price, $cycle),
                'currency'  => $row->currency ?: 'PEN',
                'ends_at'   => $row->ends_at ? Carbon::parse($row->ends_at)->setTimezone($zone)->format('Y-m-d') : null,
                'extra'     => isset(self::LIMITS[$row->limit_key]) ? ['label' => self::LIMITS[$row->limit_key], 'amount' => (int) $row->limit_amount * (int) $row->quantity] : null,
            ])->values()->all(),
            'available' => self::catalog()->reject(fn ($addon) => self::included($addon, $subscription?->plan instanceof SaaSPlan ? $subscription->plan : null) && !$mine->firstWhere('addon_id', $addon->id))->map(fn ($addon) => [
                'id'           => $addon->id,
                'name'         => $addon->name,
                'description'  => $addon->description,
                'price'        => self::unitPrice((float) $addon->monthly_price, $cycle),
                'currency'     => $addon->currency ?: 'PEN',
                'max_quantity' => (int) $addon->max_quantity,
                'owned'        => (int) ($mine->firstWhere('addon_id', $addon->id)->quantity ?? 0),
            ])->values()->all(),
            'dropped'       => self::dropped($tenant->id)->map(fn ($row) => [
                'id'         => $row->addon_id,
                'name'       => $row->name,
                'removed_on' => Carbon::parse($row->removed_at)->setTimezone($zone)->format('Y-m-d'),
                'plan'       => $subscription?->plan instanceof SaaSPlan ? $subscription->plan->name : null,
            ])->values()->all(),
            'pending'       => self::pending($tenant->id)->map(fn ($row) => ['id' => $row->addon_id, 'name' => $row->name, 'price' => self::unitPrice((float) $row->monthly_price, $cycle), 'currency' => $row->currency ?: 'PEN'])->values()->all(),
            'billing_cycle' => $cycle,
            'total'         => self::total($tenant->id, $cycle),
        ];
    }

    public static function presentAdmin(object $addon): array
    {
        $tenants = Rls::bypass(fn () => DB::table('tenant_addons')->where('addon_id', $addon->id)->where('status', 'active')->count());

        return [
            'id'                 => $addon->id,
            'code'               => $addon->code,
            'name'               => $addon->name,
            'description'        => $addon->description,
            'monthly_price'      => round((float) $addon->monthly_price, 2),
            'currency'           => $addon->currency ?: 'PEN',
            'module_key'         => $addon->module_key,
            'module_keys'        => self::keysOf($addon),
            'retired'            => in_array($addon->code, self::RETIRED, true),
            'limit_key'          => $addon->limit_key,
            'limit_amount'       => (int) $addon->limit_amount,
            'max_quantity'       => (int) $addon->max_quantity,
            'status'             => $addon->status,
            'presentation_order' => (int) $addon->presentation_order,
            'tenants'            => $tenants,
        ];
    }
}
