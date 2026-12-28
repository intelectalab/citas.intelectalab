<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenant;
use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Support\Assistant;
use App\Support\Audit;
use App\Support\Inbox\ConversationList;
use App\Support\Inbox\Notes;
use App\Support\Inbox\Sources;
use App\Support\Inbox\Visibility;
use App\Support\Messaging;
use App\Support\Person;
use App\Support\WhatsApp;
use App\Support\WhatsApp\Account;
use App\Support\WhatsApp\EmbeddedSignup;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WhatsAppController extends Controller
{
    use ResolvesTenant;

    private const INLINE_MEDIA = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'application/pdf', 'audio/ogg', 'audio/mpeg', 'audio/mp4', 'audio/aac', 'audio/amr', 'video/mp4'];

    private const RULE_LABELS = [
        'email'          => 'Solo correo',
        'whatsapp'       => 'WhatsApp (si no se puede, correo)',
        'both'           => 'WhatsApp y correo',
        'required'       => 'Solo a quien aceptó WhatsApp',
        'unless_revoked' => 'A todos, salvo quien lo rechazó',
    ];

    private function tenant(Request $request): Tenant
    {
        return $this->currentTenant($request, 'settings');
    }

    private function canView(Request $request): void
    {
        abort_unless($request->user()->allows('settings.view'), 403, 'Tu cuenta no tiene permiso para ver la configuración de la empresa.');
    }

    private function canEdit(Request $request): void
    {
        abort_unless($request->user()->allows('settings.edit'), 403, 'Tu cuenta no tiene permiso para cambiar la configuración de la empresa.');
    }

    private static function mask(?string $value): ?string
    {
        return $value ? str_repeat('•', 8) . mb_substr($value, -4) : null;
    }

    public static function status(Tenant $tenant): array
    {

        $config = WhatsApp::config($tenant->id);
        $channel = WhatsApp::channel($tenant);

        if (!$config) {
            return ['state' => 'none', 'label' => 'Sin conectar: los avisos salen solo por correo', 'channel' => $channel];
        }

        if (WhatsApp::simulated($config)) {
            return ['state' => 'simulated', 'label' => 'Probar sin enviar: los mensajes de WhatsApp se arman y se guardan, pero no salen', 'channel' => $channel];
        }

        if ($blocked = Account::blocked($config)) {
            return ['state' => 'error', 'label' => $blocked, 'channel' => $channel];
        }

        $state = match (true) {
            !empty($config['test_ok']) => 'ok',
            isset($config['test_ok']) && $config['test_ok'] === false => 'error',
            default => 'untested',
        };

        return [
            'state'   => $state,
            'label'   => match ($state) {
                'ok'    => 'Conectado: los mensajes salen desde ' . ($config['display_phone'] ?? 'tu número de WhatsApp'),
                'error' => 'La última prueba falló: revisa los datos',
                default => 'Guardado, falta probar la conexión',
            },
            'channel' => $channel,
        ];
    }

    private static function manualAllowed(?array $config): bool
    {
        return \App\Support\PlatformRules::get('manual_whatsapp') || !\App\Support\MetaApp::ready() || ($config && !Account::embedded($config));
    }

    private function payload(Request $request, Tenant $tenant): array
    {
        $config = WhatsApp::config($tenant->id);
        $iso = fn ($value) => $value ? Carbon::parse($value)->toIso8601String() : null;
        $edit = $request->user()->allows('settings.edit');
        $tenant->loadMissing('activeSubscription.plan');
        $provider = Assistant::provider($tenant);

        return [
            'status'          => self::status($tenant),
            'simulate_forced' => (bool) config('services.whatsapp.simulate'),
            'manual_allowed'  => self::manualAllowed($config),
            'webhook_url'     => rtrim((string) config('app.url'), '/') . '/api/webhooks/whatsapp/' . $tenant->id,
            'config'          => $config ? [
                'provider'            => in_array($config['provider'], ['cloud', '360dialog'], true) ? $config['provider'] : 'simulated',
                'connection'          => Account::embedded($config) ? 'embedded' : 'manual',
                'phone_number_id'     => $config['phone_number_id'] ?? '',
                'business_account_id' => $config['business_account_id'] ?? '',
                'display_phone'       => $config['display_phone'] ?? '',
                'token_saved'         => Account::embedded($config) ? null : self::mask($config['token'] ?? null),
                'app_secret_saved'    => self::mask($config['app_secret'] ?? null),
                'verify_token'        => Account::embedded($config) ? null : ($edit ? ($config['verify_token'] ?? null) : self::mask($config['verify_token'] ?? null)),
                'templates'           => (object) ($config['templates'] ?? []),
                'tested_at'           => $iso($config['tested_at'] ?? null),
                'test_message'        => $config['test_message'] ?? null,
                'saved_at'            => $iso($config['updated_at'] ?? null),
            ] : null,
            'notices'         => collect(Messaging::KINDS)->except(WhatsApp::EMAIL_ONLY_KINDS)
                ->map(fn ($def, $kind) => ['kind' => $kind, 'label' => $def['label'], 'vars' => collect($def['vars'])->map(fn ($v, $i) => ['position' => $i + 1, 'token' => "[{$v}]", 'label' => Messaging::VARIABLES[$v] ?? $v])->values()])->values(),
            'rules'           => self::rules($tenant),
            'assistant'       => [
                'provider'  => $provider->key(),
                'connected' => $provider->key() !== 'none',
                'stats'     => Assistant::stats($tenant),
            ] + \App\Http\Controllers\Api\AssistantController::summary($tenant, $edit),
            'log'             => \App\Support\IntegrationLog::recent($tenant->id, 'whatsapp', 30),
            'media_ready'     => true,
            'meta_templates'  => [
                'ready'      => true,
                'verifiable' => \App\Support\WhatsAppTemplates::verifiable($config),
                'catalog'    => \App\Support\WhatsAppTemplates::list($tenant->id),
                'synced_at'  => \App\Support\WhatsAppTemplates::lastSync($tenant->id)?->toIso8601String(),
                'categories' => collect(\App\Support\WhatsAppTemplates::CATEGORIES)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values(),
            ],
            'waiting'         => DB::table('whatsapp_conversations')->where('tenant_id', $tenant->id)->where('status', 'needs_human')->count(),
        ];
    }

    public static function rules(Tenant $tenant): array
    {
        return [
            'channel'           => WhatsApp::channel($tenant),
            'consent'           => \App\Support\AppointmentFlow::rule($tenant, 'whatsapp.consent') === 'unless_revoked' ? 'unless_revoked' : 'required',
            'assistant_enabled' => (bool) \App\Support\AppointmentFlow::rule($tenant, 'assistant.enabled'),
            'assistant_module'  => $tenant->hasModule(Assistant::MODULE),
            'blocked_words'     => (string) \App\Support\AppointmentFlow::rule($tenant, 'assistant.blocked_words'),
            'assistant_can_book' => (bool) \App\Support\AppointmentFlow::rule($tenant, 'assistant.can_book'),
            'assistant_handoff_minutes' => Assistant::handoffMinutes($tenant),
        ];
    }

    public function settings(Request $request)
    {
        $this->canView($request);

        return response()->json($this->payload($request, $this->tenant($request)));
    }

    public function save(Request $request)
    {
        $this->canEdit($request);
        $tenant = $this->tenant($request);
        $old = WhatsApp::config($tenant->id) ?? [];
        $kinds = array_keys(array_diff_key(Messaging::KINDS, array_flip(WhatsApp::EMAIL_ONLY_KINDS)));
        $keep = Account::embedded($old) && $request->input('provider') === 'cloud' && blank($request->input('token'));
        abort_unless($keep || self::manualAllowed($old ?: null), 403, 'Conecta tu WhatsApp con el botón de Meta.');

        if ($keep) {
            $request->merge(['phone_number_id' => $old['phone_number_id'] ?? null, 'business_account_id' => $old['business_account_id'] ?? null, 'display_phone' => $old['display_phone'] ?? null, 'app_secret' => null, 'verify_token' => null]);
        }

        $validated = $request->validate([
            'provider'                => ['required', Rule::in(['simulated', 'cloud', '360dialog'])],
            'phone_number_id'         => 'required_if:provider,cloud|nullable|string|max:60|regex:/^\d+$/',
            'business_account_id'     => 'nullable|string|max:60|regex:/^\d+$/',
            'display_phone'           => 'nullable|string|max:30',
            'token'                   => 'nullable|string|max:1000',
            'app_secret'              => 'nullable|string|max:255',
            'verify_token'            => 'nullable|string|min:8|max:120|regex:/^[A-Za-z0-9._-]+$/',
            'templates'               => 'nullable|array',
            'templates.*.name'        => 'nullable|string|max:120|regex:/^[a-z0-9_]+$/',
            'templates.*.language'    => 'nullable|string|max:10|regex:/^[a-zA-Z_]+$/',
        ], [
            'phone_number_id.required_if' => 'Escribe el identificador del número de teléfono (Phone number ID) que te da Meta.',
            'phone_number_id.regex'       => 'El identificador del número va solo con números.',
            'business_account_id.regex'   => 'El identificador de la cuenta va solo con números.',
            'verify_token.min'            => 'La clave de verificación debe tener al menos 8 caracteres.',
            'verify_token.regex'          => 'La clave de verificación va sin espacios: letras, números, punto, guion o guion bajo.',
            'templates.*.name.regex'      => 'El nombre de la plantilla va como en Meta: minúsculas, números y guion bajo.',
        ]);

        $number = (string) ($validated['phone_number_id'] ?? '');
        abort_if(!$keep && $validated['provider'] === 'cloud' && $number !== ($old['phone_number_id'] ?? null) && EmbeddedSignup::takenElsewhere($tenant->id, 'phone_number_id', $number, true), 409, EmbeddedSignup::TAKEN);

        $real = in_array($validated['provider'], ['cloud', '360dialog'], true);
        $sameCloud = ($old['provider'] ?? null) === $validated['provider'];
        $token = trim((string) ($validated['token'] ?? '')) ?: ($sameCloud ? ($old['token'] ?? null) : null);
        $appSecret = trim((string) ($validated['app_secret'] ?? '')) ?: ($old['app_secret'] ?? null);
        $verify = trim((string) ($validated['verify_token'] ?? '')) ?: ($old['verify_token'] ?? Str::random(32));

        if ($validated['provider'] === '360dialog' && !$token) {
            throw ValidationException::withMessages(['token' => 'Pega la clave (API key) que te da 360dialog para tu número.']);
        }

        if ($validated['provider'] === 'cloud') {
            if (!$token) {
                throw ValidationException::withMessages(['token' => 'Pega el token de acceso que te da Meta.']);
            }

            if (!$appSecret && !$keep) {
                throw ValidationException::withMessages(['app_secret' => 'Pega la clave secreta de la aplicación (App Secret): con ella se comprueba que los avisos vienen de Meta.']);
            }
        }

        $templates = collect($validated['templates'] ?? [])->only($kinds)
            ->map(fn ($t) => ['name' => trim((string) ($t['name'] ?? '')), 'language' => trim((string) ($t['language'] ?? '')) ?: 'es'])
            ->filter(fn ($t) => $t['name'] !== '')->all();

        $settings = $real
            ? [
                'phone_number_id'     => trim((string) ($validated['phone_number_id'] ?? '')) ?: null,
                'business_account_id' => trim((string) ($validated['business_account_id'] ?? '')) ?: null,
                'display_phone'       => trim((string) ($validated['display_phone'] ?? '')) ?: null,
                'templates'           => $templates,
            ]
            : ['templates' => $templates];

        if ($keep) {
            $current = json_decode((string) WhatsApp::integration($tenant->id)->settings, true) ?: [];
            $settings = ['templates' => $templates] + $current;
        }

        $values = [
            'provider'    => $validated['provider'],
            'mode'        => $real ? 'production' : 'simulated',
            'status'      => 'active',
            'settings'    => json_encode($settings),
            'credentials' => Crypt::encryptString(json_encode(array_filter([
                'token'        => $real ? $token : null,
                'app_secret'   => $appSecret,
                'verify_token' => $verify,
            ]))),
        ];

        if ($keep) {
            unset($values['credentials']);
        }

        $current = WhatsApp::integration($tenant->id);

        if ($current) {
            DB::table('tenant_integrations')->where('id', $current->id)->update($values + ['updated_at' => now()]);
        } else {
            DB::table('tenant_integrations')->insert($values + ['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'kind' => 'whatsapp', 'created_at' => now(), 'updated_at' => now()]);
        }

        $after = $this->audit(['provider' => $validated['provider']] + $settings);

        if (trim((string) ($validated['token'] ?? '')) !== '') {
            $after['whatsapp_token'] = 'Cambiado';
        }

        if (trim((string) ($validated['app_secret'] ?? '')) !== '') {
            $after['whatsapp_app_secret'] = 'Cambiada';
        }

        [$from, $to] = Audit::changed($this->audit($old), $after);

        if ($to) {
            Audit::log($request, 'settings.changed', ['tenant' => $tenant->id, 'entity_type' => 'settings', 'entity_label' => 'WhatsApp', 'before' => $from, 'after' => $to]);
        }

        return response()->json($this->payload($request, $tenant));
    }

    private function audit(array $config): array
    {
        if (!$config) {
            return ['whatsapp_provider' => 'Sin conectar'];
        }

        return array_filter([
            'whatsapp_provider'  => ['cloud' => 'WhatsApp de Meta', '360dialog' => '360dialog'][$config['provider'] ?? ''] ?? 'Probar sin enviar',
            'whatsapp_number_id' => $config['phone_number_id'] ?? null,
            'whatsapp_account'   => $config['business_account_id'] ?? null,
            'whatsapp_phone'     => $config['display_phone'] ?? null,
            'whatsapp_templates' => !empty($config['templates']) ? collect($config['templates'])->map(fn ($t, $k) => (Messaging::KINDS[$k]['label'] ?? $k) . ': ' . $t['name'])->implode(', ') : null,
        ]);
    }

    public function remove(Request $request)
    {
        $this->canEdit($request);
        $tenant = $this->tenant($request);
        $old = WhatsApp::config($tenant->id);
        DB::table('tenant_integrations')->where('tenant_id', $tenant->id)->where('kind', 'whatsapp')->delete();
        EmbeddedSignup::unsubscribe($old ?? []);

        if ($old) {
            Audit::log($request, 'settings.changed', [
                'tenant' => $tenant->id, 'entity_type' => 'settings', 'entity_label' => 'WhatsApp',
                'before' => ['whatsapp_provider' => $this->audit($old)['whatsapp_provider']], 'after' => ['whatsapp_provider' => 'Sin conectar'],
            ]);
        }

        return response()->json($this->payload($request, $tenant));
    }

    public function test(Request $request)
    {
        $this->canEdit($request);
        $tenant = $this->tenant($request);
        $to = $request->validate(['to' => 'nullable|string|max:30|regex:/^[0-9+\s()-]+$/'], ['to.regex' => 'Escribe el celular solo con números.'])['to'] ?? null;
        $config = WhatsApp::config($tenant->id);

        if (!$config) {
            throw ValidationException::withMessages(['to' => 'Primero guarda los datos de WhatsApp.']);
        }

        $provider = WhatsApp::provider($config);
        $result = $provider->check($config);

        if ($result['ok'] && $provider instanceof \App\Support\WhatsApp\DialogProvider) {
            $hook = $provider->registerWebhook($config, rtrim((string) config('app.url'), '/') . '/api/webhooks/whatsapp/' . $tenant->id);
            $result = ['ok' => $hook['ok'], 'message' => $result['message'] . ' ' . $hook['message']] + $result;
        }

        if ($result['ok'] && $to) {
            $phone = WhatsApp::phone($to);

            if ($phone === '') {
                throw ValidationException::withMessages(['to' => 'Ese celular no es válido.']);
            }

            try {
                [$name, $language] = \App\Support\WhatsAppTemplates::forTest($tenant->id);
                $sent = $provider->sendTemplate($config, $phone, $name, $language, []);
                empty($sent['simulated']) && Account::testSent($tenant->id, $sent['id']);
                $result['message'] .= " Se envió la plantilla de prueba de Meta ({$name}) a {$phone}.";
            } catch (\Throwable $e) {
                $result = ['ok' => false, 'message' => $e instanceof \App\Support\WhatsApp\SendFailed ? $e->getMessage() : 'WhatsApp respondió con un error al enviar la prueba.'];
            }
        }

        \App\Support\IntegrationLog::write($tenant->id, 'whatsapp', $provider->key(), 'test', (bool) $result['ok'], $result['message']);

        if (!WhatsApp::simulated($config)) {
            $row = WhatsApp::integration($tenant->id);
            $settings = is_string($row->settings) ? (json_decode($row->settings, true) ?: []) : (array) $row->settings;
            $tested = ['test_ok' => (bool) $result['ok'], 'tested_at' => now()->toIso8601String(), 'test_message' => $result['message']];

            if (!empty($result['display']) && empty($settings['display_phone'])) {
                $tested['display_phone'] = $result['display'];
            }

            Account::change($tenant->id, $tested);
        }

        return response()->json(['ok' => $result['ok'], 'message' => $result['message']] + $this->payload($request, $tenant));
    }

    public function saveRules(Request $request)
    {
        $this->canEdit($request);
        $tenant = $this->tenant($request);

        $validated = $request->validate([
            'channel'           => ['required', Rule::in(WhatsApp::CHANNELS)],
            'consent'           => ['required', Rule::in(WhatsApp::CONSENT_MODES)],
            'assistant_enabled' => 'required|boolean',
            'blocked_words'     => 'nullable|string|max:3000',
            'assistant_can_book' => 'nullable|boolean',
            'assistant_handoff_minutes' => 'nullable|integer|min:1|max:120',
        ], [
            'assistant_handoff_minutes.min' => 'Los minutos para pasar a una persona van de 1 a 120.',
            'assistant_handoff_minutes.max' => 'Los minutos para pasar a una persona van de 1 a 120.',
        ]);

        $before = self::rules($tenant);
        $settings = $tenant->settings;
        abort_unless($settings, 422, 'Tu empresa aún no tiene su configuración creada.');
        $settings->rules = array_merge($settings->rules ?? [], [
            'whatsapp.channel'        => $validated['channel'],
            'whatsapp.consent'        => $validated['consent'],
            'assistant.enabled'       => (bool) $validated['assistant_enabled'],
            'assistant.blocked_words' => trim((string) ($validated['blocked_words'] ?? '')),
            'assistant.handoff_minutes' => isset($validated['assistant_handoff_minutes']) ? (int) $validated['assistant_handoff_minutes'] : (int) $before['assistant_handoff_minutes'],
            'assistant.can_book'      => array_key_exists('assistant_can_book', $validated) && $validated['assistant_can_book'] !== null ? (bool) $validated['assistant_can_book'] : (bool) $before['assistant_can_book'],
        ]);
        $settings->save();

        $fresh = $tenant->fresh('settings');
        $label = fn (array $r) => [
            'whatsapp_channel'  => self::RULE_LABELS[$r['channel']],
            'whatsapp_consent'  => self::RULE_LABELS[$r['consent']],
            'assistant_enabled' => $r['assistant_enabled'] ? 'Encendido' : 'Apagado',
            'blocked_words'     => $r['blocked_words'],
            'assistant_can_book' => $r['assistant_can_book'] ? 'Puede reservar y cambiar citas' : 'Solo informa',
            'assistant_handoff_minutes' => $r['assistant_handoff_minutes'] . ' minutos',
        ];
        [$from, $to] = Audit::changed($label($before), $label(self::rules($fresh)));

        if ($to) {
            Audit::log($request, 'settings.changed', ['tenant' => $tenant->id, 'entity_type' => 'settings', 'entity_label' => 'WhatsApp y asistente', 'before' => $from, 'after' => $to]);
        }

        return response()->json($this->payload($request, $fresh));
    }

    private function find(Request $request, Tenant $tenant, string $id): object
    {
        return Visibility::find($tenant, $request->user(), $id);
    }

    public function conversations(Request $request)
    {
        $tenant = $this->tenant($request);
        $user = $request->user();
        $filters = $request->validate([
            'view'        => ['nullable', Rule::in(ConversationList::VIEWS)],
            'category_id' => 'nullable|uuid',
            'source'      => ['nullable', Rule::in(array_keys(Sources::LABELS))],
            'assigned_to' => 'nullable|uuid',
            'channel'     => ['nullable', Rule::in(array_keys(Sources::CHANNELS))],
            'q'           => 'nullable|string|max:80',
            'cursor'      => 'nullable|string|max:200',
        ]);

        return response()->json(ConversationList::page($tenant, $user, $filters) + [
            'status' => self::status($tenant),
            'meta'   => \App\Support\Meta\MetaInbox::connected($tenant->id),
            'can'    => ['reply' => $user->allows('messages.reply'), 'settings' => $user->allows('settings.edit'), 'edit' => $user->allows('messages.edit'), 'all' => $user->allows('messages.view'), 'sources' => $user->allows('reports.view')],
            'email'  => \App\Support\EmailInbox::status($tenant->id),
        ]);
    }

    public function thread(Request $request, Tenant $tenant, object $conversation): array
    {
        $customer = $conversation->customer_id ? DB::table('customers')->where('tenant_id', $tenant->id)->where('id', $conversation->customer_id)->first(['id', 'first_name', 'last_name', 'phone']) : null;
        $messages = DB::table('whatsapp_messages as w')->leftJoin('users as u', 'u.id', '=', 'w.sent_by')
            ->where('w.tenant_id', $tenant->id)->where('w.conversation_id', $conversation->id)
            ->orderByDesc('w.created_at')->orderByRaw("case when w.direction = 'in' then 1 else 0 end")->orderByDesc('w.id')->limit(500)->get(['w.*', 'u.first_name as by_first', 'u.last_name as by_last'])->reverse();
        $logs = DB::table('assistant_logs')->where('tenant_id', $tenant->id)->where('conversation_id', $conversation->id)->orderByDesc('created_at')->limit(50)->get();

        return [
            'conversation' => ConversationList::extras($tenant, collect([$conversation]))($conversation) + WhatsApp::presentConversation($conversation, $customer),
            'messages'     => $messages->map(fn ($m) => WhatsApp::presentMessage($m, trim("{$m->by_first} {$m->by_last}") ?: null))->values(),
            'assistant'    => $logs->map(fn ($l) => [
                'id'     => $l->id,
                'action' => $l->action,
                'label'  => Assistant::ACTION_LABELS[$l->action] ?? $l->action,
                'reason' => $l->reason,
                'at'     => Carbon::parse($l->created_at)->toIso8601String(),
            ])->values(),
            'notes'        => Notes::of($conversation, $request->user()),
            'profile'      => $this->profile($request, $tenant, $conversation),
            'team'         => $request->user()->allows('messages.reply') ? Visibility::team($tenant, Visibility::branchOf($conversation))->map(fn ($u) => ['id' => $u->id, 'name' => Person::name($u)])->values() : [],
            'consent'      => $conversation->customer_id ? (WhatsApp::revoked($conversation->customer_id) ? 'revoked' : (WhatsApp::consentAllows($tenant, $conversation->customer_id) ? 'ok' : 'missing')) : 'unknown',
            'status'       => self::status($tenant),
            'can'          => [
                'reply'     => $request->user()->allows('messages.reply'),
                'assign'    => $request->user()->allows('messages.edit'),
                'note'      => $request->user()->allows('messages.reply') && Visibility::inBranch($request->user(), Visibility::branchOf($conversation)),
                'assistant' => Assistant::enabled($tenant),
            ],
        ];
    }

    private function profile(Request $request, Tenant $tenant, object $conversation): ?array
    {
        $user = $request->user();

        if (!$conversation->customer_id || !$user->allows('customers.view')) {
            return null;
        }

        $customer = DB::table('customers')->where('tenant_id', $tenant->id)->where('id', $conversation->customer_id)->first(['code', 'phone']);
        $visits = fn () => DB::table('appointments')->where('tenant_id', $tenant->id)->where('customer_id', $conversation->customer_id);
        $last = $visits()->where('status', \App\Support\AppointmentFlow::COMPLETED)->max('starts_at');
        $next = $visits()->where('starts_at', '>=', now()->toIso8601String())->whereNotIn('status', [\App\Support\AppointmentFlow::CANCELLED, \App\Support\AppointmentFlow::COMPLETED])->min('starts_at');

        return [
            'id'         => $conversation->customer_id,
            'code'       => $customer->code ?? '',
            'phone'      => $customer->phone ?? null,
            'visits'     => $visits()->where('status', \App\Support\AppointmentFlow::COMPLETED)->count(),
            'last_visit' => $last ? Carbon::parse($last)->toIso8601String() : null,
            'next_visit' => $next ? Carbon::parse($next)->toIso8601String() : null,
            'spent'      => $user->allows('sales.view') ? \App\Support\CustomerProfile::money($tenant, $conversation->customer_id)['spent'] : null,
            'currency'   => \App\Support\Currency::of($tenant),
        ];
    }

    public function conversation(Request $request, string $conversation)
    {
        $tenant = $this->tenant($request);
        $row = $this->find($request, $tenant, $conversation);

        if ($row->unread > 0) {
            DB::table('whatsapp_conversations')->where('id', $row->id)->update(['unread' => 0]);
            $row->unread = 0;
        }

        return response()->json($this->thread($request, $tenant, $row));
    }

    public function reply(Request $request, string $conversation)
    {
        $tenant = $this->tenant($request);
        $row = $this->find($request, $tenant, $conversation);
        $body = $request->validate(['body' => 'required|string|max:4000'], ['body.required' => 'Escribe el mensaje.'])['body'];
        $sent = ($row->channel ?? 'whatsapp') === 'email'
            ? \App\Support\EmailInbox::reply($tenant, $row, $body, $request->user())
            : WhatsApp::reply($tenant, $row, $body, $request->user());
        $customer = $row->customer_id ? DB::table('customers')->where('id', $row->customer_id)->first(['first_name', 'last_name']) : null;

        Audit::log($request, 'whatsapp.replied', [
            'tenant'       => $tenant->id,
            'entity_type'  => 'whatsapp_conversation',
            'entity_id'    => $row->id,
            'entity_label' => $customer ? Person::name($customer) : ($row->phone ?: ($row->email ?? null)),
            'after'        => ['status' => WhatsApp::STATUS_LABELS[$sent->status] ?? $sent->status],
        ]);

        $payload = $this->thread($request, $tenant, DB::table('whatsapp_conversations')->where('id', $row->id)->first());

        if ($sent->status === 'failed') {
            return response()->json(['message' => $sent->error ?? 'No se pudo enviar.'] + $payload, 422);
        }

        return response()->json($payload);
    }

    public function startEmail(Request $request)
    {
        $tenant = $this->tenant($request);
        $data = $request->validate([
            'customer_id' => ['required', 'uuid'],
            'subject'     => 'required|string|max:200',
            'body'        => 'required|string|max:4000',
        ], [
            'customer_id.required' => 'Elige a quién le escribes.',
            'subject.required'     => 'Escribe el asunto.',
            'body.required'        => 'Escribe el mensaje.',
        ]);

        $row = \App\Support\EmailInbox::start($tenant, $data['customer_id'], trim($data['subject']), $data['body'], $request->user());

        Audit::log($request, 'whatsapp.replied', [
            'tenant'       => $tenant->id,
            'entity_type'  => 'whatsapp_conversation',
            'entity_id'    => $row->id,
            'entity_label' => $row->contact_name ?: $row->email,
            'after'        => ['status' => 'Correo enviado'],
        ]);

        return response()->json($this->thread($request, $tenant, $row));
    }

    public function sendFile(Request $request, string $conversation)
    {
        $tenant = $this->tenant($request);
        $row = $this->find($request, $tenant, $conversation);
        abort_if(in_array($row->channel, \App\Support\Meta\MetaInbox::CHANNELS, true), 422, 'Por Instagram y Messenger solo se responde con texto.');
        abort_if(($row->channel ?? 'whatsapp') === 'email', 422, 'Por correo todavía no se mandan archivos desde la bandeja: escribe el mensaje y adjunta el archivo desde tu correo.');
        $data = $request->validate([
            'file'    => 'required|file|max:5120|mimetypes:image/jpeg,image/png,application/pdf',
            'caption' => 'nullable|string|max:1000',
        ], [
            'file.required'  => 'Elige la foto o el PDF que quieres mandar.',
            'file.max'       => 'El archivo pesa demasiado: hasta 5 MB.',
            'file.mimetypes' => 'Por WhatsApp se pueden mandar fotos (JPG o PNG) y documentos PDF.',
        ]);

        $file = $data['file'];
        \App\Support\Uploads::assertFile($file, 'file');
        $mime = (string) $file->getMimeType();
        $path = $file->storeAs("whatsapp/{$tenant->id}", Str::uuid() . '.' . ($mime === 'application/pdf' ? 'pdf' : ($mime === 'image/png' ? 'png' : 'jpg')), \App\Support\Files::name());

        WhatsApp::sendFile($tenant, $row, $path, $mime, $file->getClientOriginalName() ?: basename($path), $data['caption'] ?? null, $request->user());

        Audit::log($request, 'whatsapp.replied', [
            'tenant'       => $tenant->id,
            'entity_type'  => 'whatsapp_conversation',
            'entity_id'    => $row->id,
            'entity_label' => $row->contact_name ?: $row->phone,
            'after'        => ['status' => 'Archivo enviado'],
        ]);

        return response()->json($this->thread($request, $tenant, DB::table('whatsapp_conversations')->where('id', $row->id)->first()));
    }

    public function media(Request $request, string $message)
    {
        $tenant = $this->tenant($request);
        $row = DB::table('whatsapp_messages')->where('tenant_id', $tenant->id)->where('id', $message)->first();
        abort_unless($row && $row->media_path && \App\Support\Files::disk()->exists($row->media_path), 404, 'Este archivo ya no está disponible.');
        $conversation = $this->find($request, $tenant, $row->conversation_id);

        $mime = strtolower(trim(explode(';', (string) $row->media_mime)[0]));
        $safe = in_array($mime, self::INLINE_MEDIA, true);

        return \App\Support\Files::serve($row->media_path, [
            'Content-Type'        => $safe ? $mime : 'application/octet-stream',
            'Content-Disposition' => ($safe ? 'inline' : 'attachment') . '; filename="' . addslashes($row->media_name ?: basename($row->media_path)) . '"',
            'X-Content-Type-Options' => 'nosniff',
            'X-Conversation'      => $conversation->id,
        ]);
    }

    public function templates(Request $request)
    {
        $this->canView($request);
        $tenant = $this->tenant($request);
        $config = WhatsApp::config($tenant->id);

        if (!$config) {
            return response()->json(['ok' => false, 'message' => 'Primero guarda los datos de WhatsApp.', 'templates' => []]);
        }


        $result = WhatsApp::simulated($config) ? ['ok' => true, 'message' => null] : \App\Support\WhatsAppTemplates::sync($tenant, $config);

        return response()->json([
            'ok'        => $result['ok'],
            'message'   => $result['message'],
            'templates' => \App\Support\WhatsAppTemplates::approved($tenant->id),
            'catalog'   => \App\Support\WhatsAppTemplates::list($tenant->id),
        ]);
    }

    public function submitTemplate(Request $request)
    {
        $this->canEdit($request);
        $tenant = $this->tenant($request);

        $data = $request->validate([
            'name'       => ['required', 'string', 'max:120', 'regex:/^[a-z0-9_]+$/'],
            'language'   => ['nullable', 'string', 'max:10', 'regex:/^[a-zA-Z_]+$/'],
            'category'   => ['required', Rule::in(array_keys(\App\Support\WhatsAppTemplates::CATEGORIES))],
            'body'       => 'required|string|min:10|max:1024',
            'examples'   => 'nullable|array|max:20',
            'examples.*' => 'nullable|string|max:200',
        ], [
            'name.required'     => 'Escribe el nombre de la plantilla.',
            'name.regex'        => 'El nombre va en minúsculas, con números y guion bajo, sin espacios (por ejemplo: recordatorio_cita).',
            'category.required' => 'Elige para qué es la plantilla.',
            'body.required'     => 'Escribe el texto de la plantilla.',
            'body.min'          => 'El texto es muy corto.',
            'body.max'          => 'El texto puede tener hasta 1024 caracteres.',
        ]);

        $row = \App\Support\WhatsAppTemplates::submit($tenant, $data, $request->user());

        Audit::log($request, 'settings.changed', [
            'tenant' => $tenant->id, 'entity_type' => 'settings', 'entity_label' => 'Plantilla de WhatsApp',
            'after'  => ['whatsapp_template' => "{$row->name} ({$row->language}): " . (\App\Support\WhatsAppTemplates::STATUS_LABELS[$row->status] ?? $row->status)],
        ]);

        return response()->json([
            'ok'        => true,
            'message'   => $row->status === 'APPROVED' ? 'Plantilla guardada y lista para usar.' : 'Plantilla enviada a revisión. Meta suele responder en minutos u horas; el estado se actualiza solo.',
            'template'  => \App\Support\WhatsAppTemplates::present($row),
            'templates' => \App\Support\WhatsAppTemplates::approved($tenant->id),
            'catalog'   => \App\Support\WhatsAppTemplates::list($tenant->id),
        ]);
    }

    public function resolve(Request $request, string $conversation)
    {
        $tenant = $this->tenant($request);
        $row = $this->find($request, $tenant, $conversation);

        if ($row->status !== 'needs_human') {
            throw ValidationException::withMessages(['conversation' => 'Esta conversación no estaba esperando a una persona.']);
        }

        DB::table('whatsapp_conversations')->where('id', $row->id)->update(['status' => 'open', 'handoff_reason' => null, 'handoff_at' => null, 'unread' => 0, 'updated_at' => now(), 'assistant_started_at' => null, 'handoff_summary' => null]);

        Audit::log($request, 'whatsapp.handled', [
            'tenant'       => $tenant->id,
            'entity_type'  => 'whatsapp_conversation',
            'entity_id'    => $row->id,
            'entity_label' => $row->contact_name ?: $row->phone,
            'before'       => ['status' => WhatsApp::CONVERSATION_LABELS['needs_human']],
            'after'        => ['status' => WhatsApp::CONVERSATION_LABELS['open']],
        ]);

        return response()->json($this->thread($request, $tenant, DB::table('whatsapp_conversations')->where('id', $row->id)->first()));
    }
}
