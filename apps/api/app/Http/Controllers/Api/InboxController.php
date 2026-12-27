<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenant;
use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Access;
use App\Support\Audit;
use App\Support\Inbox\Categories;
use App\Support\Inbox\InboxSettings;
use App\Support\Inbox\Notes;
use App\Support\Inbox\Refs;
use App\Support\Inbox\Share;
use App\Support\Inbox\SourceReport;
use App\Support\Inbox\Sources;
use App\Support\Inbox\Visibility;
use App\Support\Meta\MetaInbox;
use App\Support\Person;
use App\Support\WhatsApp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InboxController extends Controller
{
    use ResolvesTenant;

    private function log(Request $request, Tenant $tenant, string $action, ?object $conversation, array $before = [], array $after = []): void
    {
        Audit::log($request, $action, [
            'tenant'       => $tenant->id,
            'entity_type'  => $conversation ? 'whatsapp_conversation' : 'tenant',
            'entity_id'    => $conversation->id ?? $tenant->id,
            'entity_label' => $conversation ? ($conversation->contact_name ?: ($conversation->phone ?: ($conversation->email ?: 'Conversación'))) : 'Bandeja',
            'before'       => $before,
            'after'        => $after,
        ]);
    }

    public function update(Request $request, string $conversation)
    {
        $tenant = $this->currentTenant($request, 'settings');
        $user = $request->user();
        $row = Visibility::find($tenant, $user, $conversation);
        $data = $request->validate([
            'category_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('conversation_categories', 'id')->where('tenant_id', $tenant->id)->whereNull('archived_at')],
            'assigned_to' => ['sometimes', 'nullable', 'uuid'],
            'status'      => ['sometimes', Rule::in(['open', 'closed'])],
            'customer_id' => ['sometimes', 'uuid', Rule::exists('customers', 'id')->where('tenant_id', $tenant->id)->whereNull('deleted_at')],
        ], ['category_id.exists' => 'Esa categoría ya no existe.', 'customer_id.exists' => 'Esa persona ya no está registrada.']);

        if (array_key_exists('assigned_to', $data) && $data['assigned_to'] !== $row->assigned_to) {
            $self = $data['assigned_to'] === $user->id && !$row->assigned_to;
            abort_unless($self || $user->allows('messages.edit'), 403, 'Tu cuenta solo puede tomar conversaciones sin responsable. Para asignarlas a otra persona hace falta el permiso de cambiar mensajes.');
            $to = $data['assigned_to'] ? User::where('tenant_id', $tenant->id)->find($data['assigned_to']) : null;

            if ($data['assigned_to'] && (!$to || !Visibility::canAttend($to, Visibility::branchOf($row)))) {
                throw ValidationException::withMessages(['assigned_to' => 'Esa persona no puede responder esta conversación: revisa que esté activa, que pueda responder mensajes y que trabaje en la sede.']);
            }

            $before = $row->assigned_to ? User::where('tenant_id', $tenant->id)->find($row->assigned_to) : null;
            $done = DB::transaction(function () use ($tenant, $row, $to, $user, $self) {
                InboxSettings::lock('inbox:' . $tenant->id);

                return Share::assign($tenant, $row->id, $to, $user, null, $self);
            });

            if (!$done && $self) {
                throw ValidationException::withMessages(['assigned_to' => 'Otra persona tomó esta conversación hace un momento.']);
            }

            $this->log($request, $tenant, 'inbox.assigned', $row, ['assigned' => $before ? Person::name($before) : 'Sin responsable'], ['assigned' => $to ? Person::name($to) : 'Sin responsable']);
        }

        if (array_key_exists('category_id', $data) && ($data['category_id'] !== $row->category_id || $row->category_suggested)) {
            $names = DB::table('conversation_categories')->whereIn('id', array_filter([$row->category_id, $data['category_id']]))->pluck('name', 'id');
            $complaint = Categories::isComplaint($data['category_id']);
            DB::table('whatsapp_conversations')->where('id', $row->id)->update(['category_id' => $data['category_id'], 'category_suggested' => false, 'updated_at' => now()]
                + ($complaint && $row->status === 'open' ? ['status' => 'needs_human', 'handoff_reason' => 'Es un reclamo: responde una persona.', 'handoff_at' => now()] : []));
            $this->log($request, $tenant, 'inbox.categorized', $row, ['category' => $names[$row->category_id] ?? 'Sin categoría'], ['category' => $names[$data['category_id']] ?? 'Sin categoría']);
        }

        if (isset($data['customer_id']) && $data['customer_id'] !== $row->customer_id) {
            abort_unless($user->allows('customers.view'), 403, 'Tu cuenta no puede unir esta conversación a una ficha.');

            if ($row->customer_id) {
                throw ValidationException::withMessages(['customer_id' => 'Esta conversación ya está unida a una ficha.']);
            }

            DB::table('whatsapp_conversations')->where('id', $row->id)->update(['customer_id' => $data['customer_id'], 'updated_at' => now()]);
            Sources::fillHeardFrom($tenant->id, $data['customer_id'], (string) $row->source);
            $this->log($request, $tenant, 'inbox.linked', $row);
        }

        if (isset($data['status']) && $data['status'] !== $row->status && !($data['status'] === 'open' && $row->status === 'needs_human')) {
            DB::table('whatsapp_conversations')->where('id', $row->id)->update($data['status'] === 'closed'
                ? ['status' => 'closed', 'unread' => 0, 'handoff_reason' => null, 'handoff_at' => null, 'handoff_summary' => null, 'assistant_started_at' => null, 'updated_at' => now()]
                : ['status' => 'open', 'updated_at' => now()]);
            Notes::event($row, Person::name($user) . ($data['status'] === 'closed' ? ' cerró la conversación.' : ' volvió a abrir la conversación.'), $user);
            $this->log($request, $tenant, $data['status'] === 'closed' ? 'inbox.closed' : 'inbox.reopened', $row);
        }

        $fresh = DB::table('whatsapp_conversations')->where('id', $row->id)->first();

        return response()->json(app(WhatsAppController::class)->thread($request, $tenant, $fresh));
    }

    public function note(Request $request, string $conversation)
    {
        $tenant = $this->currentTenant($request);
        $row = Visibility::find($tenant, $request->user(), $conversation);
        $body = $request->validate(['body' => 'required|string|max:2000'], ['body.required' => 'Escribe la nota.', 'body.max' => 'La nota es muy larga: hasta 2,000 letras.'])['body'];
        abort_unless(Visibility::inBranch($request->user(), Visibility::branchOf($row)), 403, 'Esta conversación es de otra sede: no puedes dejar notas aquí.');
        $note = Notes::add($row, $body, $request->user());
        $this->log($request, $tenant, 'inbox.noted', $row);

        return response()->json(Notes::present($note, Person::name($request->user())), 201);
    }

    public function assistant(Request $request, string $conversation)
    {
        $tenant = $this->currentTenant($request, 'settings');
        $row = Visibility::find($tenant, $request->user(), $conversation);

        if (!\App\Support\Assistant::enabled($tenant)) {
            throw ValidationException::withMessages(['conversation' => 'La recepcionista con IA está apagada.']);
        }

        if (Categories::isComplaint($row->category_id)) {
            throw ValidationException::withMessages(['conversation' => 'Es un reclamo: lo responde una persona. Cambia la categoría si no lo es.']);
        }

        DB::table('whatsapp_conversations')->where('id', $row->id)->update(['status' => 'open', 'handoff_reason' => null, 'handoff_at' => null, 'handoff_summary' => null, 'assistant_started_at' => null, 'updated_at' => now()]);
        Notes::event($row, Person::name($request->user()) . ' pidió que siga la recepcionista con IA. Responderá desde el próximo mensaje.', $request->user());
        $this->log($request, $tenant, 'inbox.assistant', $row);

        return response()->json(app(WhatsAppController::class)->thread($request, $tenant, DB::table('whatsapp_conversations')->where('id', $row->id)->first()));
    }

    private function present(Tenant $tenant, User $user): array
    {
        $rules = DB::table('conversation_rules')->where('tenant_id', $tenant->id)->orderBy('position')->get();

        return [
            'categories'    => Categories::active($tenant->id)->map(fn ($c) => Categories::present($c))->values(),
            'quick_replies' => DB::table('quick_replies')->where('tenant_id', $tenant->id)->orderBy('shortcut')->get(['shortcut', 'body']),
            'rules'         => $rules->map(fn ($r) => ['match_field' => $r->match_field, 'match_value' => $r->match_value, 'assign_to' => $r->assign_to])->values(),
            'share'         => InboxSettings::share($tenant->id),
            'shares'        => collect(InboxSettings::SHARES)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'sources'       => collect(Sources::LABELS)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'channels'      => collect(Sources::CHANNELS)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'team'          => Visibility::team($tenant)->map(fn (User $u) => ['id' => $u->id, 'name' => Person::name($u)])->values(),
            'colors'        => array_values(array_unique([...array_column((array) config('inbox.categories'), 'color'), (string) config('inbox.default_color')])),
            'limits'        => ['categories' => (int) config('inbox.max_categories'), 'quick_replies' => (int) config('inbox.max_quick_replies'), 'rules' => (int) config('inbox.max_rules')],
            'links'         => $user->allows('messages.edit') ? ['microsite' => Refs::link($tenant, 'microsite'), 'qr' => Refs::link($tenant, 'qr')] : ['microsite' => null, 'qr' => null],
            'can_edit'      => $user->allows('messages.edit'),
        ];
    }

    public function settings(Request $request)
    {
        return response()->json($this->present($this->currentTenant($request), $request->user()));
    }

    public function save(Request $request)
    {
        $tenant = $this->currentTenant($request);
        $data = $request->validate([
            'categories'                 => 'present|array|max:' . config('inbox.max_categories'),
            'categories.*.id'            => 'nullable|string|max:60',
            'categories.*.name'          => 'required|string|max:40',
            'categories.*.color'         => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'quick_replies'              => 'present|array|max:' . config('inbox.max_quick_replies'),
            'quick_replies.*.shortcut'   => ['required', 'string', 'max:30', 'regex:/^\/?[a-z0-9_-]+$/', 'distinct'],
            'quick_replies.*.body'       => 'required|string|max:1000',
            'rules'                      => 'present|array|max:' . config('inbox.max_rules'),
            'rules.*.match_field'        => ['required', Rule::in(['source', 'category', 'channel'])],
            'rules.*.match_value'        => 'required|string|max:60',
            'rules.*.assign_to'          => 'nullable|uuid',
            'share'                      => ['required', Rule::in(array_keys(InboxSettings::SHARES))],
        ], [
            'categories.max'                    => 'Puedes tener hasta ' . config('inbox.max_categories') . ' categorías.',
            'categories.*.name.required'        => 'Ponle nombre a la categoría.',
            'categories.*.name.max'             => 'El nombre de la categoría es muy largo: hasta 40 letras.',
            'quick_replies.max'                 => 'Puedes tener hasta ' . config('inbox.max_quick_replies') . ' respuestas rápidas.',
            'quick_replies.*.shortcut.required' => 'Escribe el atajo, por ejemplo: horario.',
            'quick_replies.*.shortcut.regex'    => 'El atajo va en minúsculas, sin espacios ni tildes.',
            'quick_replies.*.shortcut.distinct' => 'Hay dos respuestas con el mismo atajo.',
            'quick_replies.*.body.required'     => 'Escribe el texto de la respuesta rápida.',
            'rules.*.match_value.required'      => 'Completa la regla de reparto.',
        ]);
        $quick = collect($data['quick_replies'])->map(fn ($q) => ['shortcut' => ltrim($q['shortcut'], '/'), 'body' => trim($q['body'])]);

        if ($quick->pluck('shortcut')->duplicates()->isNotEmpty()) {
            throw ValidationException::withMessages(['quick_replies' => 'Hay dos respuestas con el mismo atajo.']);
        }

        DB::transaction(function () use ($tenant, $data, $quick) {
            InboxSettings::lock('inbox-settings:' . $tenant->id);
            $before = DB::table('conversation_rules')->where('tenant_id', $tenant->id)->pluck('assign_to')->filter()->all();
            $ids = Categories::save($tenant->id, $data['categories']);
            $team = User::where('tenant_id', $tenant->id)->where('status', 'active')->get()->filter(fn (User $u) => Visibility::canAttend($u, null))->pluck('id')->all();
            $values = ['source' => array_keys(Sources::LABELS), 'channel' => array_keys(Sources::CHANNELS), 'category' => array_values($ids)];
            $rules = [];

            foreach (array_values($data['rules']) as $position => $rule) {
                $value = $rule['match_field'] === 'category' ? ($ids[$rule['match_value']] ?? null) : $rule['match_value'];

                if (!in_array($value, $values[$rule['match_field']], true)) {
                    throw ValidationException::withMessages(["rules.{$position}.match_value" => 'Una regla usa una opción que ya no existe: cámbiala o quítala.']);
                }

                if (!empty($rule['assign_to']) && !in_array($rule['assign_to'], $team, true) && !in_array($rule['assign_to'], $before, true)) {
                    throw ValidationException::withMessages(["rules.{$position}.assign_to" => 'Esa persona no puede responder mensajes: elige a otra.']);
                }

                $rules[] = ['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'position' => $position, 'match_field' => $rule['match_field'], 'match_value' => $value, 'assign_to' => ($rule['assign_to'] ?? null) ?: null, 'created_at' => now(), 'updated_at' => now()];
            }

            DB::table('conversation_rules')->where('tenant_id', $tenant->id)->delete();
            DB::table('conversation_rules')->insert($rules);
            DB::table('quick_replies')->where('tenant_id', $tenant->id)->delete();
            DB::table('quick_replies')->insert($quick->map(fn ($q) => $q + ['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'created_at' => now(), 'updated_at' => now()])->all());
            InboxSettings::put($tenant->id, ['inbox.share' => $data['share']]);
        });

        $this->log($request, $tenant, 'inbox.settings', null, [], ['share' => InboxSettings::SHARES[$data['share']], 'categories' => count($data['categories']), 'quick_replies' => $quick->count(), 'rules' => count($data['rules'])]);

        return response()->json($this->present($tenant, $request->user()));
    }

    public function sources(Request $request)
    {
        $tenant = $this->currentTenant($request, 'settings');

        return response()->json(SourceReport::build($tenant, $request->user(), (string) $request->query('period', 'month')));
    }

    public function spend(Request $request)
    {
        $tenant = $this->currentTenant($request);
        abort_unless($request->user()->allows('reports.money'), 403, Access::denial('reports.money', $tenant));
        $data = $request->validate([
            'source' => ['required', Rule::in(array_keys(Sources::LABELS))],
            'month'  => ['required', 'date_format:Y-m'],
            'amount' => ['present', 'nullable', 'string', 'regex:/^\d{1,9}(\.\d{1,2})?$/'],
        ], ['amount.regex' => 'Escribe un monto válido, por ejemplo 150.00.', 'month.date_format' => 'Elige el mes.']);
        SourceReport::saveSpend($tenant, $data['source'], $data['month'], $data['amount'] ?? null);
        $this->log($request, $tenant, 'inbox.spend', null, [], ['source' => Sources::label($data['source']), 'month' => $data['month'], 'amount' => $data['amount'] ?? 'Sin inversión']);

        return response()->json(['ok' => true]);
    }

    public function meta(Request $request)
    {
        $tenant = $this->permittedTenant($request, 'settings.view');

        return response()->json(MetaInbox::present($tenant, $request->user()->allows('settings.edit')));
    }

    public function saveMeta(Request $request)
    {
        $tenant = $this->permittedTenant($request, 'settings.edit');
        $old = MetaInbox::config($tenant->id);
        $data = $request->validate([
            'page_id'      => ['required', 'string', 'regex:/^\d{5,40}$/'],
            'instagram_id' => ['nullable', 'string', 'regex:/^\d{5,40}$/'],
            'token'        => [blank($old['token'] ?? null) ? 'required' : 'nullable', 'string', 'max:1000'],
            'app_secret'   => [blank($old['app_secret'] ?? null) ? 'required' : 'nullable', 'string', 'max:200'],
        ], [
            'page_id.required'    => 'Escribe el número de la página de Facebook.',
            'page_id.regex'       => 'El identificador de la página lleva solo números.',
            'instagram_id.regex'  => 'El identificador de Instagram lleva solo números.',
            'token.required'      => 'Pega el token de la página.',
            'app_secret.required' => 'Pega la clave secreta de la app: sin ella no se puede comprobar que los avisos vienen de Meta.',
        ]);
        MetaInbox::save($tenant, $data);
        $this->log($request, $tenant, 'inbox.meta_saved', null, [], ['page_id' => $data['page_id']]);

        return response()->json(MetaInbox::present($tenant, true));
    }

    public function removeMeta(Request $request)
    {
        $tenant = $this->permittedTenant($request, 'settings.edit');
        DB::table('tenant_integrations')->where('tenant_id', $tenant->id)->where('kind', MetaInbox::KIND)->delete();
        $this->log($request, $tenant, 'inbox.meta_removed', null);

        return response()->noContent();
    }

    public function testMeta(Request $request)
    {
        $tenant = $this->permittedTenant($request, 'settings.edit');

        if (!MetaInbox::connected($tenant->id)) {
            throw ValidationException::withMessages(['page_id' => 'Guarda primero la página, el token y la clave secreta.']);
        }

        MetaInbox::test($tenant);

        return response()->json(MetaInbox::present($tenant, true));
    }
}
