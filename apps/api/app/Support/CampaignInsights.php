<?php

namespace App\Support;

use App\Exceptions\WalletException;
use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class CampaignInsights
{
    public const GOALS = [
        'win_back'   => ['label' => 'Recuperar a quienes no vuelven', 'hint' => 'Escríbeles a quienes ya no vienen y no tienen una cita próxima.', 'group' => 'inactive'],
        'fill_hours' => ['label' => 'Llenar horas libres', 'hint' => 'Avisa a quienes vienen seguido que tienes horarios disponibles.', 'group' => 'frequent'],
        'promote'    => ['label' => 'Promocionar un servicio', 'hint' => 'Cuenta una novedad u ofrece un servicio.', 'group' => 'all'],
        'birthday'   => ['label' => 'Saludar por cumpleaños', 'hint' => 'Para quienes cumplen años este mes.', 'group' => 'birthday_month'],
        'at_risk'    => ['label' => 'Cuidar a quienes se están alejando', 'hint' => 'Llevan más tiempo de lo normal sin venir.', 'group' => 'at_risk'],
        'custom'     => ['label' => 'Empezar de cero', 'hint' => 'Elige tú a quién y qué escribir.', 'group' => 'all'],
    ];

    public const RESEND_HOURS = 48;

    public const MIN_CAMPAIGNS = 3;

    public const MIN_SENDS = 200;

    private const HOUR_SENDS = 50;

    public static function goals(Tenant $tenant, ?string $branchId = null): array
    {
        return collect(self::GOALS)->map(fn ($goal, $key) => [
            'key'   => $key,
            'label' => $goal['label'],
            'hint'  => $goal['hint'],
            'group' => $goal['group'],
            'count' => Campaigns::customers($tenant, array_filter(['group' => $goal['group'], 'only_branch' => $branchId]))->count(),
        ])->values()->all();
    }

    public static function quotes(Tenant $tenant, array $audience): array
    {
        $quotes = ['whatsapp' => null, 'email' => null];

        foreach (Campaigns::channelsOf($audience['channel']) as $channel) {
            if ($channel === 'email' && !MessageWallet::enabled()) {
                continue;
            }

            try {
                $quote = MessageWallet::quote($tenant, $channel, 'marketing', (int) ($audience['channels'][$channel]['eligible'] ?? 0));
                $quotes[$channel] = $channel === 'whatsapp' && !$quote['rate_id'] ? null : $quote;
            } catch (WalletException) {
                continue;
            }
        }

        return $quotes;
    }

    public static function bestHour(Tenant $tenant): ?array
    {
        $rows = DB::table('marketing_campaign_recipients as r')->join('messages as m', 'm.id', '=', 'r.message_id')
            ->where('r.tenant_id', $tenant->id)->whereIn('m.status', Campaigns::REACHED)->where('m.sent_at', '>=', now()->subMonths(6)->toIso8601String())
            ->groupByRaw('1')->selectRaw("extract(hour from m.sent_at at time zone ?)::int AS hour, count(*) AS sent, count(*) FILTER (WHERE r.opened_at IS NOT NULL OR m.status = 'read') AS reads", [$tenant->zone()])->get();
        $campaigns = DB::table('marketing_campaigns')->where('tenant_id', $tenant->id)->where('status', 'sent')->where('sent_at', '>=', now()->subMonths(6)->toIso8601String())->count();

        if ($campaigns < self::MIN_CAMPAIGNS || $rows->sum('sent') < self::MIN_SENDS) {
            return null;
        }

        $hours = Promotions::hours();
        $best = $rows->filter(fn ($r) => $r->sent >= self::HOUR_SENDS && $r->reads > 0 && $r->hour >= $hours['from'] && $r->hour < $hours['until'])
            ->sortByDesc(fn ($r) => $r->reads / $r->sent)->first();

        return $best ? ['hour' => sprintf('%02d:00', $best->hour), 'campaigns' => $campaigns, 'sent' => (int) $rows->sum('sent')] : null;
    }

    public static function cost(Tenant $tenant, object $campaign, array $results): array
    {
        $rows = DB::table('message_charges')->where('campaign_id', $campaign->id)->whereNotIn('status', ['released'])->whereNotNull('message_id')->groupBy('channel')
            ->selectRaw("channel, count(*) AS total, coalesce(sum(unit_cost) FILTER (WHERE status <> 'free'), 0) AS cost, coalesce(sum(unit_price), 0) AS price, count(*) FILTER (WHERE status = 'included') AS included")->get()->keyBy('channel');
        $sent = (int) ($results['by_channel']['whatsapp']['sent'] ?? 0);
        $rate = $sent > 0 && !isset($rows['whatsapp']) ? MessageRates::current('whatsapp', 'marketing') : null;

        return [
            'currency'       => MessageRates::CURRENCY,
            'whatsapp'       => isset($rows['whatsapp']) ? bcadd((string) $rows['whatsapp']->cost, '0', MessageWallet::SCALE) : ($rate ? bcmul((string) $rate->cost, (string) $sent, MessageWallet::SCALE) : null),
            'email'          => isset($rows['email']) && MessageWallet::enabled() ? bcadd((string) $rows['email']->price, '0', MessageWallet::SCALE) : null,
            'email_included' => MessageWallet::enabled() ? (int) ($rows['email']->included ?? 0) : 0,
        ];
    }

    public static function breakeven(Tenant $tenant, array $cost): ?int
    {
        return MessageWallet::breakeven($tenant, bcadd($cost['whatsapp'] ?? '0', $cost['email'] ?? '0', MessageWallet::SCALE));
    }

    public static function unsubscribed(object $campaign): int
    {
        if (!$campaign->sent_at) {
            return 0;
        }

        $from = Carbon::parse($campaign->sent_at);

        return DB::table('marketing_campaign_recipients as r')->join('customer_consents as cc', 'cc.customer_id', '=', 'r.customer_id')
            ->where('r.marketing_campaign_id', $campaign->id)->whereNotNull('r.message_id')
            ->whereIn('cc.channel', Promotions::CONSENTS)->where('cc.granted', false)->whereIn('cc.source', Promotions::WITHDRAWN)
            ->where('cc.revoked_at', '>=', $from->toIso8601String())->where('cc.revoked_at', '<', $from->copy()->addDays(Campaigns::BOOKED_DAYS)->toIso8601String())
            ->distinct()->count('r.customer_id');
    }

    public static function resend(Tenant $tenant, object $campaign): array
    {
        $state = fn (bool $can, int $unread, ?string $why) => ['can' => $can, 'unread' => $unread, 'reason' => $why];

        if ($campaign->status !== 'sent' || !$campaign->sent_at || $campaign->resent_from) {
            return $state(false, 0, $campaign->resent_from ? 'Esta campaña ya es un reenvío.' : 'Podrás reenviarla cuando termine de salir.');
        }

        $unread = Campaigns::customers($tenant, ['group' => 'all', 'unread_of' => $campaign->id])->count();
        $from = Carbon::parse($campaign->sent_at)->addHours(self::RESEND_HOURS);

        return match (true) {
            self::resentAs($campaign->id) !== null => $state(false, $unread, 'Ya se reenvió una vez a quienes no la leyeron.'),
            $from->isFuture()                      => $state(false, $unread, 'Podrás reenviarla desde el ' . $from->copy()->setTimezone($tenant->zone())->locale('es')->isoFormat('dddd D [de] MMMM [a las] HH:mm') . ', 2 días después de enviarla.'),
            $unread === 0                          => $state(false, 0, 'Todas las personas la leyeron.'),
            default                                => $state(true, $unread, null),
        };
    }

    public static function resentAs(string $campaignId): ?string
    {
        return DB::table('marketing_campaigns')->where('resent_from', $campaignId)->whereNotIn('status', ['cancelled', 'blocked'])->value('id');
    }

    public static function recipients(Tenant $tenant, object $campaign, array $filters = [], int $limit = 50): array
    {
        $from = $campaign->sent_at ? Carbon::parse($campaign->sent_at) : null;
        $booked = $from
            ? ['EXISTS (SELECT 1 FROM appointments a WHERE a.customer_id = r.customer_id AND a.tenant_id = r.tenant_id AND a.created_at >= ? AND a.created_at < ?)', [$from->toIso8601String(), $from->copy()->addDays(Campaigns::BOOKED_DAYS)->toIso8601String()]]
            : ['false', []];
        $state = "CASE WHEN r.status = 'skipped' THEN 'skipped' WHEN r.status = 'waiting' OR m.status IN ('queued', 'scheduled') THEN 'pending' WHEN m.status = 'read' OR ((r.opened_at IS NOT NULL OR r.clicked_at IS NOT NULL) AND m.status IN ('sent', 'simulated', 'delivered')) THEN 'read' WHEN m.status IN ('sent', 'simulated', 'delivered') THEN m.status ELSE 'failed' END";

        $rows = DB::table('marketing_campaign_recipients as r')->join('customers as c', 'c.id', '=', 'r.customer_id')->leftJoin('messages as m', 'm.id', '=', 'r.message_id')
            ->where('r.tenant_id', $tenant->id)->where('r.marketing_campaign_id', $campaign->id)
            ->when($filters['cursor'] ?? null, fn ($q, $cursor) => $q->where('r.id', '>', $cursor))
            ->when($filters['status'] ?? null, fn ($q, $status) => match ($status) {
                'clicked' => $q->whereNotNull('r.clicked_at'),
                'booked'  => $q->whereIn('m.status', Campaigns::REACHED)->whereRaw($booked[0], $booked[1]),
                'sent'    => $q->whereRaw("({$state}) IN ('sent', 'simulated', 'delivered', 'read')"),
                'unread'  => $q->whereRaw("({$state}) IN ('sent', 'simulated', 'delivered')"),
                default   => $q->whereRaw("({$state}) = ?", [$status]),
            })
            ->orderBy('r.id')->limit($limit + 1)
            ->select(['r.id', 'r.variant', 'r.channel', 'r.skip_reason', 'r.opened_at', 'r.clicked_at', 'c.id as customer_id', 'c.first_name', 'c.last_name', 'm.error', 'm.sent_at', 'm.read_at'])
            ->selectRaw("({$state}) AS state")->selectRaw("({$booked[0]}) AND m.status IN ('sent', 'simulated', 'delivered', 'read') AS booked", $booked[1])->get();
        $iso = fn ($value) => $value ? Carbon::parse($value)->toIso8601String() : null;
        $tested = (bool) $campaign->variant_b;

        return [
            'items' => $rows->take($limit)->map(fn ($r) => [
                'id'           => $r->id,
                'customer'     => ['id' => $r->customer_id, 'name' => trim($r->first_name . ' ' . $r->last_name)],
                'variant'      => $tested && $r->state !== 'skipped' ? $r->variant : null,
                'channel'      => $r->channel,
                'status'       => $r->state,
                'status_label' => ['skipped' => 'No se envió', 'pending' => 'Por enviar', 'sent' => 'Enviado', 'simulated' => 'Simulado', 'delivered' => 'Entregado', 'read' => 'Leído', 'failed' => 'Falló'][$r->state],
                'reason'       => $r->skip_reason ?: $r->error,
                'sent_at'      => $iso($r->sent_at),
                'opened_at'    => $iso($r->opened_at ?? $r->read_at),
                'clicked_at'   => $iso($r->clicked_at),
                'booked'       => (bool) $r->booked,
            ])->values()->all(),
            'next_cursor' => $rows->count() > $limit ? $rows[$limit - 1]->id : null,
        ];
    }
}
