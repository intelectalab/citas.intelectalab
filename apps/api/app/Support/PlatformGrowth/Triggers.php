<?php

namespace App\Support\PlatformGrowth;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class Triggers
{
    public const ALL = [
        'trial_started'    => ['label' => 'Cuando un negocio empieza su prueba', 'about' => 'tenant', 'purpose' => 'notice', 'area' => 'sell', 'ends_on' => 'paid', 'stops' => ['paid', 'came_back', 'created_service', 'replied']],
        'no_services'      => ['label' => 'Cuando lleva 3 días de prueba y no creó servicios', 'about' => 'tenant', 'purpose' => 'notice', 'area' => 'sell', 'ends_on' => 'paid', 'stops' => ['created_service', 'paid', 'replied']],
        'trial_ending'     => ['label' => 'Cuando faltan 3 días para que termine la prueba', 'about' => 'tenant', 'purpose' => 'notice', 'area' => 'sell', 'ends_on' => 'paid', 'stops' => ['paid', 'replied']],
        'lead_unanswered'  => ['label' => 'Cuando un interesado lleva 2 horas sin respuesta', 'about' => 'lead', 'purpose' => 'notice', 'area' => 'sell', 'stops' => ['answered']],
        'demo_scheduled'   => ['label' => 'Cuando se fija la fecha de una demostración', 'about' => 'lead', 'purpose' => 'notice', 'area' => 'sell', 'stops' => ['replied']],
        'payment_failed'   => ['label' => 'Cuando un cobro del plan lleva 1 hora fallido', 'about' => 'tenant', 'purpose' => 'notice', 'area' => 'collect', 'ends_on' => 'paid', 'stops' => ['paid', 'replied']],
        'low_wallet'       => ['label' => 'Cuando a un negocio le queda poco saldo', 'about' => 'tenant', 'purpose' => 'notice', 'area' => 'collect', 'stops' => ['topped_up', 'replied']],
        'whatsapp_no_card' => ['label' => 'Cuando su WhatsApp no tiene tarjeta en Meta', 'about' => 'tenant', 'purpose' => 'notice', 'area' => 'collect', 'stops' => ['card_added', 'replied']],
        'idle'             => ['label' => 'Cuando un negocio no entra hace 7 días', 'about' => 'tenant', 'purpose' => 'promo', 'area' => 'keep', 'stops' => ['came_back', 'replied']],
    ];

    public const AREAS = ['sell' => 'Vender', 'collect' => 'Cobrar', 'keep' => 'Conservar'];

    private const LIMIT = 500;

