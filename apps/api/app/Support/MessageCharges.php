<?php

namespace App\Support;

use App\Exceptions\WalletException;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class MessageCharges
{
    public const SHADOW = 'growth.wallet_shadow';

    public const NO_BALANCE = 'Sin saldo';

    public const STOPPED = 'Tu empresa está en solo lectura o suspendida: no se envían promociones.';

    private const ALIVE = ['reserved', 'included', 'external', 'free', 'charged'];

    private const UNSENT = ['cancelled', 'not_sent', 'failed'];

    public static function shadow(): bool
    {
        return !MessageWallet::enabled() && (bool) PlatformSetting::value(self::SHADOW);
    }

    public static function active(): bool
    {
        return MessageWallet::enabled() || self::shadow();
    }

    public static function category(object $message): string
    {
        return Promotions::is($message) ? 'marketing' : 'utility';
    }

    public static function open(Tenant $tenant, object $message): ?string
    {
        if (!self::active() || !in_array($message->channel, ['email', 'whatsapp'], true)) {
            return null;
        }

        $category = self::category($message);
        $campaignId = $message->entity_type === 'campaign' ? $message->entity_id : null;
        $ruleId = $message->entity_type === 'automation' ? $message->entity_id : null;
        $links = [
            'message_id'         => $message->id,
            'campaign_id'        => $campaignId && DB::table('marketing_campaigns')->where('id', $campaignId)->exists() ? $campaignId : null,
            'automation_rule_id' => $ruleId && DB::table('automation_rules')->where('id', $ruleId)->exists() ? $ruleId : null,
        ];

        try {
            if (self::shadow()) {
                MessageWallet::note($tenant, $message->channel, $category, $links, true);

                return null;
            }

            if ($links['campaign_id'] && $message->channel === 'email' && MessageWallet::claim($tenant->id, $links['campaign_id'], 'email', $message->id)) {
                return null;
            }

            MessageWallet::billing($tenant, $message->channel, $category) === 'wallet'
                ? MessageWallet::reserve($tenant, $message->channel, $category, 1, $links)
                : MessageWallet::note($tenant, $message->channel, $category, $links);

            return null;
        } catch (UniqueConstraintViolationException) {
            return null;
        } catch (WalletException $e) {
            return $e->reason === WalletException::SHORT ? self::NO_BALANCE : $e->getMessage();
        } catch (\Throwable $e) {
            report($e);

            return self::shadow() || $category !== 'marketing' ? null : 'No se pudo apartar el costo de este mensaje. Vuelve a intentarlo.';
        }
    }

    public static function attach(Tenant $tenant, object $message): object
    {
        if (!in_array($message->status, ['queued', 'scheduled'], true) || !($why = self::open($tenant, $message))) {
            return $message;
        }

        DB::table('messages')->where('id', $message->id)->update(['status' => 'not_sent', 'error' => mb_substr($why, 0, 500), 'updated_at' => now()]);

        return DB::table('messages')->where('id', $message->id)->first();
    }

    public static function gate(Tenant $tenant, object $message): ?string
    {
        if (!self::active()) {
            return null;
        }

        $charge = DB::table('message_charges')->where('message_id', $message->id)->first();

        if ($charge && in_array($charge->status, self::ALIVE, true) && (bool) $charge->shadow === self::shadow()) {
            return null;
        }

        if ($charge) {
            MessageWallet::release($charge->id, 'Se volvió a intentar el envío.');
            DB::table('message_charges')->where('id', $charge->id)->update(['message_id' => null]);
        }

        return self::open($tenant, $message);
    }

    public static function sent(string $messageId, string $channel, ?string $providerId = null): void
    {
        self::quietly(function () use ($messageId, $channel, $providerId) {
            $charge = DB::table('message_charges')->where('message_id', $messageId)->first(['id']);

            if (!$charge) {
                return;
            }

            $channel === 'email'
                ? MessageWallet::settle($charge->id, $providerId)
                : DB::table('message_charges')->where('id', $charge->id)->update(['provider_message_id' => $providerId ? mb_substr($providerId, 0, 190) : null]);
        });
    }

    public static function dropped(string $messageId, string $reason): void
    {
        self::quietly(function () use ($messageId, $reason) {
            if ($id = DB::table('message_charges')->where('message_id', $messageId)->value('id')) {
                MessageWallet::release($id, $reason);
            }
        });
    }

    public static function service(Tenant $tenant, object $row): void
    {
        if (!self::active() || !in_array($row->status, ['sent', 'simulated'], true)) {
            return;
        }

        self::quietly(function () use ($tenant, $row) {
            if (!DB::table('message_charges')->where('whatsapp_message_id', $row->id)->exists()) {
                MessageWallet::note($tenant, 'whatsapp', 'service', ['whatsapp_message_id' => $row->id, 'provider_message_id' => $row->provider_message_id], self::shadow());
            }
        });
    }

    public static function status(Tenant $tenant, string $providerId, string $status, ?array $pricing): void
    {
        if (!$pricing && !in_array($status, ['delivered', 'read', 'failed'], true)) {
            return;
        }

        self::quietly(function () use ($tenant, $providerId, $status, $pricing) {
            $charge = DB::table('message_charges')->where('tenant_id', $tenant->id)->where('channel', 'whatsapp')->where('provider_message_id', $providerId)->first();

            if (!$charge || in_array($charge->status, ['released', 'free'], true)) {
                return;
            }

            if ($status === 'failed') {
                MessageWallet::release($charge->id, 'WhatsApp no pudo entregar el mensaje.');

                return;
            }

            if (($pricing['billable'] ?? null) === false) {
                MessageWallet::free($charge->id);

                return;
            }

            $category = $pricing['category'] ?? null;

            if (in_array($category, ['marketing', 'utility', 'service', 'authentication'], true) && $category !== $charge->category) {
                $rate = MessageRates::current('whatsapp', $category);
                DB::table('message_charges')->where('id', $charge->id)->update(['category' => $category, 'rate_id' => $rate->id ?? $charge->rate_id, 'unit_cost' => $rate->cost ?? $charge->unit_cost]);
            }

            if (in_array($status, ['delivered', 'read'], true)) {
                MessageWallet::settle($charge->id);
            }
        });
    }

    public static function sweep(?string $tenantId = null, int $limit = 2000): int
    {
        $rows = DB::table('message_charges as c')->join('messages as m', 'm.id', '=', 'c.message_id')
            ->when($tenantId, fn ($q, $id) => $q->where('c.tenant_id', $id))
            ->where('c.created_at', '>=', now()->subDays(45)->toIso8601String())
            ->whereNull('c.settled_at')->whereIn('c.status', ['reserved', 'included', 'external'])
            ->where(fn ($q) => $q->whereIn('m.status', self::UNSENT)
                ->orWhere(fn ($q) => $q->where('c.channel', 'email')->whereIn('m.status', ['sent', 'simulated', 'delivered', 'read'])))
            ->limit($limit)->get(['c.id', 'm.status']);

        foreach ($rows as $row) {
            self::quietly(fn () => in_array($row->status, self::UNSENT, true)
                ? MessageWallet::release($row->id, $row->status === 'cancelled' ? 'Se canceló el envío.' : 'No se envió.')
                : MessageWallet::settle($row->id));
        }

        return $rows->count();
    }

    public static function shadowReport(Carbon $from, Carbon $to): array
    {
        return Rls::bypass(function () use ($from, $to) {
            $charges = DB::table('message_charges')->where('channel', 'email')->whereIn('status', ['charged', 'included', 'free'])
                ->whereNotNull('settled_at')->where('settled_at', '>=', $from)->where('settled_at', '<', $to)
                ->selectRaw("count(*) AS total, count(*) FILTER (WHERE status = 'charged') AS paid, count(*) FILTER (WHERE status = 'included') AS included, count(*) FILTER (WHERE status = 'free') AS free, coalesce(sum(unit_cost), 0) AS cost, coalesce(sum(unit_price) FILTER (WHERE status = 'charged'), 0) AS price")->first();
            $sent = DB::table('messages')->where('channel', 'email')->where('provider', 'platform')->where('sent_at', '>=', $from)->where('sent_at', '<', $to)->count();

            return ['charges' => (int) $charges->total, 'paid' => (int) $charges->paid, 'included' => (int) $charges->included, 'free' => (int) $charges->free, 'cost' => (string) $charges->cost, 'price' => (string) $charges->price, 'sent' => $sent];
        });
    }

    private static function quietly(callable $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
