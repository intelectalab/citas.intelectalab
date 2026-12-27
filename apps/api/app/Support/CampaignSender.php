<?php

namespace App\Support;

use App\Exceptions\WalletException;
use App\Models\Customer;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Backups\Restorer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CampaignSender
{
    public const AB_FULL = 200;

    public const AB_SHARE = 20;

    public const AB_HOURS = 4;

    public const STUCK_MINUTES = 15;

    private const NO_MODULE = 'Tu plan ya no incluye campañas.';

    public static function dispatch(Tenant $tenant, object $campaign, ?string $expected = null, bool $strict = false): void
    {
        $claimed = DB::table('marketing_campaigns')->where('id', $campaign->id)->where('status', 'scheduled')
            ->update(['status' => 'sending', 'updated_at' => now()]);

        if (!$claimed) {
            return;
        }

        $campaign = DB::table('marketing_campaigns')->where('id', $campaign->id)->first();

        if (!DB::table('marketing_campaign_recipients')->where('marketing_campaign_id', $campaign->id)->exists()) {
            try {
                $blocked = self::plan($tenant, $campaign, $expected);
            } catch (WalletException $e) {
                if ($strict) {
                    DB::table('marketing_campaigns')->where('id', $campaign->id)->update(['status' => 'scheduled', 'updated_at' => now()]);

                    throw $e;
                }

                $blocked = $e->getMessage();
            }

            if ($blocked !== null) {
                self::block($tenant, $campaign, $blocked);

                return;
            }
        }

        self::sendWaiting($tenant, $campaign);
        self::finish($tenant, $campaign->id);
    }

    private static function plan(Tenant $tenant, object $campaign, ?string $expected): ?string
    {
        $channel = $campaign->channel ?: 'email';
        $audience = Campaigns::audience($tenant, Campaigns::target($campaign), true, $channel);
        $stats = array_diff_key($audience, array_flip(['ids', 'people', 'skipped', 'channel']));
        $stats = ['audience' => $stats['total']] + $stats;
        unset($stats['total']);
        DB::table('marketing_campaigns')->where('id', $campaign->id)->update(['stats' => json_encode($stats), 'updated_at' => now()]);

        if ($tenant->status !== 'active' || Subscriptions::lockedFor($tenant)) {
            return MessageCharges::STOPPED;
        }

        if ($channel === 'whatsapp' && ($stopped = WhatsApp\Account::blocked(WhatsApp::config($tenant->id)))) {
            return $stopped;
        }

        if ($shortage = Campaigns::shortage(Campaigns::quotas($tenant, $audience, $channel))) {
            return $shortage;
        }

        $people = $audience['people'];
        uksort($people, fn ($a, $b) => strcmp(md5($campaign->id . $a), md5($campaign->id . $b)));
        $sizes = self::split(count($people), (bool) self::variant($campaign, 'b'));
        $rows = [];
        $i = 0;

        foreach ($people as $customerId => $one) {
            $rows[] = self::row($tenant, $campaign, $customerId, $one, 'waiting') + ['variant' => $i < $sizes['a'] ? 'a' : ($i < $sizes['a'] + $sizes['b'] ? 'b' : null), 'skip_reason' => null];
            $i++;
        }

        foreach ($audience['skipped'] as $customerId => [$one, $reason]) {
            $rows[] = self::row($tenant, $campaign, $customerId, $one, 'skipped') + ['variant' => null, 'skip_reason' => mb_substr($reason, 0, 255)];
        }

        $emails = count(array_filter($people, fn ($one) => $one === 'email'));

        DB::transaction(function () use ($tenant, $campaign, $expected, $rows, $emails) {
            if ($emails > 0 && MessageWallet::enabled()) {
                MessageWallet::reserve($tenant, 'email', 'marketing', $emails, ['campaign_id' => $campaign->id, 'expected_total' => $expected]);
            }

            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('marketing_campaign_recipients')->insert($chunk);
            }
        });

        return null;
    }

    public static function split(int $total, bool $test): array
    {
        if (!$test || $total < 2) {
            return ['a' => $total, 'b' => 0, 'rest' => 0];
        }

        if ($total < self::AB_FULL) {
            return ['a' => (int) ceil($total / 2), 'b' => (int) floor($total / 2), 'rest' => 0];
        }

        $each = (int) floor($total * self::AB_SHARE / 100);

        return ['a' => $each, 'b' => $each, 'rest' => $total - 2 * $each];
    }

    private static function row(Tenant $tenant, object $campaign, string $customerId, string $channel, string $status): array
    {
        return ['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'marketing_campaign_id' => $campaign->id, 'customer_id' => $customerId, 'channel' => $channel, 'status' => $status];
    }

    private static function block(Tenant $tenant, object $campaign, string $reason): void
    {
        DB::table('marketing_campaigns')->where('id', $campaign->id)->update([
            'status' => 'blocked', 'stats' => DB::raw('stats || ' . DB::getPdo()->quote(json_encode(['blocked' => $reason])) . '::jsonb'), 'updated_at' => now(),
        ]);

        foreach (Notifier::adminIds($tenant->id) as $userId) {
            Notifier::send($tenant->id, $userId, 'plan.limit', "La campaña «{$campaign->name}» no salió", $reason, '/campaigns/' . $campaign->id, 'campaign', $campaign->id, "campaign-blocked:{$campaign->id}");
        }
    }

    private static function sendWaiting(Tenant $tenant, object $campaign): void
    {
        $context = self::context($tenant, $campaign);
        $last = '00000000-0000-0000-0000-000000000000';

        do {
            $ids = DB::table('marketing_campaign_recipients')->where('marketing_campaign_id', $campaign->id)->where('status', 'waiting')->whereNotNull('variant')
                ->where('id', '>', $last)->orderBy('id')->limit(200)->pluck('id');

            foreach ($ids as $id) {
                $last = $id;
                DB::transaction(fn () => self::sendOne($tenant, $campaign, $context, $id));
            }

            DB::table('marketing_campaigns')->where('id', $campaign->id)->update(['updated_at' => now()]);
        } while ($ids->count() === 200);
    }

    private static function context(Tenant $tenant, object $campaign): array
    {
        $coupon = $campaign->coupon_id ? DB::table('coupons')->where('id', $campaign->coupon_id)->first() : null;

        return [
            'coupon' => $coupon,
            'user'   => $campaign->created_by ? User::find($campaign->created_by) : null,
            'vars'   => ['Empresa' => Messaging::companyName($tenant), 'Cupón' => $coupon->code ?? '', 'Portal' => Messaging::portalUrl()],
            'texts'  => ['a' => self::variant($campaign, 'a'), 'b' => self::variant($campaign, 'b')],
        ];
    }

    private static function sendOne(Tenant $tenant, object $campaign, array $context, string $recipientId): void
    {
        $row = DB::selectOne("SELECT * FROM marketing_campaign_recipients WHERE id = ? AND status = 'waiting' AND variant IS NOT NULL FOR UPDATE SKIP LOCKED", [$recipientId]);

        if (!$row) {
            return;
        }

        $customer = Customer::where('tenant_id', $tenant->id)->find($row->customer_id);
        $text = $context['texts'][$row->variant] ?? $context['texts']['a'];
        $message = $customer ? self::message($tenant, $campaign, $customer, $row->channel, $text, $context, $row->id) : null;

        DB::table('marketing_campaign_recipients')->where('id', $row->id)->update([
            'status'      => $message ? 'pending' : 'failed',
            'message_id'  => $message->id ?? null,
            'skip_reason' => $message ? null : ($row->channel === 'email' ? 'No se pudo preparar el correo.' : 'No se pudo preparar el WhatsApp.'),
        ]);
    }

    public static function variant(object $campaign, string $key): ?array
    {
        $a = [
            'subject'  => (string) $campaign->subject,
            'body'     => (string) $campaign->body,
            'whatsapp' => Campaigns::waConfig($campaign),
            'image'    => $campaign->image_path ?? null,
            'button'   => !empty($campaign->button_text) && !empty($campaign->button_url) ? ['text' => $campaign->button_text, 'url' => $campaign->button_url] : null,
        ];

        if ($key === 'a') {
            return $a;
        }

        $raw = $campaign->variant_b ?? null;
        $b = is_string($raw) ? json_decode($raw, true) : $raw;

        return $b ? array_merge($a, array_filter((array) $b)) : null;
    }

    public static function body(array $text, array $vars, ?object $coupon): string
    {
        $body = RichText::fill($text['body'], $vars);

        if ($coupon && !str_contains($text['body'], '[Cupón]')) {
            $body = RichText::append($body, "Usa el cupón {$coupon->code}" . ($coupon->description ? " ({$coupon->description})" : '') . ' en tu próxima visita.');
        }

        if (!$text['image'] && !$text['button']) {
            return $body;
        }

        $image = $text['image'] ? '<p><img src="' . e(self::imageUrl($text['image'])) . '" alt=""></p>' : '';
        $button = $text['button'] ? '<p><a data-button="1" href="' . e($text['button']['url']) . '">' . e($text['button']['text']) . '</a></p>' : '';

        return $image . RichText::toHtml($body) . $button;
    }

    public static function imageUrl(string $path): string
    {
        return url('/api/' . $path);
    }

    private static function message(Tenant $tenant, object $campaign, ?Customer $customer, string $channel, array $text, array $context, string $recipientId, array $test = []): ?object
    {
        $vars = $context['vars'] + ['Nombre' => $customer->first_name ?? $test['name'] ?? '', 'Apellido' => (string) ($customer->last_name ?? ''), 'Baja' => Campaigns::unsubscribeUrl($recipientId)];
        $data = [
            'kind'        => $test ? 'test' : 'campaign',
            'customer'    => $customer,
            'entity_type' => $test ? null : 'campaign',
            'entity_id'   => $test ? null : $campaign->id,
            'dedupe_key'  => $test ? null : "campaign:{$campaign->id}:{$customer->id}",
            'user'        => $context['user'],
        ];

        if ($channel === 'whatsapp') {
            $config = $text['whatsapp'];

            if (!$config) {
                return null;
            }

            $values = [];

            foreach (array_values((array) ($config['params'] ?? [])) as $i => $key) {
                $values[(string) ($i + 1)] = (string) ($vars[$key] ?? '');
            }

            $language = $config['language'] ?? 'es';

            return WhatsApp::store($tenant, $data + [
                'to'       => $test['phone'] ?? null,
                'subject'  => $campaign->name,
                'body'     => "Plantilla de WhatsApp «{$config['template']}» ({$language})" . ($values ? ': ' . implode(' · ', array_filter($values, fn ($v) => $v !== '')) : ''),
                'vars'     => $values,
                'template' => ['name' => $config['template'], 'language' => $language],
                'fallback' => false,
            ]);
        }

        $body = self::body($text, $vars, $context['coupon']);

        if (!$test) {
            $body = Campaigns::trackLinks($body, $recipientId);
            $body = RichText::append($body, "—\nSi no quieres recibir más promociones de {$vars['Empresa']}, entra aquí: " . Campaigns::unsubscribeUrl($recipientId));
            $body = Campaigns::openPixel($body, $recipientId);
        }

        return Messaging::store($tenant, $data + ['to' => $test['email'] ?? null, 'subject' => ($test ? 'Prueba: ' : '') . Messaging::render($text['subject'], $vars), 'body' => $body]);
    }

    public static function test(Tenant $tenant, object $campaign, User $user, string $variant = 'a'): array
    {
        $text = self::variant($campaign, $variant) ?? self::variant($campaign, 'a');
        $context = ['user' => $user] + self::context($tenant, $campaign);
        $withWhatsApp = in_array('whatsapp', Campaigns::channelsOf($campaign->channel), true) && $text['whatsapp'];
        $channel = $withWhatsApp && WhatsApp::connected($tenant->id) && WhatsApp::phone($user->phone) !== '' ? 'whatsapp' : 'email';

        if ($channel === 'email' && $campaign->channel === 'whatsapp') {
            return ['message' => null, 'channel' => 'whatsapp', 'why' => WhatsApp::connected($tenant->id) ? 'Agrega tu celular en Mi cuenta para recibir la prueba por WhatsApp.' : 'Tu empresa aún no conecta WhatsApp.'];
        }

        $message = self::message($tenant, $campaign, null, $channel, $text, $context, (string) Str::uuid(), ['name' => $user->first_name, 'email' => $user->email, 'phone' => $user->phone]);

        if ($message?->status === 'queued') {
            Messaging::process($tenant->id, 10);
            $message = DB::table('messages')->where('id', $message->id)->first();
        }

        return ['message' => $message, 'channel' => $channel, 'why' => null];
    }

    private static function finish(Tenant $tenant, string $campaignId): void
    {
        $left = DB::table('marketing_campaign_recipients')->where('marketing_campaign_id', $campaignId)->where('status', 'waiting')->selectRaw('count(*) AS total, count(*) FILTER (WHERE variant IS NULL) AS winner')->first();
        $campaign = DB::table('marketing_campaigns')->where('id', $campaignId)->first();
        $decide = self::variant($campaign, 'b') && !$campaign->ab_decide_at && !$campaign->ab_winner
            ? (Promotions::nextOpening($tenant) ?? now())->copy()->addHours(self::AB_HOURS) : $campaign->ab_decide_at;

        if ((int) $left->total > (int) $left->winner) {
            return;
        }

        DB::table('marketing_campaigns')->where('id', $campaignId)->where('status', 'sending')->update([
            'status'       => (int) $left->total > 0 ? 'sending' : 'sent',
            'sent_at'      => $campaign->sent_at ?? now(),
            'ab_decide_at' => $decide,
            'updated_at'   => now(),
        ]);

        if ((int) $left->total === 0) {
            MessageWallet::releaseCampaign($tenant->id, $campaignId, 'No se envió.');
        }
    }

    public static function decideWinners(): int
    {
        $due = Rls::bypass(fn () => DB::table('marketing_campaigns')->whereNotNull('ab_decide_at')->where('ab_decide_at', '<=', now()->toIso8601String())
            ->whereNotIn('tenant_id', Restorer::pausedTenants())
            ->where(fn ($q) => $q->where('status', 'sending')->orWhere(fn ($q) => $q->where('status', 'sent')->whereNull('ab_winner')))
            ->orderBy('ab_decide_at')->limit(20)->get(['id', 'tenant_id']));

        foreach ($due as $row) {
            try {
                Rls::asTenant($row->tenant_id, fn () => self::decide(Tenant::with('settings')->find($row->tenant_id), $row->id));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $due->count();
    }

    private static function decide(?Tenant $tenant, string $campaignId): void
    {
        $campaign = DB::table('marketing_campaigns')->where('id', $campaignId)->first();

        if (!$tenant || !$campaign) {
            return;
        }

        if (!$campaign->ab_winner) {
            DB::table('marketing_campaigns')->where('id', $campaignId)->whereNull('ab_winner')->update(['ab_winner' => self::comparison($campaign)['best'], 'updated_at' => now()]);
            $campaign = DB::table('marketing_campaigns')->where('id', $campaignId)->first();
        }

        if ($campaign->status !== 'sending') {
            return;
        }

        $stop = match (true) {
            !$tenant->hasModule('marketing')                                => self::NO_MODULE,
            $tenant->status !== 'active' || Subscriptions::lockedFor($tenant) => MessageCharges::STOPPED,
            default                                                         => null,
        };

        DB::table('marketing_campaign_recipients')->where('marketing_campaign_id', $campaignId)->where('status', 'waiting')->whereNull('variant')
            ->update($stop ? ['status' => 'skipped', 'skip_reason' => $stop] : ['variant' => $campaign->ab_winner]);

        self::sendWaiting($tenant, $campaign);
        self::finish($tenant, $campaignId);
    }

    public static function stopRest(Tenant $tenant, object $campaign): void
    {
        DB::table('marketing_campaign_recipients')->where('marketing_campaign_id', $campaign->id)->where('status', 'waiting')->whereNull('variant')
            ->update(['status' => 'skipped', 'skip_reason' => 'Se detuvo la campaña antes de enviarla al resto.']);
        self::finish($tenant, $campaign->id);
    }

    public static function comparison(object $campaign): array
    {
        $clicks = $campaign->channel !== 'whatsapp' && (($campaign->button_url ?? null) || preg_match('/href=["\']https?:/i', (string) $campaign->body) === 1);
        $rows = DB::table('marketing_campaign_recipients as r')->join('messages as m', 'm.id', '=', 'r.message_id')
            ->where('r.marketing_campaign_id', $campaign->id)->whereNotNull('r.variant')->whereIn('m.status', Campaigns::REACHED)
            ->groupBy('r.variant')->selectRaw("r.variant, count(*) AS sent, count(*) FILTER (WHERE CASE WHEN r.channel = 'email' AND ? THEN r.clicked_at IS NOT NULL ELSE r.opened_at IS NOT NULL OR m.status = 'read' END) AS hits", [$clicks])
            ->get()->keyBy('variant');
        $of = fn (string $key) => ['key' => $key, 'sent' => (int) ($rows[$key]->sent ?? 0), 'hits' => (int) ($rows[$key]->hits ?? 0)];
        [$a, $b] = [$of('a'), $of('b')];

        return [
            'metric'   => $clicks ? 'clicks' : 'reads',
            'variants' => [$a, $b],
            'best'     => $b['hits'] * max(1, $a['sent']) > $a['hits'] * max(1, $b['sent']) ? 'b' : 'a',
        ];
    }

    public static function rescueStuck(): int
    {
        return DB::table('marketing_campaigns')->where('status', 'sending')->whereNull('ab_decide_at')
            ->where('updated_at', '<', now()->subMinutes(self::STUCK_MINUTES)->toIso8601String())->update(['status' => 'scheduled']);
    }
}
