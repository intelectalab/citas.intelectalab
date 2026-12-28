<?php

namespace App\Support;

use App\Enums\AppointmentStatus;
use App\Models\Tenant;
use App\Support\Backups\Restorer;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class Campaigns
{
    public const VOLUME_WARNING = 400;

    public const BOOKED_DAYS = 7;

    public const GROUPS = [
        'all'            => ['label' => 'Todos los clientes', 'hint' => 'Todos los clientes registrados.'],
        'new'            => ['label' => 'Clientes nuevos', 'hint' => 'Vinieron una sola vez, en los últimos 45 días.'],
        'frequent'       => ['label' => 'Clientes frecuentes', 'hint' => 'Vinieron [visitas] veces o más en los últimos 90 días.'],
        'vip'            => ['label' => 'Clientes VIP', 'hint' => 'Pagaron [monto] o más en los últimos 12 meses, o tienen la etiqueta VIP.'],
        'at_risk'        => ['label' => 'En riesgo de no volver', 'hint' => 'No vienen hace [riesgo] días o más y no tienen una cita próxima.'],
        'inactive'       => ['label' => 'Inactivos', 'hint' => 'No vienen hace [inactivo] días o más y no tienen una cita próxima.'],
        'no_visits'      => ['label' => 'Registrados sin visitas', 'hint' => 'Están registrados pero aún no se atienden.'],
        'birthday_month' => ['label' => 'Cumpleaños del mes', 'hint' => 'Cumplen años este mes.'],
        'service'        => ['label' => 'Que se hicieron un servicio', 'hint' => 'Se atendieron alguna vez con el servicio que elijas.'],
        'branch'         => ['label' => 'Que se atendieron en una sede', 'hint' => 'Se atendieron alguna vez en la sede que elijas.'],
        'tag'            => ['label' => 'Con una etiqueta', 'hint' => 'Tienen la etiqueta que elijas.'],
    ];

    public const STATUS_LABELS = [
        'draft'     => 'Borrador',
        'scheduled' => 'Programada',
        'sending'   => 'Enviando',
        'sent'      => 'Enviada',
        'cancelled' => 'Cancelada',
        'blocked'   => 'No salió',
    ];

    public const CHANNELS = [
        'email'    => 'Correo',
        'whatsapp' => 'WhatsApp',
        'both'     => 'WhatsApp y, si no tiene, correo',
    ];

    public const WA_VARIABLES = [
        'Nombre'   => 'Nombre del cliente',
        'Apellido' => 'Apellido del cliente',
        'Empresa'  => 'Tu empresa',
        'Cupón'    => 'Código del cupón',
        'Portal'   => 'Dirección del portal',
        'Baja'     => 'Enlace para dejar de recibir promociones',
    ];

    public const WA_MAX_PARAMS = 10;

    public const EMAIL_REASONS = [
        'no_email'   => 'No tiene un correo registrado.',
        'no_consent' => 'No aceptó recibir promociones por correo.',
    ];

    public const WA_REASONS = [
        'not_connected' => 'Tu empresa aún no conecta WhatsApp.',
        'no_phone'      => 'No tiene un celular registrado.',
        'unsubscribed'  => 'Pidió no recibir más promociones.',
        'no_consent'    => 'No aceptó recibir promociones por WhatsApp.',
    ];

    public const EXCLUDED = [
        'no_consent' => 'Sin permiso para recibir promociones',
        'no_contact' => 'Sin correo o celular',
        'recent'     => 'Recibió otra promoción hace poco',
        'has_next'   => 'Ya tiene una cita',
    ];

    private const EXCLUDED_TEXT = [
        'recent'   => 'Recibió otra promoción en los últimos días.',
        'has_next' => 'Ya tiene una próxima cita.',
    ];

    public const RECENT_DAYS = 7;

    public static function target(object $campaign): array
    {
        $json = fn ($value) => is_string($value) ? (array) json_decode($value, true) : (array) $value;

        return $json($campaign->segment) + [
            'conditions' => $json($campaign->conditions ?? []),
            'exclusions' => $json($campaign->exclusions ?? []),
            'unread_of'  => $campaign->resent_from ?? null,
        ];
    }

    public static function channelsOf(?string $channel): array
    {
        return match ($channel) {
            'whatsapp' => ['whatsapp'],
            'both'     => ['whatsapp', 'email'],
            default    => ['email'],
        };
    }

    public static function quotaKind(string $channel): string
    {
        return $channel === 'whatsapp' ? 'whatsapp' : 'campaign_email';
    }

    public static function quotas(Tenant $tenant, array $audience, string $channel): array
    {
        $result = [];

        foreach (self::channelsOf($channel) as $one) {
            $result[$one] = MessageQuota::state($tenant, self::quotaKind($one), (int) ($audience['channels'][$one]['eligible'] ?? 0));
        }

        return $result;
    }

    public static function shortage(array $quotas): ?string
    {
        foreach ($quotas as $state) {
            if (!$state['enough']) {
                return MessageQuota::shortage($state);
            }
        }

        return null;
    }

    public const VARIABLES = [
        'Nombre'  => 'Nombre del cliente',
        'Empresa' => 'Tu empresa',
        'Cupón'   => 'Código del cupón',
        'Portal'  => 'Dirección del portal',
    ];

    public static function rules(Tenant $tenant): array
    {
        $inactive = (int) AppointmentFlow::rule($tenant, 'crm.inactive_days');

        return [
            'inactive_days'   => $inactive,
            'at_risk_days'    => (int) ceil($inactive * 0.66),
            'frequent_visits' => (int) AppointmentFlow::rule($tenant, 'crm.frequent_visits'),
            'vip_spend'       => (float) AppointmentFlow::rule($tenant, 'crm.vip_spend'),
        ];
    }

    public static function groups(Tenant $tenant): array
    {
        $rules = self::rules($tenant);
        $replace = [
            '[visitas]'  => $rules['frequent_visits'],
            '[monto]'    => Currency::format($rules['vip_spend'], Currency::of($tenant)),
            '[riesgo]'   => $rules['at_risk_days'],
            '[inactivo]' => $rules['inactive_days'],
        ];

        return collect(self::GROUPS)->map(fn ($group, $key) => [
            'key'   => $key,
            'label' => self::words($tenant, $group['label']),
            'hint'  => self::words($tenant, strtr($group['hint'], $replace)),
            'needs' => in_array($key, ['service', 'branch', 'tag'], true) ? $key : null,
        ])->values()->all();
    }

    public static function words(Tenant $tenant, string $text): string
    {
        $words = $tenant->vocabulary();
        $clients = $words['clients'] ?? 'Clientes';
        $female = ($words['client_gender'] ?? null) === 'f';

        if ($clients === 'Clientes' && !$female) {
            return $text;
        }

        return strtr($text, ['Clientes' => $clients, 'clientes' => mb_strtolower($clients)] + ($female ? ['Todos los' => 'Todas las', 'nuevos' => 'nuevas', 'Inactivos' => 'Inactivas', 'Registrados' => 'Registradas', 'registrados' => 'registradas'] : []));
    }

    public static function label(Tenant $tenant, array $segment): string
    {
        $group = self::words($tenant, self::GROUPS[$segment['group'] ?? 'all']['label'] ?? 'Todos los clientes');

        $label = match ($segment['group'] ?? null) {
            'service' => $group . ': ' . (DB::table('services')->where('tenant_id', $tenant->id)->where('id', $segment['service_id'] ?? null)->value('name') ?? '—'),
            'branch'  => $group . ': ' . (DB::table('branches')->where('tenant_id', $tenant->id)->where('id', $segment['branch_id'] ?? null)->value('name') ?? '—'),
            'tag'     => $group . ': ' . (DB::table('customer_tags')->where('tenant_id', $tenant->id)->where('id', $segment['tag_id'] ?? null)->value('name') ?? '—'),
            default   => $group,
        };

        return empty($segment['only_branch']) ? $label : $label . ' · de ' . (DB::table('branches')->where('id', $segment['only_branch'])->value('name') ?? 'su sede');
    }

    public static function customers(Tenant $tenant, array $segment): Builder
    {
        $rules = self::rules($tenant);
        $now = now();
        $group = $segment['group'] ?? 'all';

        $visits = DB::table('appointments')
            ->where('tenant_id', $tenant->id)
            ->where('status', AppointmentStatus::Completed)
            ->when($segment['only_ids'] ?? null, fn ($q, $ids) => $q->whereIn('customer_id', $ids))
            ->groupBy('customer_id')
            ->selectRaw('customer_id, count(*) AS visits, max(starts_at) AS last_visit, count(*) FILTER (WHERE starts_at >= ?) AS recent', [$now->copy()->subDays(90)->toIso8601String()]);

        $spend = DB::table('sales')
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', ['paid', 'partial', 'partially_refunded'])
            ->whereRaw('coalesce(paid_at, created_at) >= ?', [$now->copy()->subMonths(12)->toIso8601String()])
            ->whereNotNull('customer_id')
            ->when($segment['only_ids'] ?? null, fn ($q, $ids) => $q->whereIn('customer_id', $ids))
            ->groupBy('customer_id')
            ->selectRaw('customer_id, sum(paid) AS spent');

        $query = DB::table('customers as c')
            ->where('c.tenant_id', $tenant->id)
            ->when($segment['only_ids'] ?? null, fn ($q, $ids) => $q->whereIn('c.id', $ids))
            ->whereNull('c.deleted_at')
            ->leftJoinSub($visits, 'v', 'v.customer_id', '=', 'c.id')
            ->leftJoinSub($spend, 's', 's.customer_id', '=', 'c.id');

        $upcoming = fn ($q) => $q->select(DB::raw(1))->from('appointments as a')
            ->whereColumn('a.customer_id', 'c.id')
            ->whereIn('a.status', [AppointmentStatus::Pending, AppointmentStatus::Confirmed])
            ->where('a.starts_at', '>', $now->toIso8601String());

        match ($group) {
            'new'            => $query->where('v.visits', 1)->where('v.last_visit', '>=', $now->copy()->subDays(45)->toIso8601String()),
            'frequent'       => $query->where('v.recent', '>=', max(1, $rules['frequent_visits'])),
            'vip'            => $query->where(fn ($q) => $q->where('s.spent', '>=', max(0.01, $rules['vip_spend']))
                ->orWhereExists(fn ($t) => $t->select(DB::raw(1))->from('customer_tag_assignments as ta')
                    ->join('customer_tags as tg', 'tg.id', '=', 'ta.customer_tag_id')
                    ->whereColumn('ta.customer_id', 'c.id')
                    ->whereRaw("lower(trim(tg.name)) = 'vip'"))),
            'at_risk'        => $query->where('v.last_visit', '<=', $now->copy()->subDays($rules['at_risk_days'])->toIso8601String())
                ->where('v.last_visit', '>', $now->copy()->subDays($rules['inactive_days'])->toIso8601String())
                ->whereNotExists($upcoming),
            'inactive'       => $query->where('v.last_visit', '<=', $now->copy()->subDays($rules['inactive_days'])->toIso8601String())->whereNotExists($upcoming),
            'no_visits'      => $query->whereNull('v.visits'),
            'birthday_month' => $query->whereRaw('extract(month from c.birth_date) = ?', [(int) now($tenant->zone())->month]),
            'service'        => $query->whereExists(fn ($q) => $q->select(DB::raw(1))->from('appointments as a')->whereColumn('a.customer_id', 'c.id')
                ->where('a.status', AppointmentStatus::Completed)->where('a.service_id', $segment['service_id'] ?? null)),
            'branch'         => $query->whereExists(fn ($q) => $q->select(DB::raw(1))->from('appointments as a')->whereColumn('a.customer_id', 'c.id')
                ->where('a.status', AppointmentStatus::Completed)->where('a.branch_id', $segment['branch_id'] ?? null)),
            'tag'            => $query->whereExists(fn ($q) => $q->select(DB::raw(1))->from('customer_tag_assignments as t')->whereColumn('t.customer_id', 'c.id')->where('t.customer_tag_id', $segment['tag_id'] ?? null)),
            default          => $query,
        };

        if (!empty($segment['conditions'])) {
            CustomerConditions::apply($query, $segment['conditions']);
        }

        if (!empty($segment['unread_of'])) {
            $query->whereExists(fn ($q) => $q->select(DB::raw(1))->from('marketing_campaign_recipients as ur')->join('messages as um', 'um.id', '=', 'ur.message_id')
                ->whereColumn('ur.customer_id', 'c.id')->where('ur.marketing_campaign_id', $segment['unread_of'])
                ->whereIn('um.status', ['sent', 'simulated', 'delivered'])->whereNull('ur.opened_at')->whereNull('ur.clicked_at'));
        }

        if (!empty($segment['only_branch'])) {
            $query->whereExists(fn ($q) => $q->select(DB::raw(1))->from('appointments as b')->whereColumn('b.customer_id', 'c.id')
                ->where('b.branch_id', $segment['only_branch'])->where('b.status', '!=', AppointmentStatus::Cancelled)
                ->where('b.starts_at', '>=', $now->copy()->subMonths(12)->toIso8601String()));
        }

        return $query;
    }

    public static function audience(Tenant $tenant, array $segment, bool $withList = false, string $channel = 'email'): array
    {
        $channels = self::channelsOf($channel);
        $withWhatsApp = in_array('whatsapp', $channels, true);

        $query = self::customers($tenant, $segment)
            ->leftJoin('customer_consents as cc', fn ($j) => $j->on('cc.customer_id', '=', 'c.id')->where('cc.channel', '=', 'email'));

        if ($withWhatsApp) {
            $query->leftJoin('customer_consents as cw', fn ($j) => $j->on('cw.customer_id', '=', 'c.id')->where('cw.channel', '=', Promotions::CONSENTS['whatsapp']))
                ->leftJoin('customer_consents as cv', fn ($j) => $j->on('cv.customer_id', '=', 'c.id')->where('cv.channel', '=', 'whatsapp'));
        }

        $exclusions = $segment['exclusions'] ?? [];
        $recentDays = (int) ($exclusions['recent_days'] ?? 0);

        if ($recentDays > 0) {
            $query->selectSub(DB::table('messages as pm')->selectRaw('count(*)')->whereColumn('pm.customer_id', 'c.id')
                ->where(fn ($q) => $q->whereIn('pm.kind', Promotions::KINDS)->orWhereIn('pm.entity_type', Promotions::ENTITIES))
                ->whereNotIn('pm.status', ['cancelled', 'not_sent', 'failed'])
                ->when($segment['unread_of'] ?? null, fn ($q, $id) => $q->whereRaw('pm.entity_id IS DISTINCT FROM ?', [$id]))
                ->whereRaw('coalesce(pm.sent_at, pm.created_at) >= ?', [now()->subDays($recentDays)->toIso8601String()]), 'recent_promos');
        }

        if (!empty($exclusions['has_next'])) {
            $query->selectSub(DB::table('appointments as na')->selectRaw('count(*)')->whereColumn('na.customer_id', 'c.id')
                ->whereIn('na.status', [AppointmentStatus::Pending, AppointmentStatus::Confirmed])->where('na.starts_at', '>', now()->toIso8601String()), 'next_appointments');
        }

        $rows = $query->addSelect(array_merge(['c.id', 'c.email', 'c.phone', 'cc.granted', 'cc.source'], $withWhatsApp ? ['cw.granted as wa_granted', 'cw.source as wa_source', 'cv.granted as wa_notices', 'cv.revoked_at as wa_revoked_at'] : []))->get();

        $connected = $withWhatsApp && WhatsApp::connected($tenant->id);
        $counts = [];
        $ids = [];
        $people = [];
        $skipped = [];
        $excluded = array_fill_keys(array_keys(self::EXCLUDED), 0);

        foreach ($channels as $one) {
            $keys = array_merge(['eligible'], array_keys($one === 'email' ? self::EMAIL_REASONS : self::WA_REASONS), $exclusions ? array_keys(self::EXCLUDED_TEXT) : []);
            $counts[$one] = array_fill_keys($keys, 0);
            $ids[$one] = array_fill_keys($keys, []);
        }

        foreach ($rows as $row) {
            $held = match (true) {
                ($row->recent_promos ?? 0) > 0     => 'recent',
                ($row->next_appointments ?? 0) > 0 => 'has_next',
                default                            => null,
            };
            $reasons = [];
            $permitted = false;

            foreach ($channels as $one) {
                $reason = $one === 'email' ? self::emailReason($row) : self::whatsappReason($row, $connected);
                $permitted = $permitted || ($one === 'email' ? (bool) $row->granted : self::whatsappReason($row, true, true) === 'eligible');
                $reason = $reason === 'eligible' && $held ? $held : $reason;
                $counts[$one][$reason]++;
                $ids[$one][$reason][] = $row->id;
                $reasons[$one] = $reason;

                if ($reason === 'eligible') {
                    $people[$row->id] = $one;

                    break;
                }

                if ($reason === $held) {
                    break;
                }
            }

            if (isset($people[$row->id])) {
                continue;
            }

            $one = array_key_first($reasons);
            $excluded[$held && in_array($held, $reasons, true) ? $held : ($permitted ? 'no_contact' : 'no_consent')]++;
            $reason = $held && in_array($held, $reasons, true) ? $held : $reasons[$one];
            $skipped[$row->id] = [$one, self::EXCLUDED_TEXT[$reason] ?? ($one === 'email' ? self::EMAIL_REASONS : self::WA_REASONS)[$reason]];
        }

        $result = [
            'total'      => $rows->count(),
            'eligible'   => count($people),
            'no_consent' => $counts['email']['no_consent'] ?? 0,
            'no_email'   => $counts['email']['no_email'] ?? 0,
            'channel'    => count($channels) === 2 ? 'both' : $channels[0],
            'channels'   => $counts,
            'excluded'   => $excluded,
        ];

        return $withList ? $result + ['ids' => $ids, 'people' => $people, 'skipped' => $skipped] : $result;
    }

    private static function emailReason(object $row): string
    {
        return match (true) {
            !$row->email || !filter_var(trim($row->email), FILTER_VALIDATE_EMAIL) => 'no_email',
            !$row->granted                                                        => 'no_consent',
            default                                                               => 'eligible',
        };
    }

    private static function whatsappReason(object $row, bool $connected, bool $onlyPermission = false): string
    {
        return match (true) {
            !$connected                                                 => 'not_connected',
            !$onlyPermission && WhatsApp::phone($row->phone) === ''     => 'no_phone',
            $row->wa_notices === false && $row->wa_revoked_at !== null  => 'unsubscribed',
            (bool) $row->wa_granted                                     => 'eligible',
            in_array($row->wa_source, Promotions::WITHDRAWN, true), $row->granted === false && $row->source === 'unsubscribe' => 'unsubscribed',
            default                                                     => 'no_consent',
        };
    }

    public static function waConfig(object $campaign): ?array
    {
        $raw = $campaign->whatsapp ?? null;
        $value = is_string($raw) ? json_decode($raw, true) : (array) $raw;

        return !empty($value['template']) ? $value : null;
    }

    public static function dispatch(Tenant $tenant, object $campaign, ?string $expected = null, bool $strict = false): void
    {
        CampaignSender::dispatch($tenant, $campaign, $expected, $strict);
    }

    public static function decideWinners(): int
    {
        return CampaignSender::decideWinners();
    }

    public static function dispatchDue(?string $tenantId = null): int
    {
        if ($tenantId && !Cache::add(TenantKeys::for($tenantId, 'campaigns-due'), 1, 30)) {
            return 0;
        }

        CampaignSender::rescueStuck();

        $due = DB::table('marketing_campaigns')
            ->when($tenantId, fn ($q, $id) => $q->where('tenant_id', $id))
            ->whereNotIn('tenant_id', Restorer::pausedTenants())
            ->where('status', 'scheduled')
            ->where('scheduled_at', '<=', now()->toIso8601String())
            ->orderBy('scheduled_at')
            ->limit(10)
            ->get();

        foreach ($due as $campaign) {
            try {
                $tenant = Tenant::find($campaign->tenant_id);

                if ($tenant && $tenant->hasModule('marketing')) {
                    Rls::asTenant($tenant->id, fn () => self::dispatch($tenant, $campaign));
                }
            } catch (\Throwable $e) {
                report($e);
                DB::table('marketing_campaigns')->where('id', $campaign->id)->where('status', 'sending')->update(['status' => 'scheduled', 'updated_at' => now()]);
            }
        }

        return $due->count();
    }

    public static function unsubscribeUrl(string $recipientId): string
    {
        return rtrim((string) config('app.frontend_url'), '/') . '/promociones/baja/' . $recipientId;
    }

    public static function clickUrl(string $recipientId, string $target): string
    {
        return url(\Illuminate\Support\Facades\URL::signedRoute('promotions.click', ['recipient' => $recipientId, 'to' => $target], null, false));
    }

    public static function trackLinks(string $html, string $recipientId): string
    {
        return (string) preg_replace_callback('/(<a\b[^>]*?\bhref=)(["\'])(https?:\/\/[^"\']+)\2/i', function (array $m) use ($recipientId) {
            $target = html_entity_decode($m[3], ENT_QUOTES | ENT_HTML5);

            return $m[1] . $m[2] . htmlspecialchars(self::clickUrl($recipientId, $target), ENT_QUOTES) . $m[2];
        }, $html);
    }

    public static function registerClick(string $recipientId): void
    {
        \App\Support\PlatformGrowth\Sender::opened($recipientId);
        DB::table('marketing_campaign_recipients')->where('id', $recipientId)->update(array_merge([
            'clicks'     => DB::raw('clicks + 1'),
            'clicked_at' => DB::raw('coalesce(clicked_at, now())'),
        ], ['opened_at' => DB::raw('coalesce(opened_at, now())')]));
        DB::table('automation_logs')->where('id', $recipientId)->whereNull('opened_at')->update(['opened_at' => now()]);
    }

    public static function openUrl(string $recipientId): string
    {
        return url(\Illuminate\Support\Facades\URL::signedRoute('promotions.open', ['recipient' => $recipientId], null, false));
    }

    public static function openPixel(string $html, string $recipientId): string
    {
        return $html . '<img src="' . htmlspecialchars(self::openUrl($recipientId), ENT_QUOTES) . '" width="1" height="1" alt="" style="display:block;width:1px;height:1px;border:0;">';
    }

    public static function registerOpen(string $recipientId): void
    {
        \App\Support\PlatformGrowth\Sender::opened($recipientId);
        DB::table('marketing_campaign_recipients')->where('id', $recipientId)->whereNull('opened_at')->update(['opened_at' => now()]);
        DB::table('automation_logs')->where('id', $recipientId)->whereNull('opened_at')->update(['opened_at' => now()]);
    }

    public static function resumesAt(Tenant $tenant, object $campaign): ?Carbon
    {
        $next = DB::table('marketing_campaign_recipients as r')
            ->join('messages as m', 'm.id', '=', 'r.message_id')
            ->where('r.marketing_campaign_id', $campaign->id)
            ->whereIn('m.status', ['queued', 'scheduled'])
            ->selectRaw("count(*) AS total, min(CASE WHEN m.status = 'scheduled' THEN m.scheduled_at ELSE now() END) AS at")
            ->first();

        if (!(int) $next->total) {
            return null;
        }

        $at = Carbon::parse($next->at)->max(now());
        $opening = Promotions::nextOpening($tenant, $at);

        return $opening ?? ($at->isFuture() ? $at : null);
    }

    public static function results(object $campaign): array
    {
        $query = DB::table('marketing_campaign_recipients as r')
            ->leftJoin('messages as m', 'm.id', '=', 'r.message_id')
            ->where('r.marketing_campaign_id', $campaign->id)
            ->selectRaw("count(*) FILTER (WHERE m.status IN ('sent', 'simulated', 'delivered', 'read')) AS sent")
            ->selectRaw("count(*) FILTER (WHERE m.status IN ('queued', 'scheduled') OR r.status = 'waiting') AS pending")
            ->selectRaw("count(*) FILTER (WHERE m.status IN ('failed', 'not_sent') OR r.status = 'failed') AS failed")
            ->selectRaw("count(*) FILTER (WHERE r.status = 'skipped') AS skipped")
            ->selectRaw("count(*) FILTER (WHERE m.status = 'simulated') AS simulated")
            ->selectRaw("count(*) FILTER (WHERE m.status IN ('delivered', 'read')) AS delivered")
            ->selectRaw("count(*) FILTER (WHERE m.status = 'read') AS read")
            ->selectRaw("count(*) FILTER (WHERE m.status IN ('delivered', 'read') OR (m.channel = 'email' AND m.status IN ('sent', 'simulated') AND NOT EXISTS (SELECT 1 FROM email_suppressions es WHERE es.tenant_id = r.tenant_id AND lower(es.email) = lower(m.to_address) AND es.reason = 'bounce' AND es.updated_at >= m.created_at))) AS reached")
            ->selectRaw("count(*) FILTER (WHERE m.status = 'read' OR r.opened_at IS NOT NULL OR r.clicked_at IS NOT NULL) AS opened")
            ->selectRaw('count(*) FILTER (WHERE r.clicked_at IS NOT NULL) AS clicked');

        $rows = $query->addSelect('r.channel')->groupBy('r.channel')->get()->keyBy('channel');
        $sum = fn (string $key) => (int) $rows->sum(fn ($row) => (int) $row->{$key});
        $channels = $rows->map(fn ($row) => [
            'sent'      => (int) $row->sent,
            'pending'   => (int) $row->pending,
            'failed'    => (int) $row->failed,
            'skipped'   => (int) $row->skipped,
            'simulated' => (int) $row->simulated,
            'delivered' => (int) $row->delivered,
            'read'      => (int) $row->read,
            'reached'   => (int) $row->reached,
            'opened'    => (int) $row->opened,
            'clicked'   => (int) $row->clicked,
        ])->all();

        $booked = ['customers' => 0, 'appointments' => 0];

        if ($campaign->sent_at) {
            $from = Carbon::parse($campaign->sent_at);
            $booked = (array) DB::table('appointments as a')
                ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('marketing_campaign_recipients as r')
                    ->join('messages as m', 'm.id', '=', 'r.message_id')
                    ->whereColumn('r.customer_id', 'a.customer_id')
                    ->where('r.marketing_campaign_id', $campaign->id)
                    ->whereIn('m.status', self::REACHED))
                ->where('a.created_at', '>=', $from->toIso8601String())
                ->where('a.created_at', '<', $from->copy()->addDays(self::BOOKED_DAYS)->toIso8601String())
                ->where('a.created_at', '<=', now()->toIso8601String())
                ->selectRaw('count(DISTINCT a.customer_id) AS customers, count(*) AS appointments')
                ->first();
        }

        $revenue = 0.0;
        $buyers = 0;

        if ($campaign->sent_at) {
            $from = Carbon::parse($campaign->sent_at);
            $paid = DB::table('sales as s')
                ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('marketing_campaign_recipients as r')
                    ->join('messages as m', 'm.id', '=', 'r.message_id')
                    ->whereColumn('r.customer_id', 's.customer_id')
                    ->where('r.marketing_campaign_id', $campaign->id)
                    ->whereIn('m.status', self::REACHED))
                ->where('s.tenant_id', $campaign->tenant_id)
                ->whereIn('s.status', ['paid', 'partial', 'partially_refunded'])
                ->whereRaw('coalesce(s.paid_at, s.created_at) >= ?', [$from->toIso8601String()])
                ->whereRaw('coalesce(s.paid_at, s.created_at) < ?', [$from->copy()->addDays(self::BOOKED_DAYS)->toIso8601String()])
                ->selectRaw('coalesce(sum(s.paid), 0) AS total, count(DISTINCT s.customer_id) AS buyers')
                ->first();
            $revenue = (float) $paid->total;
            $buyers = (int) $paid->buyers;
        }

        return [
            'delivered'  => $sum('delivered'),
            'read'       => $sum('read'),
            'reached'    => $sum('reached'),
            'opened'     => $sum('opened'),
            'clicked'    => $sum('clicked'),
            'revenue'    => round($revenue, 2),
            'buyers'     => $buyers,
            'sent'       => $sum('sent'),
            'pending'    => $sum('pending'),
            'failed'     => $sum('failed'),
            'skipped'    => $sum('skipped'),
            'simulated'  => $sum('simulated'),
            'by_channel' => $channels,
            'booked'     => ['customers' => (int) $booked['customers'], 'appointments' => (int) $booked['appointments']],
        ];
    }

    public const REACHED = ['sent', 'simulated', 'delivered', 'read'];
}
