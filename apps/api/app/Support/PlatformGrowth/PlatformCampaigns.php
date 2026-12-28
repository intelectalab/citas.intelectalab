<?php

namespace App\Support\PlatformGrowth;

use App\Models\User;
use App\Support\CampaignInsights;
use App\Support\CampaignSender;
use App\Support\MessageRates;
use App\Support\PlatformInbox\Conversations;
use App\Support\PlatformInbox\Outbox;
use App\Support\PlatformInbox\Settings;
use App\Support\PlatformMail;
use App\Support\PlatformWhatsApp;
use App\Support\Promotions;
use App\Support\RichText;
use App\Support\WhatsApp;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PlatformCampaigns
{
    public const GOALS = [
        'close_trials' => ['label' => 'Cerrar pruebas por terminar', 'hint' => 'Negocios a los que les quedan 7 días o menos de prueba.', 'group' => 'trial', 'conditions' => [['field' => 'trial_left', 'op' => 'lte', 'value' => 7]]],
        'reengage'     => ['label' => 'Volver a contactar interesados', 'hint' => 'Interesados que llegaron hace 14 días o más y siguen abiertos.', 'group' => 'leads', 'conditions' => [['field' => 'age_days', 'op' => 'gte', 'value' => 14]]],
        'news'         => ['label' => 'Anunciar una novedad', 'hint' => 'Cuéntales a los negocios activos lo nuevo del sistema.', 'group' => 'active', 'conditions' => []],
        'idle'         => ['label' => 'Recuperar a quien no entra', 'hint' => 'Negocios que no entran hace 7 días o más.', 'group' => 'idle', 'conditions' => []],
        'custom'       => ['label' => 'Empezar de cero', 'hint' => 'Elige tú a quién y qué escribir.', 'group' => 'active', 'conditions' => []],
    ];

    public const STATUSES = ['draft' => 'Borrador', 'scheduled' => 'Programada', 'sending' => 'Saliendo', 'sent' => 'Enviada', 'cancelled' => 'Cancelada', 'blocked' => 'No salió'];

    public const RESULT_DAYS = 7;

    public const CHANNELS = ['email' => 'Correo', 'whatsapp' => 'WhatsApp'];

    public static function find(string $id): object
    {
        $row = Str::isUuid($id) ? DB::table('platform_campaigns')->where('id', $id)->first() : null;
        abort_unless($row !== null, 404, 'Esa campaña ya no existe.');

        return $row;
    }

    public static function options(): array
    {
        return [
            'goals'       => collect(self::GOALS)->map(fn ($goal, $key) => ['key' => $key] + $goal + ['count' => Audience::people($goal['group'], $goal['conditions'])->count()])->values()->all(),
            'groups'      => collect(Audience::GROUPS)->map(fn ($group, $key) => ['key' => $key] + $group)->values()->all(),
            'fields'      => Audience::fields(),
            'variables'   => ['lead' => Texts::list('lead'), 'tenant' => Texts::list('tenant')],
            'templates'   => self::templates(),
            'channels'    => ['email' => Texts::mailReady(), 'whatsapp' => PlatformWhatsApp::enabled()],
            'recent_days' => Audience::RECENT_DAYS,
            'hours'       => Promotions::hours(),
            'limits'      => ['conditions' => Audience::MAX_CONDITIONS, 'params' => Texts::MAX_PARAMS, 'ab_full' => CampaignSender::AB_FULL, 'ab_share' => CampaignSender::AB_SHARE, 'ab_hours' => CampaignSender::AB_HOURS],
            'sending'     => Settings::sending(),
        ];
    }

    public static function templates(): array
    {
        return collect(PlatformWhatsApp::catalog())->where('status', 'APPROVED')
            ->map(fn ($t) => ['name' => $t['name'], 'language' => $t['language'], 'body' => $t['body'] ?? '', 'params' => (int) ($t['params'] ?? 0), 'category' => strtoupper((string) ($t['category'] ?? ''))])->values()->all();
    }

    public static function audience(string $group, array $conditions, string $channel, int $recentDays): array
    {
        $people = Audience::people($group, $conditions);

        return self::measure($people, $channel, $recentDays);
    }

    private static function measure(\Illuminate\Support\Collection $people, string $channel, int $recentDays): array
    {
        $split = Audience::split($people, $channel, $recentDays);
        $count = count($split['eligible']);

        return [
            'total'    => $people->count(),
            'eligible' => $count,
            'excluded' => count($split['skipped']),
            'reasons'  => collect($split['skipped'])->countBy(fn ($one) => $one[1])->map(fn ($total, $reason) => ['reason' => $reason, 'total' => $total])->values()->all(),
            'sample'   => $count ? ['name' => $split['eligible'][0]->name, 'business' => $split['eligible'][0]->business] : null,
            'cost'     => self::quote($channel, $count),
        ];
    }

    private static function quote(string $channel, int $count): array
    {
        $rate = MessageRates::current($channel, 'marketing');
        $unit = (string) ($rate->cost ?? '0');

        return ['known' => $rate !== null, 'unit' => $unit, 'total' => bcmul($unit, (string) $count, 4), 'currency' => MessageRates::CURRENCY];
    }

    private static function peopleOf(object $campaign): \Illuminate\Support\Collection
    {
        $segment = json_decode($campaign->segment, true) ?: [];
        $people = Audience::people($segment['group'] ?? '', json_decode($campaign->conditions, true) ?: []);

        if (!$campaign->resent_from) {
            return $people;
        }

        $unread = DB::table('platform_messages')->where('campaign_id', $campaign->resent_from)->whereIn('status', ['sent', 'simulated', 'delivered'])->pluck('to_address')->flip();
        $about = Audience::GROUPS[$segment['group'] ?? '']['about'] ?? 'tenant';
        $rows = DB::table('platform_messages')->where('campaign_id', $campaign->resent_from)->whereIn('status', ['sent', 'simulated', 'delivered'])->pluck($about === 'lead' ? 'lead_id' : 'tenant_ref')->filter()->unique();

        return $rows->map(fn ($id) => Audience::subject($about, $id))->filter()->filter(fn ($one) => isset($unread[$one->email]) || isset($unread[$one->phone]))->values();
    }

    public static function estimate(object $campaign): array
    {
        return self::measure(self::peopleOf($campaign), $campaign->channel, $campaign->resent_from ? 1 : self::recentDays($campaign));
    }

    private static function recentDays(object $campaign): int
    {
        return (int) ((json_decode($campaign->exclusions, true) ?: [])['recent_days'] ?? Audience::RECENT_DAYS[0]);
    }

    public static function save(?object $current, array $data, User $user): object
    {
        if ($current && !in_array($current->status, ['draft', 'scheduled'], true)) {
            throw ValidationException::withMessages(['status' => 'Esta campaña ya salió o se canceló: duplícala para usarla otra vez.']);
        }

        $group = $data['group'];
        $about = Audience::GROUPS[$group]['about'];
        $allowed = Texts::variables($about);
        $b = is_array($data['variant_b'] ?? null) ? $data['variant_b'] : null;
        $variant = $b ? array_filter([
            'subject'  => trim((string) ($b['subject'] ?? '')),
            'body'     => RichText::normalize((string) ($b['body'] ?? '')),
            'whatsapp' => Texts::template($b['whatsapp'] ?? null, 'variant_b', $allowed),
        ]) : null;
        $values = [
            'name'       => trim($data['name']),
            'goal'       => $data['goal'] ?? 'custom',
            'channel'    => $data['channel'],
            'segment'    => json_encode(['group' => $group]),
            'conditions' => json_encode(Audience::conditions($data['conditions'] ?? [], $about)),
            'exclusions' => json_encode(['recent_days' => (int) ($data['recent_days'] ?? Audience::RECENT_DAYS[0])]),
            'subject'    => trim((string) ($data['subject'] ?? '')) ?: null,
            'body'       => RichText::normalize((string) ($data['body'] ?? '')) ?: null,
            'whatsapp'   => ($template = Texts::template($data['whatsapp'] ?? null, 'whatsapp', $allowed)) ? json_encode($template) : null,
            'variant_b'  => $variant ? json_encode($variant) : null,
            'status'     => 'draft',
            'scheduled_at' => null,
            'updated_at' => now(),
        ];

        if ($current) {
            DB::table('platform_campaigns')->where('id', $current->id)->whereIn('status', ['draft', 'scheduled'])->update($values);

            return self::find($current->id);
        }

        $id = (string) Str::orderedUuid();
        DB::table('platform_campaigns')->insert($values + ['id' => $id, 'created_by' => $user->id, 'created_at' => now()]);

        return self::find($id);
    }

    public static function variant(object $campaign, string $key): ?array
    {
        $a = ['subject' => (string) $campaign->subject, 'body' => (string) $campaign->body, 'template' => json_decode((string) $campaign->whatsapp, true) ?: null];

        if ($key === 'a') {
            return $a;
        }

        $b = json_decode((string) $campaign->variant_b, true) ?: null;

        return $b ? ['subject' => ($b['subject'] ?? '') ?: $a['subject'], 'body' => ($b['body'] ?? '') ?: $a['body'], 'template' => ($b['whatsapp'] ?? null) ?: $a['template']] : null;
    }

    public static function problem(object $campaign): ?string
    {
        if ($why = Texts::channelProblem($campaign->channel)) {
            return Str::ucfirst($why);
        }

        foreach (array_filter([self::variant($campaign, 'a'), self::variant($campaign, 'b')]) as $text) {
            $why = $campaign->channel === 'whatsapp' ? Texts::templateProblem($text['template'], true) : (Texts::written($text['subject'], $text['body']) ? null : 'escribe el asunto y el mensaje del correo.');

            if ($why) {
                return Str::ucfirst($why);
            }
        }

        return null;
    }

    public static function launch(object $campaign, ?Carbon $at, ?string $expected): object
    {
        if (!Settings::sending()) {
            throw ValidationException::withMessages(['status' => 'Los envíos de la plataforma están apagados. Enciéndelos en Campañas antes de enviar.']);
        }

        if ($why = self::problem($campaign)) {
            throw ValidationException::withMessages(['message' => $why]);
        }

        $estimate = self::estimate($campaign);

        if ($estimate['eligible'] === 0) {
            throw ValidationException::withMessages(['group' => 'Nadie de este grupo puede recibirla. Cambia el grupo o las condiciones.']);
        }

        if ($expected !== null && bccomp($expected, $estimate['cost']['total'], 4) !== 0) {
            throw new HttpResponseException(response()->json(['message' => 'El costo cambió mientras revisabas. No se envió nada: mira el costo nuevo y confirma otra vez.', 'code' => 'QUOTE_CHANGED', 'estimate' => $estimate], 409));
        }

        if ($at && $at->lt(now()->subMinute())) {
            throw ValidationException::withMessages(['scheduled_at' => 'Esa hora ya pasó: elige otra.']);
        }

        DB::table('platform_campaigns')->where('id', $campaign->id)->where('status', 'draft')->update([
            'status' => 'scheduled', 'scheduled_at' => ($at ?? now())->toIso8601String(), 'estimate' => json_encode($estimate), 'updated_at' => now(),
        ]);

        if (!$at) {
            self::dispatch($campaign->id);
        }

        return self::find($campaign->id);
    }

    public static function runDue(): int
    {
        if (!Settings::sending()) {
            return 0;
        }

        $done = 0;

        foreach (DB::table('platform_campaigns')->where('status', 'scheduled')->where('scheduled_at', '<=', now()->toIso8601String())->orderBy('scheduled_at')->limit(20)->pluck('id') as $id) {
            try {
                $done += self::dispatch($id) ? 1 : 0;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        foreach (DB::table('platform_campaigns')->whereNotNull('ab_decide_at')->where('ab_decide_at', '<=', now()->toIso8601String())->whereNull('ab_winner')->whereIn('status', ['sending', 'sent'])->limit(20)->pluck('id') as $id) {
            try {
                self::decide($id);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        self::finish();

        return $done;
    }

    public static function dispatch(string $id): bool
    {
        return DB::transaction(function () use ($id) {
            $campaign = DB::selectOne("SELECT * FROM platform_campaigns WHERE id = ? AND status = 'scheduled' FOR UPDATE SKIP LOCKED", [$id]);

            if (!$campaign) {
                return false;
            }

            if ($why = self::problem($campaign)) {
                DB::table('platform_campaigns')->where('id', $id)->update(['status' => 'blocked', 'stats' => json_encode(['blocked' => $why]), 'updated_at' => now()]);

                return false;
            }

            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 13))', ['platform-promos']);
            $split = Audience::split(self::peopleOf($campaign), $campaign->channel, $campaign->resent_from ? 1 : self::recentDays($campaign));
            $people = $split['eligible'];
            usort($people, fn ($a, $b) => strcmp(md5($campaign->id . $a->key), md5($campaign->id . $b->key)));
            $sizes = CampaignSender::split(count($people), (bool) self::variant($campaign, 'b'));
            $start = Sender::opening() ?? now();

            foreach ($people as $i => $one) {
                self::write($campaign, $one, $i < $sizes['a'] ? 'a' : ($i < $sizes['a'] + $sizes['b'] ? 'b' : null), $start);
            }

            foreach ($split['skipped'] as [$one, $why]) {
                Sender::skip($campaign->channel, $campaign->channel === 'whatsapp' ? $one->phone : $one->email, $why, $one, ['campaign_id' => $campaign->id, 'category' => 'marketing', 'dedupe_key' => "campaign:{$campaign->id}:{$one->key}"]);
            }

            DB::table('platform_campaigns')->where('id', $id)->update([
                'status' => 'sending', 'sent_at' => $start, 'updated_at' => now(), 'ab_decide_at' => $sizes['b'] > 0 ? $start->copy()->addHours(CampaignSender::AB_HOURS) : null,
            ]);

            return true;
        });
    }

    private static function write(object $campaign, object $person, ?string $variant, Carbon $at): void
    {
        $id = (string) Str::orderedUuid();
        $text = self::variant($campaign, $variant ?? 'a') ?? self::variant($campaign, 'a');
        $composed = $variant ? Texts::compose($id, $campaign->channel, $text, $person, true) : ['subject' => null, 'template' => null, 'template_data' => null, 'body' => ''];
        Sender::queue($id, $campaign->channel, $campaign->channel === 'whatsapp' ? $person->phone : $person->email, $composed, $person, [
            'campaign_id' => $campaign->id, 'category' => 'marketing', 'variant' => $variant, 'dedupe_key' => "campaign:{$campaign->id}:{$person->key}",
        ] + ($variant ? [] : ['scheduled_at' => null]), $at);
    }

    private static function decide(string $id): void
    {
        DB::transaction(function () use ($id) {
            $campaign = DB::selectOne("SELECT * FROM platform_campaigns WHERE id = ? AND ab_winner IS NULL FOR UPDATE SKIP LOCKED", [$id]);

            if (!$campaign || DB::table('platform_messages')->where('campaign_id', $id)->where('status', 'queued')->whereNotNull('variant')->exists()) {
                return;
            }

            $winner = self::comparison($id)['best'];
            $text = self::variant($campaign, $winner);
            DB::table('platform_campaigns')->where('id', $id)->update(['ab_winner' => $winner, 'updated_at' => now()]);

            foreach (DB::table('platform_messages')->where('campaign_id', $id)->where('status', 'queued')->whereNull('variant')->get() as $row) {
                $person = Audience::subject($row->tenant_ref ? 'tenant' : 'lead', $row->tenant_ref ?: (string) $row->lead_id);
                DB::table('platform_messages')->where('id', $row->id)->update($person
                    ? Texts::compose($row->id, $campaign->channel, $text, $person, true) + ['variant' => $winner, 'scheduled_at' => Sender::opening() ?? now()]
                    : ['status' => 'not_sent', 'error' => 'Ya no está en la lista.']);
            }
        });
    }

    public static function comparison(string $campaignId): array
    {
        $rows = DB::table('platform_messages')->where('campaign_id', $campaignId)->whereNotNull('variant')->whereIn('status', Sender::REACHED)->groupBy('variant')
            ->selectRaw("variant, count(*) AS sent, count(*) FILTER (WHERE status = 'read') AS hits")->get()->keyBy('variant');
        $of = fn (string $key) => ['key' => $key, 'sent' => (int) ($rows[$key]->sent ?? 0), 'read' => (int) ($rows[$key]->hits ?? 0)];
        [$a, $b] = [$of('a'), $of('b')];

        return ['variants' => [$a, $b], 'best' => $b['read'] * max(1, $a['sent']) > $a['read'] * max(1, $b['sent']) ? 'b' : 'a'];
    }

    private static function finish(): void
    {
        DB::table('platform_campaigns')->where('status', 'sending')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('platform_messages as m')->whereColumn('m.campaign_id', 'platform_campaigns.id')->where('m.status', 'queued'))
            ->update(['status' => 'sent', 'updated_at' => now()]);
    }

    public static function cancel(object $campaign): object
    {
        if (!in_array($campaign->status, ['scheduled', 'sending'], true)) {
            throw ValidationException::withMessages(['status' => 'Esta campaña ya no se puede detener.']);
        }

        DB::transaction(function () use ($campaign) {
            DB::table('platform_messages')->where('campaign_id', $campaign->id)->where('status', 'queued')->where('attempts', 0)->update(['status' => 'not_sent', 'error' => 'Se detuvo la campaña.', 'scheduled_at' => null]);
            $sent = DB::table('platform_messages')->where('campaign_id', $campaign->id)->whereIn('status', Sender::REACHED)->exists();
            DB::table('platform_campaigns')->where('id', $campaign->id)->update(['status' => $sent ? 'sent' : 'cancelled', 'ab_decide_at' => null, 'updated_at' => now()]);
        });

        return self::find($campaign->id);
    }

    public static function duplicate(object $campaign, User $user): object
    {
        $id = (string) Str::orderedUuid();
        $copy = array_intersect_key((array) $campaign, array_flip(['goal', 'channel', 'segment', 'conditions', 'exclusions', 'subject', 'body', 'whatsapp', 'variant_b']));
        DB::table('platform_campaigns')->insert($copy + ['id' => $id, 'name' => mb_substr("Copia de {$campaign->name}", 0, 150), 'status' => 'draft', 'created_by' => $user->id, 'created_at' => now(), 'updated_at' => now()]);

        return self::find($id);
    }

    public static function resendState(object $campaign): array
    {
        $no = fn (string $why, int $unread = 0) => ['can' => false, 'unread' => $unread, 'reason' => $why];

        if ($campaign->status !== 'sent' || !$campaign->sent_at || $campaign->resent_from) {
            return $no($campaign->resent_from ? 'Esta campaña ya es un reenvío.' : 'Podrás reenviarla cuando termine de salir.');
        }

        $unread = DB::table('platform_messages')->where('campaign_id', $campaign->id)->whereIn('status', ['sent', 'simulated', 'delivered'])->count();
        $from = Carbon::parse($campaign->sent_at)->addHours(CampaignInsights::RESEND_HOURS);

        return match (true) {
            DB::table('platform_campaigns')->where('resent_from', $campaign->id)->whereNotIn('status', ['cancelled', 'blocked'])->exists() => $no('Ya se reenvió una vez a quienes no la leyeron.', $unread),
            $from->isFuture() => $no('Podrás reenviarla 2 días después de enviarla.', $unread),
            $unread === 0     => $no('Todas las personas la leyeron.'),
            default           => ['can' => true, 'unread' => $unread, 'reason' => null],
        };
    }

    public static function resend(object $campaign, User $user): object
    {
        $state = self::resendState($campaign);

        if (!$state['can']) {
            throw ValidationException::withMessages(['status' => $state['reason']]);
        }

        $id = (string) Str::orderedUuid();
        $copy = array_intersect_key((array) $campaign, array_flip(['goal', 'channel', 'segment', 'conditions', 'exclusions']));
        $text = self::variant($campaign, $campaign->ab_winner ?: 'a');
        $saved = DB::table('platform_campaigns')->insertOrIgnore($copy + [
            'id' => $id, 'name' => mb_substr("Reenvío de {$campaign->name}", 0, 150), 'status' => 'draft', 'resent_from' => $campaign->id, 'created_by' => $user->id, 'created_at' => now(), 'updated_at' => now(),
            'subject' => $text['subject'] ?: null, 'body' => $text['body'] ?: null, 'whatsapp' => $text['template'] ? json_encode($text['template']) : null,
        ]);

        if (!$saved) {
            throw ValidationException::withMessages(['status' => 'Ya se reenvió una vez a quienes no la leyeron.']);
        }

        try {
            return self::launch(self::find($id), null, null);
        } catch (ValidationException $e) {
            DB::table('platform_campaigns')->where('id', $id)->where('status', 'draft')->delete();

            throw $e;
        }
    }

    public static function results(string $campaignId): array
    {
        $row = DB::table('platform_messages as m')->where('m.campaign_id', $campaignId)->selectRaw(
            "count(*) FILTER (WHERE m.status IN ('sent', 'simulated', 'delivered', 'read')) AS sent, count(*) FILTER (WHERE m.status = 'read') AS read,
            count(*) FILTER (WHERE m.status = 'failed') AS failed, count(*) FILTER (WHERE m.status = 'not_sent') AS skipped, count(*) FILTER (WHERE m.status = 'queued') AS pending,
            coalesce(sum(m.unit_cost), 0) AS cost,
            count(*) FILTER (WHERE m.status IN ('sent', 'simulated', 'delivered', 'read') AND " . self::REPLIED . ") AS replied,
            count(DISTINCT coalesce(m.tenant_ref, l.tenant_id)) FILTER (WHERE m.status IN ('sent', 'simulated', 'delivered', 'read') AND " . self::BOUGHT . ') AS sales',
        )->leftJoin('web_leads as l', 'l.id', '=', 'm.lead_id')->first();

        return array_map('intval', array_diff_key((array) $row, ['cost' => 1])) + ['cost' => (string) $row->cost];
    }

    private const REPLIED = "EXISTS (SELECT 1 FROM platform_conversations c JOIN platform_messages i ON i.conversation_id = c.id AND i.direction = 'in'
        WHERE (c.lead_id = m.lead_id OR c.tenant_ref = m.tenant_ref OR (m.channel = 'whatsapp' AND c.phone = m.to_address)) AND i.created_at > m.sent_at AND i.created_at < m.sent_at + interval '7 days')";

    private const BOUGHT = "EXISTS (SELECT 1 FROM plan_payments p WHERE p.tenant_id = coalesce(m.tenant_ref, l.tenant_id) AND p.status = 'paid' AND coalesce(p.intent, '') <> 'topup'
        AND coalesce(p.paid_at, p.created_at) > m.sent_at AND coalesce(p.paid_at, p.created_at) < m.sent_at + interval '7 days')
        AND NOT EXISTS (SELECT 1 FROM plan_payments q WHERE q.tenant_id = coalesce(m.tenant_ref, l.tenant_id) AND q.status = 'paid' AND coalesce(q.intent, '') <> 'topup' AND coalesce(q.paid_at, q.created_at) <= m.sent_at)";

    public static function month(): array
    {
        $since = now(Audience::zone())->startOfMonth()->utc()->toIso8601String();
        $ids = DB::table('platform_messages')->whereNotNull('campaign_id')->where('created_at', '>=', $since)->distinct()->pluck('campaign_id');
        $total = ['sent' => 0, 'read' => 0, 'replied' => 0, 'sales' => 0, 'cost' => '0'];

        foreach ($ids as $id) {
            $one = self::results($id);
            $total['cost'] = bcadd($total['cost'], $one['cost'], 6);

            foreach (['sent', 'read', 'replied', 'sales'] as $key) {
                $total[$key] += $one[$key];
            }
        }

        return $total + ['currency' => MessageRates::CURRENCY];
    }

    public static function present(object $row, bool $full = false): array
    {
        $segment = json_decode($row->segment, true) ?: [];
        $conditions = json_decode($row->conditions, true) ?: [];
        $results = in_array($row->status, ['sending', 'sent'], true) ? self::results($row->id) : null;
        $base = [
            'id' => $row->id, 'name' => $row->name, 'goal' => $row->goal, 'channel' => $row->channel, 'channel_label' => self::CHANNELS[$row->channel], 'group' => $segment['group'] ?? 'active',
            'group_label' => Audience::GROUPS[$segment['group'] ?? '']['label'] ?? '—', 'conditions' => $conditions, 'recent_days' => self::recentDays($row), 'status' => $row->status, 'status_label' => self::STATUSES[$row->status],
            'scheduled_at' => Conversations::iso($row->scheduled_at), 'sent_at' => Conversations::iso($row->sent_at), 'created_at' => Conversations::iso($row->created_at), 'results' => $results,
            'blocked' => (json_decode($row->stats, true) ?: [])['blocked'] ?? null, 'editable' => in_array($row->status, ['draft', 'scheduled'], true) && !$row->resent_from, 'resent_from' => $row->resent_from,
        ];

        return !$full ? $base : $base + [
            'subject' => (string) $row->subject, 'body' => (string) $row->body, 'whatsapp' => json_decode((string) $row->whatsapp, true) ?: null, 'variant_b' => json_decode((string) $row->variant_b, true) ?: null,
            'ab_winner' => $row->ab_winner, 'ab_decide_at' => Conversations::iso($row->ab_decide_at), 'comparison' => $row->variant_b && $results ? self::comparison($row->id)['variants'] : null, 'resend' => self::resendState($row),
        ];
    }

    public static function recipients(object $campaign, ?string $status, ?string $cursor): array
    {
        $size = 50;
        $rows = DB::table('platform_messages as m')->leftJoin('web_leads as l', 'l.id', '=', 'm.lead_id')->leftJoin('tenants as t', 't.id', '=', 'm.tenant_ref')->where('m.campaign_id', $campaign->id)
            ->when($status === 'sent', fn ($q) => $q->whereIn('m.status', Sender::REACHED))->when($status === 'unread', fn ($q) => $q->whereIn('m.status', ['sent', 'simulated', 'delivered']))
            ->when($status && !in_array($status, ['sent', 'unread'], true), fn ($q) => $q->where('m.status', $status))
            ->when($cursor && Str::isUuid($cursor), fn ($q) => $q->where('m.id', '>', $cursor))->orderBy('m.id')->limit($size + 1)
            ->get(['m.id', 'm.status', 'm.variant', 'm.error', 'm.sent_at', 'm.to_address', 'l.name as lead', 't.name as tenant']);
        $page = $rows->take($size);

        return [
            'items'       => $page->map(fn ($r) => ['id' => $r->id, 'name' => $r->tenant ?: ($r->lead ?: 'Sin nombre'), 'address' => $r->to_address, 'variant' => $campaign->variant_b ? $r->variant : null, 'status' => $r->status, 'status_label' => Conversations::MESSAGE_STATUSES[$r->status] ?? $r->status, 'reason' => $r->error, 'sent_at' => Conversations::iso($r->sent_at)])->values()->all(),
            'next_cursor' => $rows->count() > $size ? $page->last()->id : null,
        ];
    }

    public static function test(object $campaign, string $variant, User $user): string
    {
        $text = self::variant($campaign, $variant) ?? self::variant($campaign, 'a');

        if ($why = self::problem($campaign)) {
            throw ValidationException::withMessages(['message' => $why]);
        }

        $composed = Texts::compose((string) Str::uuid(), $campaign->channel, $text, null, false);

        if ($campaign->channel === 'whatsapp') {
            if (WhatsApp::phone($user->phone) === '') {
                throw ValidationException::withMessages(['message' => 'Agrega tu celular en Mi cuenta para recibir la prueba por WhatsApp.']);
            }

            $data = json_decode($composed['template_data'], true);
            $sent = PlatformWhatsApp::direct((string) $user->phone, null, $composed['template'], $data['params'], $data['language']);
            abort_unless($sent['ok'], 422, (string) $sent['message']);

            return 'Te enviamos la prueba a tu WhatsApp.';
        }

        abort_unless(PlatformMail::trySend((string) $user->email, 'Prueba: ' . $composed['subject'], $composed['body']), 422, 'La prueba no salió: revisa el correo de la plataforma.');

        return 'Te enviamos la prueba a tu correo.';
    }
}
