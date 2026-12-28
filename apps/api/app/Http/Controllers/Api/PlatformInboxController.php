<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Support\Audit;
use App\Support\Inbox\InboxSettings;
use App\Support\Inbox\Notes as NoteView;
use App\Support\LeadCrm;
use App\Support\Person;
use App\Support\PlatformHome;
use App\Support\PlatformInbox\Contacts;
use App\Support\PlatformInbox\Conversations;
use App\Support\PlatformInbox\Inbound;
use App\Support\PlatformInbox\MetaPage;
use App\Support\PlatformInbox\Notes;
use App\Support\PlatformInbox\Replies;
use App\Support\PlatformInbox\ReplySuggester;
use App\Support\PlatformInbox\Settings;
use App\Support\PlatformInbox\Share;
use App\Support\PlatformWhatsApp;
use App\Support\WebSite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PlatformInboxController extends Controller
{
    private function log(Request $request, string $action, ?object $row, array $before = [], array $after = []): void
    {
        Audit::log($request, $action, [
            'entity_type'  => $row ? 'platform_conversation' : null,
            'entity_id'    => $row?->id,
            'entity_label' => $row ? 'Conversación de ' . Conversations::channel($row->channel) : 'Bandeja de la plataforma',
            'before'       => $before,
            'after'        => $after,
        ]);
        PlatformHome::forget();
    }

    public function index(Request $request)
    {
        $filters = $request->validate([
            'view'        => ['nullable', Rule::in(Conversations::VIEWS)],
            'channel'     => ['nullable', Rule::in(array_keys(Settings::CHANNELS))],
            'category'    => 'nullable|string|max:30',
            'source'      => ['nullable', Rule::in(Settings::SOURCES)],
            'assigned_to' => 'nullable|uuid',
            'q'           => 'nullable|string|max:100',
            'cursor'      => 'nullable|string|max:300',
        ]);

        return response()->json(Conversations::page($request->user()->id, $filters) + ['settings' => Settings::present($request->user())]);
    }

    public function waiting()
    {
        return response()->json(Conversations::waiting());
    }

    public function options()
    {
        return response()->json([
            'whatsapp'  => PlatformWhatsApp::enabled(),
            'templates' => collect(PlatformWhatsApp::catalog())->where('status', 'APPROVED')
                ->map(fn ($t) => ['name' => $t['name'], 'language' => $t['language'], 'body' => $t['body'] ?? '', 'params' => (int) ($t['params'] ?? 0)])->values()->all(),
            'business_types' => array_map(fn ($type) => ['value' => $type['slug'], 'label' => $type['name']], WebSite::businessTypes()),
        ]);
    }

    public function show(string $thread)
    {
        $row = Conversations::find($thread);
        DB::table('platform_conversations')->where('id', $row->id)->where('unread', '>', 0)->update(['unread' => 0]);

        return response()->json(Conversations::thread(Conversations::row($row->id)));
    }

    public function update(Request $request, string $thread)
    {
        $row = Conversations::find($thread);
        $user = $request->user();
        $data = $request->validate([
            'status'      => ['sometimes', Rule::in(['open', 'closed'])],
            'assigned_to' => 'sometimes|nullable|uuid',
            'ai_enabled'  => 'sometimes|boolean',
            'category'    => ['sometimes', 'nullable', 'string', Rule::in(array_column(Settings::active(), 'id'))],
            'lead_id'     => 'sometimes|uuid',
            'tenant_ref'  => 'sometimes|uuid',
        ], ['category.in' => 'Esa categoría ya no existe.']);

        if (array_key_exists('assigned_to', $data) && $data['assigned_to'] !== $row->assigned_to) {
            $this->assign($request, $row, $data['assigned_to']);
        }

        if (array_key_exists('category', $data) && ($data['category'] !== $row->category || $row->category_suggested)) {
            DB::table('platform_conversations')->where('id', $row->id)->update(['category' => $data['category'], 'category_suggested' => false, 'updated_at' => now()]);

            if (Settings::isComplaint($data['category'])) {
                Inbound::complaint($row);
            }

            $this->log($request, 'platform.inbox_categorized', $row, ['category' => Settings::category($row->category)['name'] ?? 'Sin categoría'], ['category' => Settings::category($data['category'])['name'] ?? 'Sin categoría']);
        }

        if (isset($data['ai_enabled']) && $data['ai_enabled'] !== (bool) $row->ai_enabled) {
            if ($data['ai_enabled'] && Settings::isComplaint(Conversations::row($row->id)->category)) {
                throw ValidationException::withMessages(['ai_enabled' => 'Es un reclamo: lo responde una persona. Cambia la categoría si no lo es.']);
            }

            DB::table('platform_conversations')->where('id', $row->id)->update(['ai_enabled' => $data['ai_enabled'], 'updated_at' => now()]);
        }

        if (isset($data['lead_id']) || isset($data['tenant_ref'])) {
            if ($row->lead_id || $row->tenant_ref) {
                throw ValidationException::withMessages(['lead_id' => 'Esta conversación ya está unida a una ficha.']);
            }

            Contacts::choose($row, $data['lead_id'] ?? null, $data['tenant_ref'] ?? null, $user);
            $this->log($request, 'platform.inbox_linked', $row);
        }

        if (isset($data['status']) && $data['status'] !== $row->status && !($data['status'] === 'open' && $row->status === 'needs_human')) {
            $closes = $data['status'] === 'closed';
            DB::table('platform_conversations')->where('id', $row->id)->update(['status' => $data['status'], 'updated_at' => now()] + ($closes ? ['unread' => 0, 'handoff_reason' => null] : []));
            Notes::event($row->id, Person::name($user) . ($closes ? ' cerró la conversación.' : ' volvió a abrir la conversación.'), $user);
            $this->log($request, $closes ? 'platform.inbox_closed' : 'platform.inbox_reopened', $row);
        }

        return response()->json(Conversations::thread(Conversations::row($row->id)));
    }

    private function assign(Request $request, object $row, ?string $to): void
    {
        $user = $request->user();
        $person = $to ? LeadCrm::team()->firstWhere('id', $to) : null;

        if ($to && !$person) {
            throw ValidationException::withMessages(['assigned_to' => 'Esa persona ya no es parte del equipo.']);
        }

        $self = $to === $user->id && !$row->assigned_to;
        $done = DB::transaction(function () use ($row, $person, $user, $self) {
            InboxSettings::lock(Settings::LOCK);

            return Share::assign($row, $person, $user, null, $self);
        });

        if (!$done && $self) {
            throw ValidationException::withMessages(['assigned_to' => 'Otra persona tomó esta conversación hace un momento.']);
        }

        $before = $row->assigned_to ? User::find($row->assigned_to) : null;
        $this->log($request, 'platform.inbox_assigned', $row, ['assigned' => $before ? Person::name($before) : 'Sin responsable'], ['assigned' => $person ? Person::name($person) : 'Sin responsable']);
    }

    public function reply(Request $request, string $thread)
    {
        $row = Conversations::find($thread);
        $data = $request->validate([
            'body'              => 'nullable|string|max:4000',
            'template'          => 'nullable|array',
            'template.name'     => 'required_with:template|string|max:120',
            'template.language' => 'nullable|string|max:10',
            'template.params'   => 'nullable|array|max:20',
            'template.params.*' => 'nullable|string|max:300',
        ]);
        $message = Replies::send($row, $data['body'] ?? null, $data['template'] ?? null, $request->user());
        $this->log($request, 'platform.inbox_replied', $row, [], ['result' => Conversations::MESSAGE_STATUSES[$message->status] ?? $message->status]);

        return response()->json(Conversations::thread(Conversations::row($row->id)) + ['sent' => $message->status !== 'failed', 'message' => $message->status === 'failed' ? $message->error : 'Mensaje enviado.'], 201);
    }

    public function suggestion(string $thread)
    {
        $row = Conversations::find($thread);

        if (!Settings::ai()) {
            throw ValidationException::withMessages(['ai' => 'Las respuestas con IA están apagadas. Un administrador las enciende en «Categorías y reparto».']);
        }

        return response()->json(ReplySuggester::suggest($row));
    }

    public function lead(Request $request, string $thread)
    {
        $row = Conversations::find($thread);
        abort_if($row->lead_id !== null, 409, 'Esta conversación ya está en el CRM.');
        $data = $request->validate([
            'name'          => 'required|string|min:2|max:150',
            'phone'         => 'nullable|string|min:6|max:30',
            'email'         => 'nullable|email|max:190',
            'business'      => 'nullable|string|max:150',
            'business_type' => 'nullable|string|max:50|exists:business_types,slug',
        ], ['name.required' => 'Escribe el nombre.']);

        if (blank($row->phone) && blank($data['phone'] ?? null) && blank($data['email'] ?? null) && blank($row->email)) {
            throw ValidationException::withMessages(['phone' => 'Pídele un WhatsApp o un correo: sin uno de los dos no se puede dar seguimiento.']);
        }

        $id = DB::transaction(function () use ($row, $data, $request) {
            $locked = DB::table('platform_conversations')->where('id', $row->id)->lockForUpdate()->first();
            abort_if($locked->lead_id !== null, 409, 'Esta conversación ya está en el CRM.');

            return Contacts::toCrm($locked, $data, $request->user());
        });
        $this->log($request, 'platform.inbox_to_crm', $row);

        return response()->json(['lead_id' => $id] + Conversations::thread(Conversations::row($row->id)), 201);
    }

    public function note(Request $request, string $thread)
    {
        $row = Conversations::find($thread);
        $body = $request->validate(['body' => 'required|string|max:2000'], ['body.required' => 'Escribe la nota.', 'body.max' => 'La nota es muy larga: hasta 2,000 letras.'])['body'];
        $note = Notes::add($row->id, 'note', $body, $request->user());
        $this->log($request, 'platform.inbox_noted', $row);

        return response()->json(NoteView::present($note, Person::name($request->user())), 201);
    }

    public function settings(Request $request)
    {
        return response()->json(Settings::present($request->user()));
    }

    public function saveSettings(Request $request)
    {
        $data = $request->validate([
            'categories'                 => 'required|array|min:1|max:' . (int) config('inbox.max_categories'),
            'categories.*.id'            => 'nullable|string|max:30',
            'categories.*.name'          => 'required|string|max:40',
            'categories.*.color'         => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'quick_replies'              => 'present|array|max:' . (int) config('inbox.max_quick_replies'),
            'quick_replies.*.shortcut'   => ['required', 'string', 'max:30', 'regex:/^\/?[a-z0-9_-]+$/'],
            'quick_replies.*.body'       => 'required|string|max:2000',
            'rules'                      => 'present|array|max:' . (int) config('inbox.max_rules'),
            'rules.*.match_field'        => 'required|in:source,category,channel',
            'rules.*.match_value'        => 'required|string|max:60',
            'rules.*.assign_to'          => 'nullable|uuid',
            'share'                      => ['required', Rule::in(array_keys(InboxSettings::SHARES))],
        ], [
            'categories.min'                 => 'Deja al menos una categoría.',
            'categories.max'                 => 'Puedes tener hasta ' . config('inbox.max_categories') . ' categorías.',
            'categories.*.name.required'     => 'Escribe el nombre de cada categoría.',
            'quick_replies.max'              => 'Puedes tener hasta ' . config('inbox.max_quick_replies') . ' respuestas rápidas.',
            'quick_replies.*.shortcut.regex' => 'El atajo va en minúsculas, sin espacios ni tildes.',
            'quick_replies.*.body.required'  => 'Escribe el texto de cada respuesta rápida.',
        ]);
        Settings::save($data);
        $this->log($request, 'platform.inbox_settings', null, [], ['categories' => count($data['categories']), 'rules' => count($data['rules']), 'quick_replies' => count($data['quick_replies']), 'share' => InboxSettings::SHARES[$data['share']]]);

        return response()->json(Settings::present($request->user()));
    }

    public function switches(Request $request)
    {
        $data = $request->validate(['ai' => 'sometimes|boolean', 'sending' => 'sometimes|boolean']);

        if (($data['ai'] ?? false) && !ReplySuggester::ready()) {
            throw ValidationException::withMessages(['ai' => 'Primero conecta la inteligencia artificial en Configuración.']);
        }

        $before = ['ai' => Settings::ai(), 'sending' => Settings::sending()];

        if (isset($data['ai'])) {
            Settings::put(['ai' => $data['ai']]);
        }

        if (isset($data['sending'])) {
            PlatformSetting::put([Settings::SENDING => $data['sending']]);
        }

        $words = fn (array $values) => array_map(fn ($on) => $on ? 'Encendido' : 'Apagado', $values);
        $this->log($request, 'platform.inbox_switches', null, $words(array_intersect_key($before, $data)), $words($data));

        return response()->json(Settings::present($request->user()));
    }

    public function channels()
    {
        $config = PlatformWhatsApp::config();

        return response()->json([
            'whatsapp' => [
                'enabled'  => PlatformWhatsApp::enabled(),
                'receives' => PlatformWhatsApp::enabled() && ($config['provider'] ?? '') === 'cloud' && \App\Support\MetaApp::signingReady(),
                'phone'    => $config['display_phone'] ?? null,
                'provider' => PlatformWhatsApp::PROVIDERS[$config['provider'] ?? ''] ?? null,
            ],
            'meta'     => MetaPage::present(),
            'web'      => ['enabled' => (bool) WebSite::settings()['chat_enabled']],
        ])->header('Cache-Control', 'no-store');
    }

    public function saveMeta(Request $request)
    {
        $data = $request->validate([
            'page_id'      => ['required', 'string', 'max:40', 'regex:/^\d+$/'],
            'instagram_id' => ['nullable', 'string', 'max:40', 'regex:/^\d+$/'],
            'token'        => 'nullable|string|max:1000',
            'app_secret'   => 'nullable|string|max:255',
        ], ['page_id.required' => 'Escribe el número de la página.', 'page_id.regex' => 'El número de la página va solo con números.', 'instagram_id.regex' => 'El número de la cuenta de Instagram va solo con números.']);

        if (blank($data['token'] ?? null) && blank(MetaPage::config()['token'] ?? null)) {
            throw ValidationException::withMessages(['token' => 'Pega el token de la página.']);
        }

        $before = MetaPage::connected();
        MetaPage::save($data);
        \App\Models\AuditEvent::record($request, 'platform.integration_changed', null, [MetaPage::KIND => $before ? 'Configurada' : 'Sin configurar'], [MetaPage::KIND => 'Configurada']);

        return $this->channels();
    }

    public function testMeta()
    {
        MetaPage::test();

        return $this->channels();
    }

    public function removeMeta(Request $request)
    {
        MetaPage::remove();
        \App\Models\AuditEvent::record($request, 'platform.integration_changed', null, [MetaPage::KIND => 'Configurada'], [MetaPage::KIND => 'Quitada']);

        return $this->channels();
    }
}
