<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\WalletException;
use App\Http\Controllers\Concerns\ResolvesTenant;
use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Support\Access;
use App\Support\AppointmentFlow;
use App\Support\Audit;
use App\Support\BlogPosts;
use App\Support\CampaignInsights;
use App\Support\Campaigns;
use App\Support\CampaignSender;
use App\Support\Coupons;
use App\Support\Currency;
use App\Support\CustomerConditions;
use App\Support\Messaging;
use App\Support\MessageQuota;
use App\Support\MessageWallet;
use App\Support\Person;
use App\Support\Promotions;
use App\Support\WhatsApp;
use App\Support\WhatsAppBrake;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CampaignController extends Controller
{
    use ResolvesTenant;

    private const LOCAL_FORMAT = 'Y-m-d\TH:i';

    private function tenant(Request $request): Tenant
    {
        return $this->currentTenant($request, 'settings');
    }

    private function emailState(Tenant $tenant): array
    {
        $config = Messaging::emailConfig($tenant->id);

        return match (true) {
            !$config || !Messaging::emailReady($tenant->id) => ['state' => 'none', 'label' => 'Tu empresa aún no configura su correo: las campañas no se pueden enviar.'],
            $config['provider'] === 'simulated' => ['state' => 'simulated', 'label' => 'Tu correo está en "Probar sin enviar": las campañas se arman pero no salen.'],
            $config['provider'] === 'platform' => ['state' => 'ok', 'label' => 'Las campañas salen por el correo de la plataforma (' . $config['from_address'] . ') a nombre de tu empresa.'],
            default => ['state' => 'ok', 'label' => 'Las campañas salen desde ' . ($config['from_address'] ?? 'el correo de tu empresa') . '.'],
        };
    }

    private function whatsappState(Tenant $tenant): array
    {
        $config = WhatsApp::config($tenant->id);

        return match (true) {
            !WhatsApp::connected($tenant->id) => ['state' => 'none', 'label' => 'Tu empresa aún no conecta WhatsApp (Configuración → Mensajes → WhatsApp y asistente): las campañas por WhatsApp no se pueden enviar.'],
            WhatsApp::simulated($config) => ['state' => 'simulated', 'label' => 'WhatsApp está en "Probar sin enviar": las campañas por WhatsApp se arman pero no salen.'],
            default => ['state' => 'ok', 'label' => 'Las campañas por WhatsApp salen con una plantilla aprobada por Meta.'],
        };
    }

    private function quotaStates(Tenant $tenant): array
    {
        return [
            'email'    => MessageQuota::state($tenant, 'campaign_email'),
            'whatsapp' => MessageQuota::state($tenant, 'whatsapp'),
        ];
    }

    private function iso($value): ?string
    {
        return $value ? Carbon::parse($value)->toIso8601String() : null;
    }

    private function branchScope(Tenant $tenant, $user): ?array
    {
        $limit = Access::branchLimit($user);

        if (!$limit) {
            return null;
        }

        return [
            'branch_id'   => $limit,
            'branch_name' => DB::table('branches')->where('id', $limit)->value('name'),
            'can_choose'  => AppointmentFlow::rule($tenant, 'campaigns.manager_scope') === 'choose',
        ];
    }

    private function segment(Tenant $tenant, array $validated, $user): array
    {
        $scope = $this->branchScope($tenant, $user);
        $only = $scope && (!$scope['can_choose'] || ($validated['only_branch'] ?? true)) ? $scope['branch_id'] : null;

        return array_filter([
            'group'       => $validated['group'],
            'service_id'  => $validated['group'] === 'service' ? $validated['service_id'] : null,
            'branch_id'   => $validated['group'] === 'branch' ? $validated['branch_id'] : null,
            'tag_id'      => $validated['group'] === 'tag' ? ($validated['tag_id'] ?? null) : null,
            'only_branch' => $only,
        ]);
    }

    private function segmentRules(Tenant $tenant): array
    {
        return [
            'group'      => ['required', Rule::in(array_keys(Campaigns::GROUPS))],
            'service_id' => ['required_if:group,service', 'nullable', 'uuid', Rule::exists('services', 'id')->where('tenant_id', $tenant->id)],
            'branch_id'  => ['required_if:group,branch', 'nullable', 'uuid', Rule::exists('branches', 'id')->where('tenant_id', $tenant->id)],
            'only_branch' => 'nullable|boolean',
            'tag_id'      => ['required_if:group,tag', 'nullable', 'uuid', Rule::exists('customer_tags', 'id')->where('tenant_id', $tenant->id)],
            'conditions'             => 'nullable|array|max:' . CustomerConditions::MAX,
            'exclusions'             => 'nullable|array',
            'exclusions.recent_days' => 'nullable|integer|min:0|max:90',
            'exclusions.has_next'    => 'nullable|boolean',
        ];
    }

    private function filters(Tenant $tenant, array $validated): array
    {
        return [
            'conditions' => CustomerConditions::clean($tenant, $validated['conditions'] ?? []),
            'exclusions' => array_filter([
                'recent_days' => (int) ($validated['exclusions']['recent_days'] ?? 0),
                'has_next'    => (bool) ($validated['exclusions']['has_next'] ?? false),
            ]),
        ];
    }

    private function own(Request $request): void
    {
        abort_if(Audit::impersonatorId($request) !== null, 403, 'Desde soporte no se envían campañas.');
    }

    private const SEGMENT_MESSAGES = [
        'group.required'         => 'Elige a qué grupo de clientes va la campaña.',
        'service_id.required_if' => 'Elige el servicio.',
        'branch_id.required_if'  => 'Elige la sede.',
        'tag_id.required_if'     => 'Elige la etiqueta.',
        'conditions.max'         => 'Puedes poner hasta ' . CustomerConditions::MAX . ' condiciones.',
    ];

    private function present(Tenant $tenant, object $campaign, bool $withResults = true): array
    {
        $stats = is_string($campaign->stats) ? json_decode($campaign->stats, true) : (array) $campaign->stats;
        $segment = is_string($campaign->segment) ? json_decode($campaign->segment, true) : (array) $campaign->segment;
        $coupon = $campaign->coupon_id ? DB::table('coupons')->where('id', $campaign->coupon_id)->first(['id', 'code', 'description']) : null;
        $target = Campaigns::target($campaign);
        $results = $withResults && in_array($campaign->status, ['sending', 'sent'], true) ? $this->results($tenant, $campaign) : null;
        $pending = (int) ($results['pending'] ?? 0);
        $resumes = $pending > 0 ? Campaigns::resumesAt($tenant, $campaign) : null;
        $state = $campaign->status === 'sent' && $pending > 0 ? 'sending' : $campaign->status;

        return [
            'id'           => $campaign->id,
            'name'         => $campaign->name,
            'status'       => $campaign->status,
            'status_label' => $resumes ? 'Por salir' : (Campaigns::STATUS_LABELS[$state] ?? $state),
            'resumes_at'   => $resumes?->toIso8601String(),
            'segment'      => $segment,
            'channel'      => $campaign->channel ?: 'email',
            'channel_label' => Campaigns::CHANNELS[$campaign->channel] ?? 'Correo',
            'whatsapp'     => Campaigns::waConfig($campaign),
            'blocked'      => $stats['blocked'] ?? null,
            'audience'     => $campaign->audience_label ?: Campaigns::label($tenant, $segment),
            'subject'      => (string) $campaign->subject,
            'body'         => (string) $campaign->body,
            'coupon'       => $coupon ? ['id' => $coupon->id, 'code' => $coupon->code, 'description' => $coupon->description] : null,
            'scheduled_at' => $this->iso($campaign->scheduled_at),
            'sent_at'      => $this->iso($campaign->sent_at),
            'created_at'   => $this->iso($campaign->created_at),
            'by'           => ($author = $campaign->created_by ? DB::table('users')->where('id', $campaign->created_by)->first() : null) ? Person::name($author) : null,
            'stats'        => $stats,
            'results'      => $results,
            'editable'     => in_array($campaign->status, ['scheduled', 'draft'], true) && !$campaign->resent_from,
            'goal'         => $campaign->goal,
            'conditions'   => $target['conditions'],
            'exclusions'   => ['recent_days' => (int) ($target['exclusions']['recent_days'] ?? 0), 'has_next' => (bool) ($target['exclusions']['has_next'] ?? false)],
            'image'        => $campaign->image_path ? ['path' => $campaign->image_path, 'url' => CampaignSender::imageUrl($campaign->image_path)] : null,
            'button'       => $campaign->button_text && $campaign->button_url ? ['text' => $campaign->button_text, 'url' => $campaign->button_url] : null,
            'variant_b'    => $campaign->variant_b ? (json_decode($campaign->variant_b, true) ?: (object) []) : null,
            'ab'           => $this->ab($campaign),
            'resent_from'  => $campaign->resent_from,
        ];
    }

    private function results(Tenant $tenant, object $campaign): array
    {
        $results = Campaigns::results($campaign);
        $cost = CampaignInsights::cost($tenant, $campaign, $results);

        return $results + ['unsubscribed' => CampaignInsights::unsubscribed($campaign), 'cost' => $cost, 'breakeven_appointments' => CampaignInsights::breakeven($tenant, $cost)];
    }

    private function ab(object $campaign): ?array
    {
        if (!$campaign->variant_b || !in_array($campaign->status, ['sending', 'sent'], true)) {
            return null;
        }

        $comparison = CampaignSender::comparison($campaign);

        return [
            'metric'    => $comparison['metric'],
            'variants'  => $comparison['variants'],
            'winner'    => $campaign->ab_winner,
            'decide_at' => $campaign->ab_winner ? null : $this->iso($campaign->ab_decide_at),
            'waiting'   => DB::table('marketing_campaign_recipients')->where('marketing_campaign_id', $campaign->id)->where('status', 'waiting')->whereNull('variant')->count(),
        ];
    }

    public function index(Request $request)
    {
        $tenant = $this->tenant($request);
        Campaigns::dispatchDue($tenant->id);

        $campaigns = DB::table('marketing_campaigns')->where('tenant_id', $tenant->id)->orderByDesc('created_at')->get();

        return response()->json([
            'campaigns' => $campaigns->map(fn ($c) => $this->present($tenant, $c))->values(),
            'email'     => $this->emailState($tenant),
            'whatsapp'  => $this->whatsappState($tenant),
            'quota'     => $this->quotaStates($tenant),
            'goals'     => CampaignInsights::goals($tenant, Access::branchLimit($request->user())),
            'wallet'    => $this->walletState($tenant),
        ]);
    }

    private function walletState(Tenant $tenant): ?array
    {
        return MessageWallet::enabled() ? ['available' => MessageWallet::available($tenant->id), 'currency' => \App\Support\MessageRates::CURRENCY] : null;
    }

    public function options(Request $request)
    {
        $tenant = $this->tenant($request);
        $currency = Currency::of($tenant);

        $coupons = DB::table('coupons')->where('tenant_id', $tenant->id)->orderBy('code')->get()
            ->filter(fn ($c) => in_array(Coupons::state($c), ['valid', 'scheduled'], true))
            ->map(fn ($c) => ['id' => $c->id, 'code' => $c->code, 'description' => $c->description, 'benefit' => Coupons::summary($c, 0, $currency)['benefit']])
            ->values();

        return response()->json([
            'groups'    => Campaigns::groups($tenant),
            'services'  => DB::table('services')->where('tenant_id', $tenant->id)->orderBy('name')->get(['id', 'name']),
            'branches'  => DB::table('branches')->where('tenant_id', $tenant->id)->orderBy('name')->get(['id', 'name']),
            'tags'      => \App\Support\CustomerProfile::tags($tenant->id),
            'coupons'   => $coupons,
            'variables' => collect(Campaigns::VARIABLES)->map(fn ($label, $key) => ['token' => "[{$key}]", 'label' => $label])->values(),
            'volume_warning' => Campaigns::VOLUME_WARNING,
            'email'     => $this->emailState($tenant),
            'whatsapp'  => $this->whatsappState($tenant),
            'channels'  => collect(Campaigns::CHANNELS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            'wa_variables' => collect(Campaigns::WA_VARIABLES)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            'wa_max_params' => Campaigns::WA_MAX_PARAMS,
            'wa_templates' => WhatsApp::connected($tenant->id) ? \App\Support\WhatsAppTemplates::approved($tenant->id) : [],
            'quota'     => $this->quotaStates($tenant),
            'branch_scope' => $this->branchScope($tenant, $request->user()),
            'goals'        => CampaignInsights::goals($tenant, Access::branchLimit($request->user())),
            'conditions'   => CustomerConditions::catalog($tenant),
            'max_conditions' => CustomerConditions::MAX,
            'exclusions'   => ['recent_days' => Campaigns::RECENT_DAYS, 'has_next' => true],
            'hours'        => Promotions::hours(),
            'best_hour'    => CampaignInsights::bestHour($tenant),
            'button_url'   => \App\Support\PublicBooking::open($tenant) ? \App\Support\PublicBooking::url($tenant) : Messaging::portalUrl(),
            'ab_full'      => CampaignSender::AB_FULL,
            'wallet'       => $this->walletState($tenant),
        ]);
    }

    public function uploadImage(Request $request)
    {
        [$rules, $messages] = BlogPosts::imageRules();
        $url = BlogPosts::storeImage($request->validate($rules, $messages)['file']);

        return response()->json(['path' => 'blog-images/' . basename($url), 'url' => $url], 201);
    }

    private function channelRule(): array
    {
        return ['channel' => ['nullable', Rule::in(array_keys(Campaigns::CHANNELS))]];
    }

    public function audience(Request $request)
    {
        $tenant = $this->tenant($request);
        $validated = $request->validate($this->segmentRules($tenant) + $this->channelRule(), self::SEGMENT_MESSAGES + self::CHANNEL_MESSAGES);
        $channel = $validated['channel'] ?? 'email';
        $audience = Campaigns::audience($tenant, $this->segment($tenant, $validated, $request->user()) + $this->filters($tenant, $validated), true, $channel);
        $firstId = array_key_first($audience['people']);
        $sample = $firstId ? DB::table('customers')->where('tenant_id', $tenant->id)->where('id', $firstId)->first(['first_name', 'last_name']) : null;
        unset($audience['ids'], $audience['people'], $audience['skipped']);

        return response()->json($audience + [
            'quota'  => Campaigns::quotas($tenant, $audience, $audience['channel']),
            'quotes' => CampaignInsights::quotes($tenant, $audience),
            'whatsapp_note' => WhatsAppBrake::campaignNote($tenant, (int) ($audience['channels']['whatsapp']['eligible'] ?? 0)),
            'sample' => $sample ? ['first_name' => $sample->first_name, 'name' => Person::name($sample)] : null,
        ]);
    }

    public function segments(Request $request)
    {
        $tenant = $this->tenant($request);
        $only = Access::branchLimit($request->user());

        return response()->json([
            'segments' => collect(Campaigns::groups($tenant))
                ->filter(fn ($g) => !$g['needs'])
                ->map(fn ($g) => $g + ['count' => Campaigns::customers($tenant, array_filter(['group' => $g['key'], 'only_branch' => $only]))->count()])
                ->values(),
            'branch' => $only ? DB::table('branches')->where('id', $only)->value('name') : null,
        ]);
    }

    private const CHANNEL_MESSAGES = [
        'channel.in'           => 'Elige si la campaña sale por correo, por WhatsApp o por los dos. Si WhatsApp no aparece, falta actualizar la base de datos.',
        'wa_template.required' => 'Escribe el nombre de la plantilla aprobada en Meta.',
        'wa_template.regex'    => 'El nombre de la plantilla va como en Meta: minúsculas, números y guion bajo (ej. promo_noviembre).',
        'wa_language.regex'    => 'El idioma va como en Meta (ej. es, es_PE, en_US).',
        'wa_params.max'        => 'Una plantilla admite hasta 10 datos en esta pantalla.',
        'wa_params.*.in'       => 'Uno de los datos de la plantilla no es válido: elígelo de la lista.',
    ];

    private function input(Request $request, Tenant $tenant): array
    {
        $channel = in_array($request->input('channel'), array_keys(Campaigns::CHANNELS), true) ? $request->input('channel') : 'email';
        $channels = Campaigns::channelsOf($channel);
        $withEmail = in_array('email', $channels, true);
        $withWhatsApp = in_array('whatsapp', $channels, true);
        $draft = $request->input('send') === 'draft';

        $validated = $request->validate($this->segmentRules($tenant) + $this->channelRule() + [
            'name'         => 'required|string|max:150',
            'subject'      => [$withEmail && !$draft ? 'required' : 'nullable', 'string', 'max:200'],
            'body'         => [$withEmail && !$draft ? 'required' : 'nullable', 'string', 'max:20000'],
            'coupon_id'    => ['nullable', 'uuid', Rule::exists('coupons', 'id')->where('tenant_id', $tenant->id)],
            'send'         => ['required', Rule::in(['now', 'scheduled', 'draft'])],
            'scheduled_at' => 'required_if:send,scheduled|nullable|date_format:' . self::LOCAL_FORMAT,
            'expected_total' => 'nullable|numeric|min:0',
        ] + $this->extraRules($withEmail, $withWhatsApp) + ($withWhatsApp ? [
            'wa_template' => [$draft ? 'nullable' : 'required', 'string', 'max:512', 'regex:/^[a-z0-9_]+$/'],
            'wa_language' => ['nullable', 'string', 'max:15', 'regex:/^[A-Za-z]{2,3}(_[A-Za-z]{2,4})?$/'],
            'wa_params'   => ['nullable', 'array', 'max:' . Campaigns::WA_MAX_PARAMS],
            'wa_params.*' => ['required', Rule::in(array_keys(Campaigns::WA_VARIABLES))],
        ] : []), self::SEGMENT_MESSAGES + self::CHANNEL_MESSAGES + [
            'name.required'            => 'Ponle un nombre a la campaña. Solo lo ve tu equipo.',
            'subject.required'         => 'Escribe el asunto del correo.',
            'body.required'            => 'Escribe el mensaje.',
            'scheduled_at.required_if' => 'Elige el día y la hora del envío.',
        ] + self::EXTRA_MESSAGES);
        $filters = $this->filters($tenant, $validated);
        $extra = $this->extra($validated, $filters, $withEmail, $withWhatsApp, $draft);

        $params = $withWhatsApp ? array_values($validated['wa_params'] ?? []) : [];
        $subject = (string) ($validated['subject'] ?? '');
        $body = (string) ($validated['body'] ?? '');

        if (!$draft && empty($validated['coupon_id']) && (($withEmail && (str_contains($body, '[Cupón]') || str_contains($subject, '[Cupón]'))) || in_array('Cupón', $params, true))) {
            throw ValidationException::withMessages(['coupon_id' => 'El mensaje usa el dato [Cupón], pero no elegiste un cupón. Elige uno o quita ese dato del mensaje.']);
        }

        $at = null;

        if ($draft) {
            $segment = $this->segment($tenant, $validated, $request->user());
            $at = !empty($validated['scheduled_at']) ? Carbon::createFromFormat(self::LOCAL_FORMAT, $validated['scheduled_at'], $tenant->zone()) : null;

            return [
                'name'           => trim($validated['name']),
                'segment'        => json_encode($segment),
                'audience_label' => mb_substr(Campaigns::label($tenant, $segment), 0, 200),
                'subject'        => $withEmail ? ($subject ?: null) : null,
                'body'           => $withEmail && $body !== '' ? \App\Support\RichText::normalize($body) : null,
                'coupon_id'      => $validated['coupon_id'] ?? null,
                'scheduled_at'   => $at?->copy()->utc(),
                'channel'        => $channel,
                'whatsapp'       => $withWhatsApp && !empty($validated['wa_template']) ? json_encode([
                    'template' => $validated['wa_template'],
                    'language' => $validated['wa_language'] ?? null ?: 'es',
                    'params'   => $params,
                ]) : null,
            ] + $extra;
        }

        if ($validated['send'] === 'scheduled') {
            $at = Carbon::createFromFormat(self::LOCAL_FORMAT, $validated['scheduled_at'], $tenant->zone());

            if ($at->lt(now()->addMinute())) {
                throw ValidationException::withMessages(['scheduled_at' => 'Esa hora ya pasó. Elige una hora futura o envíala ahora.']);
            }

            if ($at->gt(now()->addYear())) {
                throw ValidationException::withMessages(['scheduled_at' => 'Se puede programar hasta con un año de anticipación.']);
            }

            if (Promotions::nextOpening($tenant, $at)) {
                $hours = Promotions::hours();

                throw ValidationException::withMessages(['scheduled_at' => "Las promociones salen de {$hours['from']}:00 a {$hours['until']}:00. Elige una hora dentro de ese horario."]);
            }
        }

        if ($withEmail && !Messaging::emailReady($tenant->id)) {
            throw ValidationException::withMessages(['send' => 'Antes de enviar campañas por correo, configura el correo de tu empresa en Configuración → Correo de tu empresa.']);
        }

        if ($withWhatsApp && !WhatsApp::connected($tenant->id)) {
            throw ValidationException::withMessages(['channel' => 'Antes de enviar campañas por WhatsApp, conecta WhatsApp en Configuración → Mensajes → WhatsApp y asistente.']);
        }

        $segment = $this->segment($tenant, $validated, $request->user());
        $audience = Campaigns::audience($tenant, $segment + $filters, false, $channel);

        if ($audience['eligible'] === 0) {
            throw ValidationException::withMessages(['group' => $audience['total'] === 0
                ? 'Este grupo no tiene clientes por ahora. Elige otro grupo.'
                : (($audience['excluded']['recent'] + $audience['excluded']['has_next']) > 0 ? 'Quienes podían recibirla ya recibieron otra promoción hace poco o ya tienen una cita. Cambia el grupo o quita una exclusión.' : match ($channel) {
                    'whatsapp' => 'Ningún cliente de este grupo puede recibir la campaña por WhatsApp (falta el celular o su permiso, o pidió no recibir promociones), así que no hay a quién enviarla.',
                    'both'     => 'Ningún cliente de este grupo puede recibir la campaña ni por correo ni por WhatsApp, así que no hay a quién enviarla.',
                    default    => 'Ningún cliente de este grupo aceptó recibir promociones por correo, así que no hay a quién enviarla.',
                })]);
        }

        $sameMonth = !$at || $at->copy()->setTimezone($tenant->zone())->format('Y-m') === now($tenant->zone())->format('Y-m');
        $shortage = $sameMonth ? Campaigns::shortage(Campaigns::quotas($tenant, $audience, $channel)) : null;

        if ($shortage) {
            throw ValidationException::withMessages(['send' => $shortage]);
        }

        return [
            'name'           => trim($validated['name']),
            'segment'        => json_encode($segment),
            'audience_label' => mb_substr(Campaigns::label($tenant, $segment), 0, 200),
            'subject'        => $withEmail ? $subject : null,
            'body'           => $withEmail ? \App\Support\RichText::normalize($body) : null,
            'coupon_id'      => $validated['coupon_id'] ?? null,
            'scheduled_at'   => ($at ?? now())->copy()->utc(),
            'channel'        => $channel,
            'whatsapp'       => $withWhatsApp ? json_encode([
                'template' => $validated['wa_template'],
                'language' => $validated['wa_language'] ?? null ?: 'es',
                'params'   => $params,
            ]) : null,
        ] + $extra;
    }

    private const EXTRA_MESSAGES = [
        'button_text.max'           => 'El botón admite hasta 25 letras.',
        'button_text.required_with' => 'Escribe el texto del botón.',
        'button_url.required_with'  => 'Escribe la dirección que abre el botón.',
        'button_url.regex'          => 'La dirección del botón debe empezar con http:// o https://.',
        'variant_b.wa_template.regex' => 'El nombre de la plantilla va como en Meta: minúsculas, números y guion bajo (ej. promo_noviembre).',
    ];

    private function extraRules(bool $withEmail, bool $withWhatsApp): array
    {
        return [
            'goal'        => ['nullable', Rule::in(array_keys(CampaignInsights::GOALS))],
            'image_path'  => ['nullable', 'string', 'regex:#^blog-images/[a-f0-9-]{36}\.(jpg|png|webp)$#'],
            'button_text' => 'nullable|required_with:button_url|string|max:25',
            'button_url'  => ['nullable', 'required_with:button_text', 'string', 'max:500', 'regex:#^https?://\S+$#i'],
            'variant_b'   => 'nullable|array',
        ] + ($withEmail ? ['variant_b.subject' => 'nullable|string|max:200', 'variant_b.body' => 'nullable|string|max:20000'] : [])
          + ($withWhatsApp ? [
              'variant_b.wa_template' => ['nullable', 'string', 'max:512', 'regex:/^[a-z0-9_]+$/'],
              'variant_b.wa_language' => ['nullable', 'string', 'max:15', 'regex:/^[A-Za-z]{2,3}(_[A-Za-z]{2,4})?$/'],
              'variant_b.wa_params'   => ['nullable', 'array', 'max:' . Campaigns::WA_MAX_PARAMS],
              'variant_b.wa_params.*' => ['required', Rule::in(array_keys(Campaigns::WA_VARIABLES))],
          ] : []);
    }

    private function extra(array $validated, array $filters, bool $withEmail, bool $withWhatsApp, bool $draft): array
    {
        $other = $validated['variant_b'] ?? null;
        $b = $other === null ? null : array_filter([
            'subject'  => $withEmail ? trim((string) ($other['subject'] ?? '')) : '',
            'body'     => $withEmail && trim(strip_tags((string) ($other['body'] ?? ''))) !== '' ? \App\Support\RichText::normalize($other['body']) : '',
            'whatsapp' => $withWhatsApp && !empty($other['wa_template']) ? ['template' => $other['wa_template'], 'language' => ($other['wa_language'] ?? null) ?: 'es', 'params' => array_values($other['wa_params'] ?? [])] : null,
        ]);

        if ($other !== null && !$draft) {
            $same = (!isset($b['subject']) || $b['subject'] === trim((string) ($validated['subject'] ?? '')))
                && (!isset($b['body']) || \App\Support\RichText::same($b['body'], $validated['body'] ?? null))
                && (!isset($b['whatsapp']) || ($b['whatsapp']['template'] === ($validated['wa_template'] ?? null) && $b['whatsapp']['params'] === array_values($validated['wa_params'] ?? [])));

            if ($same) {
                throw ValidationException::withMessages(['variant_b' => 'La versión B es igual a la A. Cambia algo o apaga la prueba.']);
            }

            if (empty($validated['coupon_id']) && str_contains(json_encode($b, JSON_UNESCAPED_UNICODE), 'Cupón')) {
                throw ValidationException::withMessages(['coupon_id' => 'La versión B usa el dato [Cupón], pero no elegiste un cupón.']);
            }
        }

        return [
            'goal'        => $validated['goal'] ?? null,
            'conditions'  => json_encode($filters['conditions']),
            'exclusions'  => json_encode((object) $filters['exclusions']),
            'image_path'  => $withEmail ? ($validated['image_path'] ?? null) : null,
            'button_text' => $withEmail ? ($validated['button_text'] ?? null) : null,
            'button_url'  => $withEmail ? ($validated['button_url'] ?? null) : null,
            'variant_b'   => $b === null ? null : json_encode((object) $b),
        ];
    }

    private function expected(Request $request): ?string
    {
        $value = $request->input('expected_total');

        return $request->input('send', 'now') === 'now' && is_numeric($value) ? (string) $value : null;
    }

    public function test(Request $request)
    {
        $this->own($request);
        $tenant = $this->tenant($request);
        $request->merge(['send' => 'draft', 'name' => $request->input('name') ?: 'Prueba', 'group' => $request->input('group') ?: 'all']);
        $data = $this->input($request, $tenant);
        $variant = $request->input('variant') === 'b' ? 'b' : 'a';
        $campaign = (object) ($data + ['id' => null, 'created_by' => null]);
        $text = CampaignSender::variant($campaign, $variant) ?? CampaignSender::variant($campaign, 'a');
        abort_if(!$text['whatsapp'] && (trim($text['subject']) === '' || trim(strip_tags($text['body'])) === ''), 422, 'Completa el mensaje para enviarte la prueba.');

        $result = CampaignSender::test($tenant, $campaign, $request->user(), $variant);
        $message = $result['message'];
        abort_if(!$message, 422, $result['why'] ?? 'No se pudo preparar la prueba.');
        abort_if(in_array($message->status, ['failed', 'not_sent'], true), 422, $message->error ?: 'No se pudo enviar la prueba.');
        $quote = $result['channel'] === 'whatsapp' ? (CampaignInsights::quotes($tenant, ['channel' => 'whatsapp', 'channels' => ['whatsapp' => ['eligible' => 1]]])['whatsapp'] ?? null) : null;

        return response()->json([
            'sent'    => 1,
            'channel' => $result['channel'],
            'to'      => $message->to_address,
            'cost'    => $quote['total'] ?? '0.0000',
            'message' => $message->status === 'simulated' ? 'La prueba se armó, pero tu canal está en «Probar sin enviar».' : "Te enviamos la prueba a {$message->to_address}.",
        ]);
    }

    public function duplicate(Request $request, string $campaign)
    {
        $tenant = $this->tenant($request);
        $row = $this->find($tenant, $campaign);
        $id = (string) Str::uuid();
        $coupon = $row->coupon_id ? DB::table('coupons')->where('id', $row->coupon_id)->first() : null;
        $base = preg_replace('/ \((copia|reenvío)( \d+)?\)$/u', '', $row->name);
        $copy = array_intersect_key((array) $row, array_flip(['channel', 'subject', 'body', 'segment', 'audience_label', 'whatsapp', 'goal', 'conditions', 'exclusions', 'variant_b', 'image_path', 'button_text', 'button_url']));

        if ($row->resent_from) {
            $copy['audience_label'] = mb_substr(Campaigns::label($tenant, Campaigns::target($row)), 0, 200);
        }

        DB::table('marketing_campaigns')->insert($copy + [
            'id'         => $id,
            'tenant_id'  => $tenant->id,
            'name'       => mb_substr($base, 0, 142) . ' (copia)',
            'coupon_id'  => $coupon && in_array(Coupons::state($coupon), ['valid', 'scheduled'], true) ? $coupon->id : null,
            'status'     => 'draft',
            'stats'      => '{}',
            'created_by' => $request->user()->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $created = $this->find($tenant, $id);
        $this->audit($request, 'campaign.created', $created, [], array_filter($this->auditable($created), fn ($value) => $value !== null));

        return response()->json(['id' => $id], 201);
    }

    public function resend(Request $request, string $campaign)
    {
        $this->own($request);
        $tenant = $this->tenant($request);
        $row = $this->find($tenant, $campaign);
        $request->validate(['expected_total' => 'nullable|numeric|min:0']);
        abort_if(CampaignInsights::resentAs($row->id) !== null, 409, 'Ya se reenvió una vez a quienes no la leyeron.');
        $state = CampaignInsights::resend($tenant, $row);
        abort_unless($state['can'], 422, $state['reason'] ?? 'Esta campaña no se puede reenviar.');

        $best = CampaignSender::variant($row, $row->ab_winner ?: 'a') ?? CampaignSender::variant($row, 'a');
        $id = (string) Str::uuid();
        $new = array_intersect_key((array) $row, array_flip(['channel', 'segment', 'coupon_id', 'goal', 'conditions', 'exclusions', 'image_path', 'button_text', 'button_url'])) + [
            'id'             => $id,
            'tenant_id'      => $tenant->id,
            'name'           => mb_substr($row->name, 0, 138) . ' (reenvío)',
            'subject'        => $best['subject'] ?: null,
            'body'           => $best['body'] ?: null,
            'whatsapp'       => $best['whatsapp'] ? json_encode($best['whatsapp']) : null,
            'audience_label' => 'Quienes no la leyeron',
            'status'         => 'scheduled',
            'scheduled_at'   => now(),
            'stats'          => '{}',
            'resent_from'    => $row->id,
            'created_by'     => $request->user()->id,
            'created_at'     => now(),
            'updated_at'     => now(),
        ];
        $audience = Campaigns::audience($tenant, Campaigns::target((object) $new), false, $row->channel);
        abort_if($audience['eligible'] === 0, 422, 'Quienes no la leyeron ya no pueden recibirla: retiraron su permiso, recibieron otra promoción o ya tienen una cita.');

        try {
            DB::transaction(fn () => DB::table('marketing_campaigns')->insert($new));
        } catch (UniqueConstraintViolationException) {
            abort(409, 'Ya se reenvió una vez a quienes no la leyeron.');
        }

        $this->send($tenant, $this->find($tenant, $id), $this->expected($request), fn () => DB::table('marketing_campaigns')->where('id', $id)->delete());
        $created = $this->find($tenant, $id);
        $this->audit($request, 'campaign.created', $created, [], array_filter($this->auditable($created), fn ($value) => $value !== null));
        $this->auditDelivery($request->merge(['send' => 'now']), $created);

        return response()->json(['id' => $id, 'recipients' => $audience['eligible']], 201);
    }

    private function send(Tenant $tenant, object $campaign, ?string $expected, callable $undo): void
    {
        try {
            Campaigns::dispatch($tenant, $campaign, $expected, true);
        } catch (WalletException $e) {
            $undo();

            throw $e;
        }
    }

    public function recipients(Request $request, string $campaign)
    {
        $tenant = $this->tenant($request);
        $row = $this->find($tenant, $campaign);
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['sent', 'delivered', 'read', 'unread', 'clicked', 'booked', 'pending', 'failed', 'skipped'])],
            'cursor' => 'nullable|uuid',
            'limit'  => 'nullable|integer|min:1|max:500',
        ]);

        return response()->json(CampaignInsights::recipients($tenant, $row, $filters, (int) ($filters['limit'] ?? 50)));
    }

    public function store(Request $request)
    {
        $tenant = $this->tenant($request);

        if ($request->input('send') !== 'draft') {
            $this->own($request);
        }

        $data = $this->input($request, $tenant);
        $id = (string) Str::uuid();

        DB::table('marketing_campaigns')->insert($data + [
            'id'         => $id,
            'tenant_id'  => $tenant->id,
            'status'     => $request->input('send') === 'draft' ? 'draft' : 'scheduled',
            'stats'      => '{}',
            'created_by' => $request->user()->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $created = DB::table('marketing_campaigns')->where('id', $id)->first();

        if ($request->input('send') === 'now') {
            $this->send($tenant, $created, $this->expected($request), fn () => DB::table('marketing_campaigns')->where('id', $id)->delete());
        }

        $this->audit($request, 'campaign.created', $created, [], array_filter($this->auditable($created), fn ($value) => $value !== null));

        if ($created->status !== 'draft') {
            $this->auditDelivery($request, $created);
        }

        return response()->json($this->present($tenant, DB::table('marketing_campaigns')->where('id', $id)->first()), 201);
    }

    private function auditable(object $campaign): array
    {
        $coupon = $campaign->coupon_id ? DB::table('coupons')->where('id', $campaign->coupon_id)->value('code') : null;

        $wa = Campaigns::waConfig($campaign);

        return [
            'name'     => $campaign->name,
            'channel'  => Campaigns::CHANNELS[$campaign->channel] ?? null,
            'template' => $wa ? $wa['template'] . ' (' . ($wa['language'] ?? 'es') . ')' : null,
            'audience' => $campaign->audience_label,
            'subject'  => $campaign->subject,
            'body'     => mb_strimwidth(trim(preg_replace('/\s+/', ' ', strip_tags((string) $campaign->body))), 0, 160, '…'),
            'coupon'   => $coupon,
        ];
    }

    private function audit(Request $request, string $action, object $campaign, array $before, array $after): void
    {
        Audit::log($request, $action, [
            'tenant'       => $request->user()->tenant_id,
            'entity_type'  => 'campaign',
            'entity_id'    => $campaign->id,
            'entity_label' => $campaign->name,
            'before'       => $before ?: null,
            'after'        => $after ?: null,
        ]);
    }

    private function auditDelivery(Request $request, object $campaign, ?object $previous = null): void
    {
        $fresh = DB::table('marketing_campaigns')->where('id', $campaign->id)->first();

        if ($fresh->status === 'blocked') {
            $stats = is_string($fresh->stats) ? json_decode($fresh->stats, true) : (array) $fresh->stats;
            $this->audit($request, 'campaign.blocked', $fresh, [], array_filter(['reason' => $stats['blocked'] ?? null]));

            return;
        }

        if ($request->input('send') === 'now') {
            $stats = is_string($fresh->stats) ? json_decode($fresh->stats, true) : (array) $fresh->stats;
            $this->audit($request, 'campaign.sent', $fresh, [], array_filter([
                'audience'   => $fresh->audience_label,
                'recipients' => (int) ($stats['eligible'] ?? 0),
            ], fn ($value) => $value !== null));

            return;
        }

        $at = Carbon::parse($fresh->scheduled_at)->toIso8601String();
        $before = $previous?->scheduled_at ? Carbon::parse($previous->scheduled_at)->toIso8601String() : null;

        if ($before !== $at) {
            $this->audit($request, 'campaign.scheduled', $fresh, array_filter(['scheduled_at' => $before]), ['scheduled_at' => $at]);
        }
    }

    private function find(Tenant $tenant, string $id): object
    {
        abort_unless(Str::isUuid($id), 404, 'No encontramos esa campaña.');

        $campaign =DB::table('marketing_campaigns')->where('tenant_id', $tenant->id)->where('id', $id)->first();
        abort_unless($campaign, 404, 'No encontramos esa campaña.');

        return $campaign;
    }

    public function show(Request $request, string $campaign)
    {
        $tenant = $this->tenant($request);
        Campaigns::dispatchDue($tenant->id);
        $row = $this->find($tenant, $campaign);

        $recipients = DB::table('marketing_campaign_recipients as r')
            ->join('customers as c', 'c.id', '=', 'r.customer_id')
            ->leftJoin('messages as m', 'm.id', '=', 'r.message_id')
            ->where('r.marketing_campaign_id', $row->id)
            ->orderBy('c.first_name')
            ->get(['r.id', 'r.status as r_status', 'r.skip_reason', 'c.id as customer_id', 'c.first_name', 'c.last_name', 'c.email', 'c.phone', 'm.status as m_status', 'm.error', 'm.sent_at', 'r.channel']);

        $booked = $row->sent_at ? DB::table('appointments as a')
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('marketing_campaign_recipients as r')
                ->join('messages as m', 'm.id', '=', 'r.message_id')
                ->whereColumn('r.customer_id', 'a.customer_id')
                ->where('r.marketing_campaign_id', $row->id)
                ->whereIn('m.status', Campaigns::REACHED))
            ->join('customers as c', 'c.id', '=', 'a.customer_id')
            ->leftJoin('services as s', 's.id', '=', 'a.service_id')
            ->where('a.created_at', '>=', Carbon::parse($row->sent_at)->toIso8601String())
            ->where('a.created_at', '<', Carbon::parse($row->sent_at)->addDays(Campaigns::BOOKED_DAYS)->toIso8601String())
            ->where('a.created_at', '<=', now()->toIso8601String())
            ->orderBy('a.created_at')
            ->get(['a.id', 'a.code', 'a.starts_at', 'a.created_at', 'c.id as customer_id', 'c.first_name', 'c.last_name', 's.name as service'])
            ->map(fn ($a) => [
                'id'         => $a->id,
                'code'       => $a->code,
                'customer'   => ['id' => $a->customer_id, 'name' => trim($a->first_name . ' ' . $a->last_name)],
                'service'    => $a->service,
                'starts_at'  => $this->iso($a->starts_at),
                'created_at' => $this->iso($a->created_at),
            ]) : collect();

        return response()->json($this->present($tenant, $row) + [
            'recipients' => $recipients->map(function ($r) {
                $state = match (true) {
                    $r->r_status === 'skipped' => 'skipped',
                    in_array($r->m_status, ['sent', 'simulated', 'delivered', 'read'], true) => $r->m_status,
                    $r->r_status === 'waiting', in_array($r->m_status, ['queued', 'scheduled'], true) => 'pending',
                    default => 'failed',
                };
                $channel = $r->channel ?? 'email';

                return [
                    'id'       => $r->id,
                    'customer' => ['id' => $r->customer_id, 'name' => trim($r->first_name . ' ' . $r->last_name)],
                    'channel'  => $channel,
                    'email'    => $r->email,
                    'to'       => $channel === 'whatsapp' ? ($r->phone ?: null) : $r->email,
                    'state'    => $state,
                    'label'    => ['skipped' => 'No se envió', 'sent' => 'Enviado', 'simulated' => 'Simulado', 'delivered' => 'Entregado', 'read' => 'Leído', 'pending' => 'Por enviar', 'failed' => 'Falló'][$state],
                    'reason'   => $r->skip_reason ?: $r->error,
                    'sent_at'  => $this->iso($r->sent_at),
                ];
            })->values(),
            'booked_list' => $booked->values(),
            'booked_days' => Campaigns::BOOKED_DAYS,
            'email'       => $this->emailState($tenant),
            'whatsapp_state' => $this->whatsappState($tenant),
            'resend'      => CampaignInsights::resend($tenant, $row),
            'resent_as'   => CampaignInsights::resentAs($row->id),
            'quotes'      => $this->resendQuotes($tenant, $row),
        ]);
    }

    private function resendQuotes(Tenant $tenant, object $row): ?array
    {
        if (!CampaignInsights::resend($tenant, $row)['can']) {
            return null;
        }

        return CampaignInsights::quotes($tenant, Campaigns::audience($tenant, ['unread_of' => $row->id] + Campaigns::target($row), false, $row->channel));
    }

    public function update(Request $request, string $campaign)
    {
        $tenant = $this->tenant($request);
        $row = $this->find($tenant, $campaign);

        if ($request->input('send') !== 'draft') {
            $this->own($request);
        }

        abort_if($row->resent_from !== null, 422, 'Un reenvío no se puede cambiar.');
        abort_unless(in_array($row->status, ['scheduled', 'draft'], true), 422, 'Solo se puede cambiar una campaña programada o en borrador que aún no sale.');

        $data = $this->input($request, $tenant);
        $status = $request->input('send') === 'draft' ? 'draft' : 'scheduled';
        DB::table('marketing_campaigns')->where('id', $row->id)->where('status', $row->status)->update($data + ['status' => $status, 'updated_at' => now()]);
        $fresh = DB::table('marketing_campaigns')->where('id', $row->id)->first();
        [$before, $after] = Audit::changed($this->auditable($row), $this->auditable($fresh));

        if ($after) {
            $this->audit($request, 'campaign.updated', $fresh, $before, $after);
        }

        if ($request->input('send') === 'now') {
            $this->send($tenant, $fresh, $this->expected($request), fn () => DB::table('marketing_campaigns')->where('id', $row->id)->update(['status' => $row->status, 'scheduled_at' => $row->scheduled_at]));
        }

        if ($status !== 'draft') {
            $this->auditDelivery($request, $fresh, $row);
        }

        return response()->json($this->present($tenant, DB::table('marketing_campaigns')->where('id', $row->id)->first()));
    }

    public function cancel(Request $request, string $campaign)
    {
        $tenant = $this->tenant($request);
        $row = $this->find($tenant, $campaign);

        if ($row->status === 'sending' && $row->ab_decide_at) {
            CampaignSender::stopRest($tenant, $row);
            $this->audit($request, 'campaign.cancelled', $row, [], ['reason' => 'Se detuvo la prueba A/B: el resto no la recibe.']);

            return response()->json($this->present($tenant, $this->find($tenant, $row->id)));
        }

        abort_unless(in_array($row->status, ['scheduled', 'draft'], true), 422, 'Solo se puede cancelar una campaña programada o en borrador que aún no sale.');

        DB::table('marketing_campaigns')->where('id', $row->id)->where('status', $row->status)->update(['status' => 'cancelled', 'updated_at' => now()]);
        Audit::log($request, 'campaign.cancelled', [
            'tenant'       => $tenant->id,
            'entity_type'  => 'campaign',
            'entity_id'    => $row->id,
            'entity_label' => $row->name,
            'before'       => array_filter(['scheduled_at' => $row->scheduled_at ? Carbon::parse($row->scheduled_at)->toIso8601String() : null]),
        ]);

        return response()->json($this->present($tenant, DB::table('marketing_campaigns')->where('id', $row->id)->first()));
    }

    private function recipientForUnsubscribe(string $recipient): ?object
    {
        if (!Str::isUuid($recipient)) {
            return null;
        }

        $row = DB::table('marketing_campaign_recipients as r')
            ->join('customers as c', 'c.id', '=', 'r.customer_id')
            ->join('tenants as t', 't.id', '=', 'r.tenant_id')
            ->where('r.id', $recipient)
            ->first(['r.id', 'r.tenant_id', 'r.customer_id', 'c.first_name', 'r.channel']);

        if ($row) {
            return $row;
        }

        return DB::table('automation_logs as l')
            ->join('customers as c', 'c.id', '=', 'l.customer_id')
            ->where('l.id', $recipient)
            ->first(['l.id', 'l.tenant_id', 'l.customer_id', 'c.first_name'])
            ?? DB::table('messages as m')
                ->join('customers as c', 'c.id', '=', 'm.customer_id')
                ->where('m.id', $recipient)
                ->where(fn ($q) => $q->whereIn('m.kind', Promotions::KINDS)->orWhereIn('m.entity_type', Promotions::ENTITIES))
                ->first(['m.id', 'm.tenant_id', 'm.customer_id', 'c.first_name']);
    }

    public function click(Request $request, string $recipient)
    {
        $target = (string) $request->query('to', '');
        abort_unless(preg_match('#^https?://#i', $target) === 1, 404, 'Este enlace no es válido.');

        Campaigns::registerClick($recipient);

        return redirect()->away($target);
    }

    public function open(string $recipient)
    {
        Campaigns::registerOpen($recipient);

        return response(base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'), 200, [
            'Content-Type'  => 'image/gif',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    public function unsubscribeShow(Request $request, string $recipient)
    {
        if (!$request->expectsJson() && Str::isUuid($recipient)) {
            return redirect()->away(Campaigns::unsubscribeUrl($recipient));
        }

        if ($platform = \App\Support\PlatformGrowth\Unsubscribe::handle($recipient, null)) {
            return response()->json($platform);
        }

        $row = $this->recipientForUnsubscribe($recipient);
        abort_unless($row, 404, 'Este enlace no es válido o ya no existe.');

        return response()->json($this->unsubscribeState($row));
    }

    public function unsubscribe(string $recipient)
    {
        if ($platform = \App\Support\PlatformGrowth\Unsubscribe::handle($recipient, false)) {
            return response()->json($platform);
        }

        $row = $this->recipientForUnsubscribe($recipient);
        abort_unless($row, 404, 'Este enlace no es válido o ya no existe.');

        Promotions::withdraw($row->tenant_id, [$row->customer_id], 'unsubscribe');

        return response()->json(array_merge($this->unsubscribeState($row), ['unsubscribed' => true]));
    }

    public function resubscribe(string $recipient)
    {
        if ($platform = \App\Support\PlatformGrowth\Unsubscribe::handle($recipient, true)) {
            return response()->json($platform);
        }

        $row = $this->recipientForUnsubscribe($recipient);
        abort_unless($row !== null, 404, 'Este enlace no es válido o ya no existe.');
        abort_unless($this->unsubscribeState($row)['can_undo'], 422, 'Desde este enlace ya no se puede deshacer. Pídelo en la sede o desde tu portal.');

        MessageController::saveConsents($row->tenant_id, $row->customer_id, array_fill_keys($this->withdrawnByLink($row)->pluck('channel')->all(), true), 'unsubscribe');

        return response()->json(array_merge($this->unsubscribeState($row), ['unsubscribed' => false, 'can_undo' => false]));
    }

    private function withdrawnByLink(object $row): \Illuminate\Support\Collection
    {
        return DB::table('customer_consents')->where('customer_id', $row->customer_id)->whereIn('channel', Promotions::CONSENTS)
            ->where('granted', false)->where('source', 'unsubscribe')->whereNotNull('granted_at')->get(['channel']);
    }

    private function unsubscribeState(object $row): array
    {
        $accepts = DB::table('customer_consents')->where('customer_id', $row->customer_id)->whereIn('channel', Promotions::CONSENTS)->where('granted', true)->exists();

        return [
            'company'      => Messaging::companyName(Tenant::find($row->tenant_id)),
            'name'         => $row->first_name,
            'unsubscribed' => !$accepts,
            'can_undo'     => $this->withdrawnByLink($row)->isNotEmpty(),
        ];
    }
}
