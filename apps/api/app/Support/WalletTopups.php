<?php

namespace App\Support;

use App\Models\PlatformSetting;
use App\Models\Status;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WalletTopups
{
    public const INTENT = 'topup';

    public const NAME = 'Saldo para correos';

    public const DOCUMENT = 'Saldo para mensajes';

    public const SETTING = 'wallet_topups';

    public const DEFAULTS = ['quick' => [20, 50, 100], 'min' => 20, 'max' => 2000];

    public static function is(?object $row): bool
    {
        return ($row->intent ?? null) === self::INTENT;
    }

    public static function config(): array
    {
        $saved = PlatformSetting::value(self::SETTING);

        return array_merge(self::DEFAULTS, is_array($saved) ? array_intersect_key($saved, self::DEFAULTS) : []);
    }

    public static function options(Subscription $subscription): array
    {
        $config = self::config();
        $card = PlanBilling::savedCard($subscription);

        return [
            'quick'    => array_values(array_map('intval', $config['quick'])),
            'min'      => (int) $config['min'],
            'max'      => (int) $config['max'],
            'card'     => $card ? ['brand' => $subscription->card_brand, 'last4' => $subscription->card_last4] : null,
            'link'     => PlanBilling::cardEnabled(),
            'transfer' => PlanTransfers::enabled(),
        ];
    }

    public static function assertAmount(mixed $amount, string $field = 'amount'): string
    {
        $config = self::config();

        if (!is_numeric($amount) || !preg_match('/^\d{1,8}(\.\d{1,2})?$/', (string) $amount)) {
            throw ValidationException::withMessages([$field => 'Escribe un monto válido, con dos decimales como máximo.']);
        }

        $amount = bcadd((string) $amount, '0', 2);

        if (bccomp($amount, (string) $config['min'], 2) < 0 || bccomp($amount, (string) $config['max'], 2) > 0) {
            throw ValidationException::withMessages([$field => 'La recarga va de ' . Currency::format((float) $config['min'], MessageRates::CURRENCY) . ' a ' . Currency::format((float) $config['max'], MessageRates::CURRENCY) . '.']);
        }

        return $amount;
    }

    private static function assertOpen(Subscription $subscription): void
    {
        abort_unless(MessageWallet::enabled(), 404, MessageWallet::OFF_TEXT);
        $tenant = Tenant::find($subscription->tenant_id);
        abort_if(!$tenant || $tenant->status !== 'active' || Subscriptions::lockedFor($subscription->tenant_id), 422, 'Tu empresa está en solo lectura. Pon tu plan al día antes de recargar; tu saldo se conserva.');
    }

    private static function meta(string $amount, bool $auto = false): array
    {
        return ['credit' => $amount, 'bonus' => '0.00'] + ($auto ? ['auto' => true] : []);
    }

    public static function checkout(Subscription $subscription, User $user, mixed $amount, string $method): array
    {
        self::assertOpen($subscription);
        $amount = self::assertAmount($amount);

        if ($method === 'card') {
            if (!PlanBilling::savedCard($subscription)) {
                throw ValidationException::withMessages(['method' => 'No tienes una tarjeta guardada. Paga en línea o guarda una tarjeta en Tu plan.']);
            }

            $result = ChargeLock::run($subscription->tenant_id, "plan:{$subscription->id}", 'amount', fn () => PlanBilling::chargeTopup($subscription, (float) $amount, self::meta($amount), $user));

            if (!$result['ok']) {
                throw ValidationException::withMessages(['method' => 'El cobro no pasó: ' . rtrim($result['message'], '.') . '. Tu saldo y tu plan siguen igual. Prueba con otro medio.']);
            }

            return ['payment_id' => $result['payment_id'], 'status' => 'paid', 'checkout_url' => null];
        }

        abort_unless(PlanBilling::cardEnabled(), 422, 'La plataforma todavía no recibe pagos en línea.');

        return PlanBilling::topupLink($subscription, $user, (float) $amount, self::meta($amount)) + ['status' => 'pending', 'checkout_url' => null];
    }

    public static function transfer(Subscription $subscription, User $user, mixed $amount, array $values): object
    {
        self::assertOpen($subscription);
        $amount = self::assertAmount($amount);

        return PlanTransfers::reportTopup($subscription, $user, $amount, self::meta($amount), $values);
    }

    public static function applyPaid(Subscription $subscription, object $row, string $reference, ?string $notes = null, ?string $reviewerId = null): SubscriptionInvoice
    {
        $statusId = Status::whereHas('module', fn ($q) => $q->where('name', 'payments'))->whereNull('tenant_id')->where('slug', 'paid')->value('id');
        abort_unless($statusId, 500, 'Falta el estado "Pagado" del módulo de pagos.');

        $meta = json_decode((string) ($row->meta ?? ''), true) ?: [];
        $credit = (string) ($meta['credit'] ?? $row->amount);

        $invoice = DB::transaction(function () use ($subscription, $row, $reference, $notes, $reviewerId, $statusId, $meta, $credit) {
            $invoice = SubscriptionInvoice::create([
                'subscription_id'     => $subscription->id,
                'tenant_id'           => $subscription->tenant_id,
                'status_id'           => $statusId,
                'amount'              => $row->amount,
                'currency'            => $row->currency,
                'billing_reason'      => self::INTENT,
                'invoice_date'        => now(),
                'paid_at'             => now(),
                'external_invoice_id' => $reference,
                'notes'               => $notes ?? (!empty($meta['auto']) ? 'Recarga automática' : 'Recarga de saldo'),
            ]);

            DB::table('plan_payments')->where('id', $row->id)->update([
                'status' => 'paid', 'paid_at' => now(), 'invoice_id' => $invoice->id, 'message' => null, 'updated_at' => now(),
            ] + ($reviewerId ? ['reviewed_by' => $reviewerId, 'reviewed_at' => now()] : []));

            MessageWallet::topup($subscription->tenant_id, $credit, $row->id, (string) ($meta['bonus'] ?? '0'), $row->created_by);

            return $invoice;
        });

        try {
            PlanInvoices::issue($invoice);
        } catch (\Throwable $e) {
            report($e);
        }

        MessageWallet::tell(
            $subscription->tenant_id,
            'wallet.topup',
            'Saldo recargado',
            'Sumamos ' . Currency::format((float) $credit, $row->currency) . ' a tu saldo para correos. Tu plan sigue igual.',
            "wallet-topup:{$row->id}",
        );

        return $invoice;
    }

    public static function chargeFailed(object $row, string $message): void
    {
        $meta = json_decode((string) ($row->meta ?? ''), true) ?: [];

        if (!empty($meta['auto'])) {
            MessageWallet::settings($row->tenant_id, ['auto_topup' => false]);
        }

        MessageWallet::tell(
            $row->tenant_id,
            'wallet.topup_failed',
            !empty($meta['auto']) ? 'No se pudo hacer la recarga automática' : 'No se pudo recargar tu saldo',
            'No se pudo cobrar ' . Currency::format((float) $row->amount, $row->currency) . ' a tu tarjeta: ' . rtrim($message, '.') . '. Tu plan sigue igual.'
                . (!empty($meta['auto']) ? ' Apagamos la recarga automática para no volver a intentarlo; puedes encenderla otra vez en Saldo para correos.' : ''),
            "wallet-topup-failed:{$row->id}",
        );
    }

    public static function autoSpent(Tenant $tenant): string
    {
        return bcadd((string) (DB::table('plan_payments')->where('tenant_id', $tenant->id)->where('intent', self::INTENT)
            ->whereIn('status', ['paid', 'pending'])->whereRaw("meta->>'auto' = 'true'")
            ->where('created_at', '>=', MessageQuota::monthStart($tenant)->toIso8601String())->sum('amount') ?: '0'), '0', 2);
    }

    public static function autoTopup(): int
    {
        if (!MessageWallet::enabled()) {
            return 0;
        }

        $done = 0;
        $ids = Rls::bypass(fn () => DB::table('message_wallets as w')->join('tenants as t', 't.id', '=', 'w.tenant_id')
            ->where('w.auto_topup', true)->where('w.paused', false)->where('t.status', 'active')->whereNull('t.deleted_at')
            ->whereRaw('w.balance - w.reserved < w.auto_below')->pluck('w.tenant_id'));

        foreach ($ids as $tenantId) {
            try {
                $done += Rls::bypass(fn () => self::autoFor($tenantId)) ? 1 : 0;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $done;
    }

    private static function autoFor(string $tenantId): bool
    {
        Subscriptions::forget($tenantId);
        $subscription = Subscriptions::latest($tenantId);

        if (!$subscription || !PlanBilling::savedCard($subscription) || Subscriptions::lockedFor($tenantId)) {
            return false;
        }

        return (bool) ChargeLock::attempt($tenantId, "plan:{$subscription->id}", function () use ($tenantId, $subscription) {
            $wallet = MessageWallet::of($tenantId);

            if (!$wallet->auto_topup || $wallet->paused || bccomp(MessageWallet::availableOf($wallet), (string) $wallet->auto_below, MessageWallet::SCALE) >= 0) {
                return false;
            }

            $amount = bcadd((string) $wallet->auto_amount, '0', 2);
            $tenant = Tenant::find($tenantId);

            if (bccomp(bcadd(self::autoSpent($tenant), $amount, 2), (string) $wallet->auto_month_max, 2) > 0) {
                MessageWallet::tell($tenantId, 'wallet.topup_failed', 'Llegaste al tope de recargas automáticas del mes', 'No volveremos a recargar solos hasta el próximo mes. Puedes recargar tú o subir el tope en Saldo para correos.', 'wallet-auto-max:' . MessageQuota::monthStart($tenant)->format('Y-m'));

                return false;
            }

            return PlanBilling::chargeTopup($subscription, (float) $amount, self::meta($amount, true))['ok'];
        });
    }

    public static function reconcile(): array
    {
        $to = now('America/Lima')->startOfMonth();
        $from = $to->copy()->subMonth();
        $emails = MessageWallet::emailCost($from, $to);
        $applied = Rls::bypass(fn () => DB::table('plan_payments as p')
            ->where('p.intent', self::INTENT)->where('p.status', 'paid')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('message_wallet_moves as m')->whereColumn('m.plan_payment_id', 'p.id')->where('m.kind', 'topup'))
            ->pluck('p.id')->all());

        return ['month' => $from->format('Y-m'), 'emails' => (int) $emails->emails, 'cost' => bcadd((string) $emails->cost, '0', 2), 'missing' => $applied];
    }

    public static function present(object $row): array
    {
        return [
            'payment_id'   => $row->id,
            'status'       => $row->status,
            'amount'       => bcadd((string) $row->amount, '0', 2),
            'currency'     => $row->currency,
            'method'       => $row->method_label ?? match ($row->kind) {
                'charge' => 'Tarjeta guardada',
                default  => 'Pago en línea',
            },
            'message'      => $row->message,
            'checkout_url' => $row->status === 'pending' ? $row->checkout_url : null,
            'created_at'   => \Illuminate\Support\Carbon::parse($row->created_at)->toIso8601String(),
        ];
    }

    public static function open(Subscription $subscription): array
    {
        return DB::table('plan_payments')->where('subscription_id', $subscription->id)->where('intent', self::INTENT)
            ->where(fn ($q) => $q->where('status', 'review')
                ->orWhere(fn ($p) => $p->where('status', 'pending')->whereNotNull('checkout_url')->where('created_at', '>', now()->subDay()))
                ->orWhere(fn ($p) => $p->where('status', 'rejected')->where('reviewed_at', '>', now()->subDays(7)))
                ->orWhere(fn ($p) => $p->whereIn('status', ['paid', 'failed'])->where('updated_at', '>', now()->subHour())))
            ->orderByDesc('updated_at')->orderByDesc('created_at')->limit(5)->get()->map(fn ($row) => self::present($row))->all();
    }
}
