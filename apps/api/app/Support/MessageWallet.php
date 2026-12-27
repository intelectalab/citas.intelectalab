<?php

namespace App\Support;

use App\Exceptions\WalletException;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MessageWallet
{
    public const SWITCH = 'growth.wallet';

    public const SCALE = 4;

    public const INCLUDED_LIMIT = 'campaign_emails_platform_month';

    public const HOLD_HOURS = 72;

    public const LINK = '/wallet';

    public const MOVES = [
        'topup'  => 'Recarga',
        'charge' => 'Correo enviado',
        'refund' => 'Devolución',
        'bonus'  => 'Saldo de cortesía',
        'adjust' => 'Ajuste de la plataforma',
    ];

    public const OFF_TEXT = 'El saldo para correos todavía no está disponible.';

    private const ZERO = '0.0000';

    public static function enabled(): bool
    {
        return (bool) PlatformSetting::value(self::SWITCH);
    }

    public static function of(string $tenantId): object
    {
        return Rls::asTenant($tenantId, function () use ($tenantId) {
            $row = DB::table('message_wallets')->where('tenant_id', $tenantId)->first();

            if ($row) {
                return $row;
            }

            DB::table('message_wallets')->insertOrIgnore(['tenant_id' => $tenantId, 'currency' => MessageRates::CURRENCY]);

            return DB::table('message_wallets')->where('tenant_id', $tenantId)->first();
        });
    }

    public static function availableOf(object $wallet): string
    {
        return bcsub((string) $wallet->balance, (string) $wallet->reserved, self::SCALE);
    }

    public static function available(string $tenantId): string
    {
        return self::availableOf(self::of($tenantId));
    }

    public static function includedLimit(Tenant $tenant): int
    {
        if (!$tenant->hasModule('marketing')) {
            return 0;
        }

        $value = $tenant->planLimits()[self::INCLUDED_LIMIT] ?? 0;

        return is_numeric($value) ? max(0, (int) $value) : 0;
    }

    public static function includedUsed(Tenant $tenant): int
    {
        return Rls::asTenant($tenant->id, fn () => DB::table('message_charges')->where('tenant_id', $tenant->id)
            ->where('channel', 'email')->where('status', 'included')->where('shadow', !self::enabled())
            ->where('created_at', '>=', MessageQuota::monthStart($tenant)->toIso8601String())
            ->count());
    }

    public static function billing(Tenant $tenant, string $channel, string $category): string
    {
        return match (true) {
            $channel === 'whatsapp'                            => 'meta',
            Messaging::ownEmailConfig($tenant->id) !== null    => 'own',
            $category !== 'marketing'                          => 'free',
            default                                            => 'wallet',
        };
    }

    public static function quote(Tenant $tenant, string $channel, string $category, int $count): array
    {
        return Rls::asTenant($tenant->id, fn () => self::price($tenant, self::of($tenant->id), $channel, $category, $count));
    }

    private static function price(Tenant $tenant, object $wallet, string $channel, string $category, int $count): array
    {
        $count = max(0, $count);
        $billing = self::billing($tenant, $channel, $category);
        $rate = in_array($billing, ['meta', 'wallet'], true) ? MessageRates::current($channel, $category) : null;

        if ($billing === 'wallet' && !$rate) {
            throw new WalletException(WalletException::NO_RATE, 'Falta el precio del correo. Avísale a soporte.');
        }

        $unit = match ($billing) {
            'meta'   => bcadd((string) ($rate->cost ?? '0'), '0', self::SCALE),
            'wallet' => (string) $rate->price,
            default  => self::ZERO,
        };
        $limit = $billing === 'wallet' ? self::includedLimit($tenant) : 0;
        $left = $billing === 'wallet' ? max(0, $limit - self::includedUsed($tenant)) : 0;
        $included = min($count, $left);
        $pay = $count - $included;
        $total = bcmul($unit, (string) $pay, self::SCALE);
        $available = self::availableOf($wallet);
        $after = $billing === 'wallet' ? bcsub($available, $total, self::SCALE) : $available;
        $short = bccomp($after, '0', self::SCALE) < 0;

        return [
            'channel'                => $channel,
            'category'               => $category,
            'billing'                => $billing,
            'currency'               => trim((string) $wallet->currency),
            'unit_price'             => $unit,
            'count'                  => $count,
            'included'               => $included,
            'included_left'          => $left,
            'included_limit'         => $limit,
            'to_pay'                 => $billing === 'wallet' ? $pay : 0,
            'total'                  => $total,
            'available'              => $available,
            'after'                  => $short ? self::ZERO : $after,
            'missing'                => $short ? bcsub('0', $after, self::SCALE) : self::ZERO,
            'enough'                 => !$short,
            'approximate'            => $billing === 'meta',
            'breakeven_appointments' => self::breakeven($tenant, $total),
            'rate_id'                => $rate->id ?? null,
        ];
    }

    public static function breakeven(Tenant $tenant, string $total): ?int
    {
        if (bccomp($total, '0', self::SCALE) <= 0) {
            return null;
        }

        $sales = DB::table('sales')->where('tenant_id', $tenant->id)->where('status', 'paid')
            ->where('created_at', '>=', now()->subDays(90))
            ->selectRaw('count(*) as total, coalesce(avg(total), 0) as ticket')->first();

        if (!$sales || !$sales->total || bccomp((string) $sales->ticket, '0', 2) <= 0) {
            return null;
        }

        $times = bcdiv($total, bcadd((string) $sales->ticket, '0', 6), 6);
        $whole = bcadd($times, '0', 0);

        return (int) (bccomp($times, $whole, 6) > 0 ? bcadd($whole, '1', 0) : $whole);
    }

    public static function reserve(Tenant $tenant, string $channel, string $category, int $count, array $options = []): array
    {
        if (!self::enabled()) {
            throw new WalletException(WalletException::OFF, self::OFF_TEXT);
        }

        abort_if($count < 1, 422, 'No hay a quién enviarle.');

        return Rls::asTenant($tenant->id, fn () => DB::transaction(function () use ($tenant, $channel, $category, $count, $options) {
            $wallet = self::lock($tenant->id);
            $quote = self::price($tenant, $wallet, $channel, $category, $count);
            $expected = $options['expected_total'] ?? null;

            if ($tenant->status !== 'active' || Subscriptions::lockedFor($tenant->id)) {
                throw new WalletException(WalletException::BLOCKED, 'Tu empresa está en solo lectura o suspendida: no se envían mensajes. Tu saldo se conserva.', $quote);
            }

            if ($quote['billing'] === 'wallet') {
                if ($expected !== null && bccomp(bcadd((string) $expected, '0', self::SCALE), $quote['total'], self::SCALE) !== 0) {
                    throw new WalletException(WalletException::CHANGED, 'El costo cambió. Ahora son ' . self::money($quote['total'], $quote['currency']) . '. Revísalo y vuelve a confirmar.', $quote);
                }

                if ($wallet->paused && $quote['to_pay'] > 0) {
                    throw new WalletException(WalletException::BLOCKED, 'La plataforma detuvo el uso de tu saldo. Escribe a soporte.', $quote);
                }

                if (!$quote['enough']) {
                    throw new WalletException(WalletException::SHORT, 'Te faltan ' . self::money($quote['missing'], $quote['currency']) . ' para enviar estos correos. Recarga tu saldo y vuelve a intentarlo.', $quote);
                }
            }

            $statuses = match ($quote['billing']) {
                'wallet' => array_merge(array_fill(0, $quote['included'], 'included'), array_fill(0, $quote['to_pay'], 'reserved')),
                'free'   => array_fill(0, $count, 'free'),
                default  => array_fill(0, $count, 'external'),
            };
            $cost = $quote['rate_id'] ? (string) DB::table('platform_message_rates')->where('id', $quote['rate_id'])->value('cost') : '0';
            $rows = [];

            foreach ($statuses as $i => $status) {
                $rows[] = [
                    'id'                  => (string) Str::uuid(),
                    'tenant_id'           => $tenant->id,
                    'message_id'          => $count === 1 ? ($options['message_id'] ?? null) : null,
                    'whatsapp_message_id' => $count === 1 ? ($options['whatsapp_message_id'] ?? null) : null,
                    'campaign_id'         => $options['campaign_id'] ?? null,
                    'automation_rule_id'  => $options['automation_rule_id'] ?? null,
                    'channel'             => $channel,
                    'category'            => $category,
                    'status'              => $status,
                    'rate_id'             => $quote['rate_id'],
                    'unit_price'          => $status === 'reserved' ? $quote['unit_price'] : self::ZERO,
                    'unit_cost'           => $cost,
                    'created_at'          => now(),
                ];
            }

            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('message_charges')->insert($chunk);
            }

            if ($quote['billing'] === 'wallet' && $quote['to_pay'] > 0) {
                self::write($wallet, $wallet->balance, bcadd((string) $wallet->reserved, $quote['total'], self::SCALE));
            }

            return ['quote' => $quote, 'charges' => array_column($rows, 'id')];
        }));
    }

    public static function note(Tenant $tenant, string $channel, string $category, array $links = [], bool $shadow = false): string
    {
        return Rls::asTenant($tenant->id, function () use ($tenant, $channel, $category, $links, $shadow) {
            $billing = self::billing($tenant, $channel, $category);
            $rate = in_array($billing, ['meta', 'wallet'], true) ? MessageRates::current($channel, $category) : null;
            $status = match (true) {
                $billing === 'free'   => 'free',
                $billing !== 'wallet' => 'external',
                default               => self::includedUsed($tenant) < self::includedLimit($tenant) ? 'included' : 'reserved',
            };
            $id = (string) Str::uuid();

            abort_if($status === 'reserved' && !$shadow, 500, 'Este mensaje necesita apartar saldo.');

            DB::transaction(fn () => DB::table('message_charges')->insert($links + [
                'id'         => $id,
                'tenant_id'  => $tenant->id,
                'channel'    => $channel,
                'category'   => $category,
                'status'     => $status,
                'rate_id'    => $rate->id ?? null,
                'unit_price' => $status === 'reserved' ? ($rate->price ?? self::ZERO) : self::ZERO,
                'unit_cost'  => $rate->cost ?? '0',
                'shadow'     => $shadow,
                'created_at' => now(),
            ]));

            return $id;
        });
    }

    public static function claim(string $tenantId, string $campaignId, string $channel, string $messageId): ?object
    {
        return Rls::asTenant($tenantId, fn () => DB::selectOne(
            "UPDATE message_charges SET message_id = ? WHERE id = (
                SELECT id FROM message_charges
                WHERE tenant_id = ? AND campaign_id = ? AND channel = ? AND message_id IS NULL AND settled_at IS NULL AND status IN ('reserved', 'included', 'external')
                ORDER BY status = 'included' DESC, id LIMIT 1 FOR UPDATE SKIP LOCKED
            ) RETURNING *",
            [$messageId, $tenantId, $campaignId, $channel],
        ));
    }

    public static function settle(string $chargeId, ?string $providerMessageId = null): bool
    {
        return self::close($chargeId, function (object $charge, object $wallet) use ($providerMessageId) {
            $provider = $providerMessageId !== null ? ['provider_message_id' => mb_substr($providerMessageId, 0, 190)] : [];
            $done = DB::selectOne(
                "UPDATE message_charges SET status = 'charged', settled_at = now(), provider_message_id = coalesce(?, provider_message_id) WHERE id = ? AND status = 'reserved' RETURNING *",
                [$provider['provider_message_id'] ?? null, $charge->id],
            );

            if (!$done) {
                return DB::table('message_charges')->where('id', $charge->id)->whereIn('status', ['included', 'external', 'free'])->whereNull('settled_at')
                    ->update($provider + ['settled_at' => now()]) > 0;
            }

            if ($done->shadow) {
                return true;
            }

            $price = (string) $done->unit_price;
            $balance = bcsub((string) $wallet->balance, $price, self::SCALE);
            self::write($wallet, $balance, bcsub((string) $wallet->reserved, $price, self::SCALE));
            self::move($charge->tenant_id, 'charge', bcsub('0', $price, self::SCALE), $balance, ['charge_id' => $charge->id]);

            return true;
        });
    }

    public static function release(string $chargeId, ?string $reason = null): bool
    {
        return self::drop($chargeId, 'released', $reason, "status = 'reserved' OR (status IN ('included', 'external') AND settled_at IS NULL)");
    }

    public static function free(string $chargeId, ?string $reason = null): bool
    {
        return self::drop($chargeId, 'free', $reason ?? 'Meta informó que no lo cobra.', "status IN ('reserved', 'external')");
    }

    public static function releaseCampaign(string $tenantId, string $campaignId, string $reason, bool $onlyUnclaimed = true): int
    {
        $ids = Rls::asTenant($tenantId, fn () => DB::table('message_charges')->where('tenant_id', $tenantId)->where('campaign_id', $campaignId)
            ->whereIn('status', ['reserved', 'included', 'external'])->whereNull('settled_at')
            ->when($onlyUnclaimed, fn ($q) => $q->whereNull('message_id'))
            ->pluck('id'));

        return Rls::asTenant($tenantId, fn () => $ids->filter(fn ($id) => self::release($id, $reason))->count());
    }

    private static function drop(string $chargeId, string $status, ?string $reason, string $where): bool
    {
        return self::close($chargeId, function (object $charge, object $wallet) use ($status, $reason, $where) {
            $current = DB::table('message_charges')->where('id', $charge->id)->lockForUpdate()->first();
            $done = DB::selectOne(
                "UPDATE message_charges SET status = ?, reason = ?, settled_at = now(), unit_cost = CASE WHEN ? = 'free' THEN 0 ELSE unit_cost END WHERE id = ? AND ({$where}) RETURNING id",
                [$status, $reason !== null ? mb_substr($reason, 0, 200) : null, $status, $charge->id],
            );

            if (!$done) {
                return false;
            }

            if ($current->status === 'reserved' && !$current->shadow) {
                self::write($wallet, $wallet->balance, bcsub((string) $wallet->reserved, (string) $current->unit_price, self::SCALE));
            }

            return true;
        });
    }

    private static function close(string $chargeId, callable $work): bool
    {
        $charge = DB::table('message_charges')->where('id', $chargeId)->first();

        if (!$charge) {
            return false;
        }

        return Rls::asTenant($charge->tenant_id, fn () => DB::transaction(
            fn () => $work($charge, $charge->status === 'reserved' && !$charge->shadow ? self::lock($charge->tenant_id) : (object) [])
        ));
    }

    public static function topup(string $tenantId, string $credit, string $paymentId, string $bonus = '0', ?string $userId = null): bool
    {
        return Rls::asTenant($tenantId, fn () => DB::transaction(function () use ($tenantId, $credit, $paymentId, $bonus, $userId) {
            $applied = false;

            foreach (['topup' => $credit, 'bonus' => $bonus] as $kind => $amount) {
                $amount = bcadd($amount, '0', self::SCALE);

                if (bccomp($amount, '0', self::SCALE) <= 0) {
                    continue;
                }

                $wallet = self::lock($tenantId);
                $balance = bcadd((string) $wallet->balance, $amount, self::SCALE);

                if (self::move($tenantId, $kind, $amount, $balance, ['plan_payment_id' => $paymentId, 'created_by' => $userId])) {
                    self::write($wallet, $balance, (string) $wallet->reserved);
                    $applied = true;
                }
            }

            return $applied;
        }));
    }

    public static function adjust(string $tenantId, string $kind, string $amount, string $note, string $userId): object
    {
        $note = trim($note);
        $amount = bcadd($amount, '0', self::SCALE);

        if (!in_array($kind, ['bonus', 'adjust'], true) || bccomp($amount, '0', self::SCALE) === 0) {
            throw ValidationException::withMessages(['amount' => 'Escribe un monto distinto de cero.']);
        }

        if (mb_strlen($note) < 5) {
            throw ValidationException::withMessages(['note' => 'Escribe el motivo, con al menos 5 letras.']);
        }

        if ($kind === 'bonus' && bccomp($amount, '0', self::SCALE) < 0) {
            throw ValidationException::withMessages(['amount' => 'El saldo de cortesía suma: escribe un monto mayor que cero.']);
        }

        return Rls::asTenant($tenantId, fn () => DB::transaction(function () use ($tenantId, $kind, $amount, $note, $userId) {
            $wallet = self::lock($tenantId);
            $balance = bcadd((string) $wallet->balance, $amount, self::SCALE);

            if (bccomp($balance, (string) $wallet->reserved, self::SCALE) < 0) {
                throw ValidationException::withMessages(['amount' => 'No se puede quitar más de lo disponible: ' . self::money(self::availableOf($wallet), trim((string) $wallet->currency)) . '.']);
            }

            self::write($wallet, $balance, (string) $wallet->reserved);
            self::move($tenantId, $kind, $amount, $balance, ['note' => mb_substr($note, 0, 200), 'created_by' => $userId]);

            return DB::table('message_wallets')->where('tenant_id', $tenantId)->first();
        }));
    }

    public static function settings(string $tenantId, array $values): object
    {
        return Rls::asTenant($tenantId, fn () => DB::transaction(function () use ($tenantId, $values) {
            self::lock($tenantId);
            DB::table('message_wallets')->where('tenant_id', $tenantId)
                ->update(array_intersect_key($values, array_flip(['low_alert_at', 'auto_topup', 'auto_below', 'auto_amount', 'auto_month_max', 'paused'])) + ['updated_at' => now()]);

            return DB::table('message_wallets')->where('tenant_id', $tenantId)->first();
        }));
    }

    private static function lock(string $tenantId): object
    {
        $wallet = DB::table('message_wallets')->where('tenant_id', $tenantId)->lockForUpdate()->first();

        if ($wallet) {
            return $wallet;
        }

        self::of($tenantId);

        return DB::table('message_wallets')->where('tenant_id', $tenantId)->lockForUpdate()->first();
    }

    private static function write(object $wallet, mixed $balance, mixed $reserved): void
    {
        $before = self::availableOf($wallet);
        $after = bcsub((string) $balance, (string) $reserved, self::SCALE);

        DB::table('message_wallets')->where('tenant_id', $wallet->tenant_id)
            ->update(['balance' => $balance, 'reserved' => $reserved, 'updated_at' => now()]);

        if (bccomp($after, $before, self::SCALE) < 0) {
            self::warn($wallet, $before, $after);
        }
    }

    private static function move(string $tenantId, string $kind, string $amount, string $balance, array $extra = []): bool
    {
        if (bccomp($amount, '0', self::SCALE) === 0) {
            return false;
        }

        return DB::table('message_wallet_moves')->insertOrIgnore($extra + [
            'tenant_id'     => $tenantId,
            'kind'          => $kind,
            'amount'        => $amount,
            'balance_after' => $balance,
        ]) > 0;
    }

    private static function warn(object $wallet, string $before, string $after): void
    {
        $low = (string) $wallet->low_alert_at;
        $price = (string) (MessageRates::current('email', 'marketing')->price ?? '0.0001');
        $empty = bccomp($before, $price, self::SCALE) >= 0 && bccomp($after, $price, self::SCALE) < 0;
        $crossed = bccomp($before, $low, self::SCALE) >= 0 && bccomp($after, $low, self::SCALE) < 0;

        if (!$empty && !$crossed) {
            return;
        }

        $tenantId = $wallet->tenant_id;
        $cycle = (string) (DB::table('message_wallet_moves')->where('tenant_id', $tenantId)->where('amount', '>', 0)->max('seq') ?? 0);
        $currency = trim((string) $wallet->currency);

        DB::afterCommit(fn () => self::tell(
            $tenantId,
            $empty ? 'wallet.empty' : 'wallet.low',
            $empty ? 'Te quedaste sin saldo para correos' : 'Te queda poco saldo para correos',
            ($empty
                ? 'Las campañas y automatizaciones por correo no saldrán hasta que recargues.'
                : 'Te quedan ' . self::money($after, $currency) . ' para campañas y automatizaciones por correo.')
                . ' Los avisos de cita siguen saliendo siempre.',
            ($empty ? 'wallet-empty:' : 'wallet-low:') . $cycle,
        ));
    }

    public static function tell(string $tenantId, string $type, string $title, string $body, string $key): void
    {
        try {
            Rls::asTenant($tenantId, function () use ($tenantId, $type, $title, $body, $key) {
                foreach (Notifier::adminIds($tenantId) as $userId) {
                    Notifier::send($tenantId, $userId, $type, $title, $body, self::LINK, 'wallet', null, $key);
                }
            });
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function money(string $amount, string $currency = MessageRates::CURRENCY): string
    {
        return Currency::format(round((float) $amount, 2), $currency);
    }

    public static function releaseStale(int $limit = 5000): int
    {
        $done = 0;
        $ids = Rls::bypass(fn () => DB::table('message_charges')->where('status', 'reserved')
            ->where('created_at', '<', now()->subHours(self::HOLD_HOURS))->orderBy('created_at')->limit($limit)->pluck('id'));

        foreach ($ids as $id) {
            try {
                $done += Rls::bypass(fn () => self::release($id, 'Pasaron ' . self::HOLD_HOURS . ' horas sin enviarse.')) ? 1 : 0;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $done;
    }

    public static function mismatches(): array
    {
        return Rls::bypass(fn () => array_map(fn ($row) => (array) $row, DB::select(<<<'SQL'
            SELECT w.tenant_id, t.name AS tenant, w.balance, w.reserved,
                   coalesce(m.total, 0)::numeric(14,4) AS moves, coalesce(c.total, 0)::numeric(14,4) AS open_charges
            FROM message_wallets w
            JOIN tenants t ON t.id = w.tenant_id
            LEFT JOIN (SELECT tenant_id, sum(amount) AS total FROM message_wallet_moves GROUP BY tenant_id) m ON m.tenant_id = w.tenant_id
            LEFT JOIN (SELECT tenant_id, sum(unit_price) AS total FROM message_charges WHERE status = 'reserved' AND NOT shadow GROUP BY tenant_id) c ON c.tenant_id = w.tenant_id
            WHERE w.balance <> coalesce(m.total, 0) OR w.reserved <> coalesce(c.total, 0)
            ORDER BY t.name
        SQL)));
    }

    public static function emailCost(Carbon $from, Carbon $to): object
    {
        return Rls::bypass(fn () => DB::table('message_charges')->where('channel', 'email')->whereIn('status', ['charged', 'included'])
            ->whereNotNull('settled_at')->where('settled_at', '>=', $from)->where('settled_at', '<', $to)
            ->selectRaw('count(*) AS emails, coalesce(sum(unit_cost), 0) AS cost')->first());
    }

    public static function present(Tenant $tenant): array
    {
        $wallet = self::of($tenant->id);
        $rate = MessageRates::current('email', 'marketing');
        $limit = self::includedLimit($tenant);
        $used = self::includedUsed($tenant);

        return [
            'currency'       => trim((string) $wallet->currency),
            'balance'        => (string) $wallet->balance,
            'reserved'       => (string) $wallet->reserved,
            'available'      => self::availableOf($wallet),
            'low_alert_at'   => (string) $wallet->low_alert_at,
            'auto_topup'     => (bool) $wallet->auto_topup,
            'auto_below'     => $wallet->auto_below !== null ? (string) $wallet->auto_below : null,
            'auto_amount'    => $wallet->auto_amount !== null ? (string) $wallet->auto_amount : null,
            'auto_month_max' => $wallet->auto_month_max !== null ? (string) $wallet->auto_month_max : null,
            'paused'         => (bool) $wallet->paused,
            'email_price'    => $rate ? (string) $rate->price : null,
            'included'       => ['limit' => $limit, 'used' => $used, 'left' => max(0, $limit - $used)],
            'own_email'      => Rls::asTenant($tenant->id, fn () => Messaging::ownEmailConfig($tenant->id) !== null),
        ];
    }

    public static function moves(Tenant $tenant, array $filters = [], int $limit = 50): array
    {
        $zone = $tenant->zone();

        return Rls::asTenant($tenant->id, function () use ($tenant, $filters, $limit, $zone) {
            $rows = DB::table('message_wallet_moves as m')
                ->leftJoin('message_charges as c', 'c.id', '=', 'm.charge_id')
                ->leftJoin('marketing_campaigns as mc', 'mc.id', '=', 'c.campaign_id')
                ->leftJoin('automation_rules as ar', 'ar.id', '=', 'c.automation_rule_id')
                ->where('m.tenant_id', $tenant->id)
                ->when(!empty($filters['cursor']), fn ($q) => $q->where('m.seq', '<', (int) $filters['cursor']))
                ->when(!empty($filters['kind']), fn ($q) => $q->where('m.kind', $filters['kind']))
                ->when(!empty($filters['from']), fn ($q) => $q->where('m.created_at', '>=', Carbon::parse($filters['from'], $zone)->startOfDay()->toIso8601String()))
                ->when(!empty($filters['to']), fn ($q) => $q->where('m.created_at', '<', Carbon::parse($filters['to'], $zone)->addDay()->startOfDay()->toIso8601String()))
                ->orderByDesc('m.seq')->limit($limit + 1)
                ->get(['m.*', 'mc.name as campaign', 'ar.name as automation']);
            $more = $rows->count() > $limit;
            $rows = $rows->take($limit);

            return [
                'items' => $rows->map(fn ($row) => [
                    'id'            => $row->id,
                    'kind'          => $row->kind,
                    'amount'        => (string) $row->amount,
                    'balance_after' => (string) $row->balance_after,
                    'label'         => self::MOVES[$row->kind] . match (true) {
                        $row->kind !== 'charge'     => '',
                        $row->campaign !== null     => " · Campaña «{$row->campaign}»",
                        $row->automation !== null   => " · {$row->automation}",
                        default                     => '',
                    },
                    'note'          => $row->note,
                    'created_at'    => Carbon::parse($row->created_at)->toIso8601String(),
                ])->values()->all(),
                'next_cursor' => $more ? (string) $rows->last()->seq : null,
            ];
        });
    }
}