    public static function facts(object $rule, ?string $only = null, bool $known = false): array
    {
        $since = Carbon::parse($rule->enabled_at);
        $tenants = fn ($query) => $query->join('tenants as t', 't.id', '=', 's.tenant_id')->where('t.status', 'active')->where('t.is_demo', false)->whereNull('t.deleted_at')->when($only, fn ($q, $id) => $q->where('t.id', $id));
        $latest = fn () => $tenants(DB::table('subscriptions as s'))->whereRaw('s.id = (SELECT x.id FROM subscriptions x WHERE x.tenant_id = s.tenant_id ORDER BY x.starts_at DESC, x.id DESC LIMIT 1)');
        $at = fn (string $sql, array $bindings = []) => fn ($q) => $q->whereRaw("{$sql} >= ?", [...$bindings, $since->toIso8601String()])->whereRaw("{$sql} <= ?", [...$bindings, now()->addDays($known ? 1 : 0)->toIso8601String()]);

        $rows = match ($rule->trigger_event) {
            'trial_started' => $latest()->where('s.status', 'trialing')->where($at('s.created_at'))->selectRaw("s.tenant_id AS id, 'trial:' || s.id AS key, s.created_at AS at"),
            'no_services'   => $latest()->where('s.status', 'trialing')->where('s.trial_ends_at', '>', now()->toIso8601String())->where($at("s.starts_at + interval '3 days'"))
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('services as v')->whereColumn('v.tenant_id', 's.tenant_id'))->selectRaw("s.tenant_id AS id, 'no-services:' || s.id AS key, s.starts_at + interval '3 days' AS at"),
            'trial_ending'  => $latest()->where('s.status', 'trialing')->where('s.trial_ends_at', '>', now()->toIso8601String())->where($at("s.trial_ends_at - interval '3 days'"))
                ->selectRaw("s.tenant_id AS id, 'trial-ending:' || s.id || ':' || (s.trial_ends_at AT TIME ZONE 'UTC')::date AS key, s.trial_ends_at - interval '3 days' AS at"),
            'payment_failed' => $latest()->whereNotNull('s.last_charge_failed_at')->where('s.status', '<>', 'canceled')
                ->where($known ? fn ($q) => $q->where('s.last_charge_failed_at', '>=', $since->toIso8601String()) : $at("s.last_charge_failed_at + interval '1 hour'"))
                ->selectRaw("s.tenant_id AS id, 'payment-failed:' || s.id || ':' || coalesce((coalesce(s.ends_at, s.trial_ends_at) AT TIME ZONE 'UTC')::date::text, '-') AS key, s.last_charge_failed_at AS at"),
            'idle'          => $latest()->whereIn('s.status', ['trialing', 'active'])
                ->joinSub(DB::table('users')->whereNotNull('tenant_id')->groupBy('tenant_id')->selectRaw('tenant_id, max(last_login_at) AS seen'), 'u', 'u.tenant_id', '=', 's.tenant_id')
                ->where($at("u.seen + interval '7 days'"))->selectRaw("s.tenant_id AS id, 'idle:' || floor(extract(epoch FROM u.seen)) AS key, u.seen + interval '7 days' AS at"),
            'low_wallet'    => $tenants(DB::table('message_wallets as s'))->where('s.paused', false)->whereRaw('s.balance - s.reserved < s.low_alert_at')->where($at('s.updated_at'))
                ->selectRaw("s.tenant_id AS id, 'wallet:' || coalesce((SELECT max(m.seq) FROM message_wallet_moves m WHERE m.tenant_id = s.tenant_id AND m.amount > 0), 0) AS key, s.updated_at AS at"),
            'whatsapp_no_card' => $tenants(DB::table('tenant_integrations as s'))->where('s.kind', 'whatsapp')->where('s.settings->payment_state', 'missing')->where($at('s.updated_at'))
                ->selectRaw("s.tenant_id AS id, 'no-card:' || s.id AS key, s.updated_at AS at"),
            'demo_scheduled' => DB::table('web_leads as l')->whereIn('l.stage', ['new', 'contacted', 'demo'])->whereNull('l.tenant_id')->where('l.demo_at', '>', now()->toIso8601String())
                ->joinSub(DB::table('web_leads as x')->selectRaw('x.id, greatest(x.updated_at, x.stage_since) AS moved'), 'x', 'x.id', '=', 'l.id')->where('x.moved', '>=', $since->copy()->startOfSecond()->toIso8601String())
                ->selectRaw("l.id, 'demo:' || floor(extract(epoch FROM l.demo_at)) AS key, x.moved AS at"),
            'lead_unanswered' => self::unanswered()->where($at("l.created_at + interval '2 hours'"))->selectRaw("l.id, 'unanswered:' || l.id AS key, l.created_at + interval '2 hours' AS at"),
            default         => null,
        };

        return $rows ? $rows->orderByRaw('3')->limit(self::LIMIT)->get()->map(fn ($row) => (object) ['type' => self::ALL[$rule->trigger_event]['about'], 'id' => $row->id, 'key' => $row->key, 'at' => $row->at])->all() : [];
    }

    private static function unanswered(): \Illuminate\Database\Query\Builder
    {
        return DB::table('web_leads as l')->where('l.stage', 'new')->whereNull('l.tenant_id')->where('l.source', '<>', 'signup')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('web_lead_events as e')->whereColumn('e.lead_id', 'l.id')->whereNotNull('e.user_id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('platform_conversations as c')->join('platform_messages as m', 'm.conversation_id', '=', 'c.id')->whereColumn('c.lead_id', 'l.id')->where('m.direction', 'out')->whereNotNull('m.sent_by'));
    }

    public static function unansweredLead(string $leadId): bool
    {
        return self::unanswered()->where('l.id', $leadId)->exists();
    }
}
