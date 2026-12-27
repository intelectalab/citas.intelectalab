<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PlatformSetting;
use App\Support\Audit;
use App\Support\DataExports;
use App\Support\DemoRequests;
use App\Support\LeadActivity;
use App\Support\LeadCrm;
use App\Support\LeadProposals;
use App\Support\LeadTasks;
use App\Support\PlatformMail;
use App\Support\PlatformWhatsApp;
use App\Support\WebLeads;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PlatformLeadController extends Controller
{
    private function filters(Request $request, array $more = []): array
    {
        return $request->validate($more + [
            'q'             => 'nullable|string|max:100',
            'business_type' => 'nullable|string|max:50',
            'channel'       => 'nullable|string|max:80',
            'owner_id'      => ['nullable', 'string', 'regex:/^(none|[0-9a-f-]{36})$/i'],
            'due'           => 'nullable|in:today,late,none',
            'stage'         => ['nullable', Rule::in(array_keys(WebLeads::STAGES))],
            'coupon'        => 'nullable|boolean',
            'cursor'        => 'nullable|string|max:300',
        ]);
    }

    private function row(string $lead): object
    {
        return LeadCrm::find($lead) ?? abort(404, 'No encontramos a ese interesado.');
    }

    private function ownerRule(): array
    {
        return ['nullable', 'uuid', Rule::exists('users', 'id')->whereNull('tenant_id')->where('status', 'active')];
    }

    private function planRule(): array
    {
        return ['nullable', 'uuid', Rule::exists('saas_plans', 'id')];
    }

    private function log(Request $request, string $action, object $lead, array $more = []): void
    {
        Audit::log($request, $action, ['entity_type' => 'web_lead', 'entity_id' => $lead->id, 'entity_label' => $lead->name] + $more);
    }

    private function detail(string $lead, array $more = []): array
    {
        $activity = LeadActivity::list($lead);

        return $more + [
            'lead'        => LeadCrm::present($this->row($lead)),
            'events'      => $activity['items'],
            'next_cursor' => $activity['next_cursor'],
            'tasks'       => LeadTasks::forLead($lead),
            'proposals'   => LeadProposals::forLead($lead),
            'writing'     => [
                'whatsapp'  => PlatformWhatsApp::enabled(),
                'window'    => LeadCrm::windowOpen($lead),
                'email'     => PlatformMail::ready(),
                'product'   => PlatformMail::productName(),
                'templates' => collect(PlatformWhatsApp::catalog())->where('status', 'APPROVED')->map(fn ($t) => ['name' => $t['name'], 'language' => $t['language'], 'body' => $t['body'] ?? '', 'params' => (int) ($t['params'] ?? 0)])->values()->all(),
                'texts'     => array_values(LeadCrm::settings()['templates']),
            ],
        ];
    }

    public function index(Request $request)
    {
        $filters = $this->filters($request, [
            'view'     => 'nullable|in:board,list',
            'page'     => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:500',
            'sort'     => 'nullable|string|max:20',
            'dir'      => 'nullable|in:asc,desc',
        ]);

        if (($filters['view'] ?? 'board') === 'list') {
            return response()->json(LeadCrm::page($filters));
        }

        $stages = !empty($filters['stage']) ? [$filters['stage']] : array_keys(WebLeads::STAGES);
        $columns = array_map(fn ($stage) => LeadCrm::column($stage, $filters, !empty($filters['stage']) ? ($filters['cursor'] ?? null) : null), $stages);

        return response()->json(['ready' => true, 'columns' => $columns, 'summary' => LeadCrm::summary()] + LeadCrm::options());
    }

    public function show(string $lead)
    {
        return response()->json($this->detail($lead) + LeadCrm::options());
    }

    public function store(Request $request)
    {
        $values = $request->validate([
            'name'          => 'required|string|min:2|max:150',
            'phone'         => 'nullable|string|max:30|required_without:email',
            'email'         => 'nullable|email|max:190',
            'business'      => 'nullable|string|max:200',
            'business_type' => 'nullable|string|exists:business_types,slug',
            'professionals' => 'nullable|integer|min:1|max:1000',
            'heard_from'    => ['nullable', Rule::in(array_keys(WebLeads::HEARD_FROM))],
            'owner_id'      => $this->ownerRule(),
            'plan_id'       => $this->planRule(),
            'note'          => 'nullable|string|max:2000',
        ], ['phone.required_without' => 'Escribe al menos el celular o el correo.', 'owner_id.exists' => 'Esa persona ya no está activa en el equipo.']);

        $same = WebLeads::byPhone($values['phone'] ?? null, LeadCrm::OPEN);

        if ($same) {
            throw ValidationException::withMessages(['phone' => "Ese celular ya es de un interesado abierto: {$same->name}."]);
        }

        $id = WebLeads::create($values + ['source' => 'manual', 'stage' => 'new'], $request->user());
        Audit::log($request, 'web.lead_created', ['entity_type' => 'web_lead', 'entity_id' => $id, 'entity_label' => $values['name']]);

        return response()->json($this->detail($id), 201);
    }

    public function update(Request $request, string $lead)
    {
        $row = $this->row($lead);
        $values = $request->validate([
            'name'           => 'sometimes|required|string|min:2|max:150',
            'phone'          => 'sometimes|nullable|string|max:30',
            'email'          => 'sometimes|nullable|email|max:190',
            'business'       => 'sometimes|nullable|string|max:200',
            'business_type'  => 'sometimes|nullable|string|exists:business_types,slug',
            'professionals'  => 'sometimes|nullable|integer|min:1|max:1000',
            'owner_id'       => ['sometimes', ...$this->ownerRule()],
            'plan_id'        => ['sometimes', ...$this->planRule()],
            'monthly_value'  => 'sometimes|nullable|numeric|min:0|max:9999999',
            'demo_at'        => 'sometimes|nullable|date',
            'next_action'    => 'nullable|string|max:80|required_with:next_action_at',
            'next_action_at' => 'nullable|date|required_with:next_action',
        ], ['owner_id.exists' => 'Esa persona ya no está activa en el equipo.', 'name.required' => 'Escribe el nombre.', 'email.email' => 'Ese correo no es válido.']);

        $changes = array_diff_key($values, ['next_action' => 1, 'next_action_at' => 1, 'demo_at' => 1]);

        if (!(array_key_exists('phone', $changes) ? $changes['phone'] : $row->phone) && !(array_key_exists('email', $changes) ? $changes['email'] : $row->email)) {
            throw ValidationException::withMessages(['phone' => 'Deja al menos el celular o el correo.']);
        }

        if (isset($changes['email'])) {
            $changes['email'] = mb_strtolower(trim($changes['email']));
        }

        if ($row->paid_at) {
            unset($changes['plan_id'], $changes['monthly_value']);
        } elseif (!empty($changes['plan_id']) && !array_key_exists('monthly_value', $changes)) {
            $changes['monthly_value'] = DB::table('saas_plans')->where('id', $changes['plan_id'])->value('price_monthly');
        }

        DB::transaction(function () use ($request, $row, $values, $changes) {
            if ($changes) {
                DB::table('web_leads')->where('id', $row->id)->update($changes + ['updated_at' => now()]);
                [$before, $after] = Audit::changed(array_intersect_key((array) $row, $changes), $changes);

                if ($before || $after) {
                    $this->log($request, 'web.lead_updated', $row, ['before' => $before, 'after' => $after]);
                }

                if (!empty($changes['owner_id']) && $changes['owner_id'] !== $row->owner_id) {
                    DB::table('web_lead_tasks')->where('lead_id', $row->id)->whereNull('done_at')
                        ->where(fn ($q) => $q->whereNull('owner_id')->when($row->owner_id, fn ($w) => $w->orWhere('owner_id', $row->owner_id)))->update(['owner_id' => $changes['owner_id'], 'updated_at' => now()->toIso8601String()]);
                }
            }

            $owner = $changes['owner_id'] ?? $row->owner_id;

            if (!empty($values['next_action'])) {
                LeadTasks::create($row->id, $values['next_action'], Carbon::parse($values['next_action_at'], LeadCrm::ZONE), $owner, $request->user());
            }

            if (array_key_exists('demo_at', $values)) {
                $this->setDemo($request, $row, $values['demo_at'], $owner);
            }
        });

        return response()->json($this->detail($lead));
    }

    private function setDemo(Request $request, object $row, ?string $at, ?string $ownerId): void
    {
        $date = $at ? Carbon::parse($at, LeadCrm::ZONE) : null;
        $moves = $date && in_array($row->stage, ['new', 'contacted'], true);

        DB::table('web_leads')->where('id', $row->id)->update(['demo_at' => $date?->copy()->utc()->toIso8601String(), 'updated_at' => now()] + ($moves ? ['stage' => 'demo', 'stage_since' => now()] : []));

        if ($moves) {
            WebLeads::event($row->id, 'stage', $row->stage, 'demo', null, $request->user());
            $this->log($request, 'web.lead_stage', $row, ['before' => ['stage' => WebLeads::STAGES[$row->stage]], 'after' => ['stage' => WebLeads::STAGES['demo']]]);
        }

        LeadTasks::closeSystem($row->id, $date ? [LeadTasks::SET_DEMO, LeadTasks::CONFIRM_DEMO, LeadTasks::DO_DEMO] : [LeadTasks::DO_DEMO], $request->user());

        if ($date) {
            LeadTasks::create($row->id, LeadTasks::DO_DEMO, $date, $ownerId, null, false);
            WebLeads::event($row->id, 'task', null, null, 'Demostración para el ' . LeadTasks::when($date) . '.', $request->user());
        } elseif ($row->stage === 'demo') {
            LeadTasks::create($row->id, LeadTasks::SET_DEMO, LeadTasks::soon(), $ownerId, null, false);
        }
    }

    public function stage(Request $request, string $lead)
    {
        $row = $this->row($lead);
        $values = $request->validate([
            'stage'   => ['required', Rule::in(array_keys(WebLeads::STAGES))],
            'from'    => ['nullable', Rule::in(array_keys(WebLeads::STAGES))],
            'reason'  => 'nullable|string|max:200|required_if:stage,lost',
            'detail'  => 'nullable|string|max:500',
            'remind'  => 'boolean',
            'demo_at' => 'nullable|date',
        ], ['reason.required_if' => 'Elige por qué se perdió.']);
        $from = $values['from'] ?? $row->stage;
        $to = $values['stage'];

        if ($from !== $row->stage) {
            return $this->conflict($lead);
        }

        if ($to === $row->stage) {
            return response()->json($this->detail($lead));
        }

        if (in_array($to, ['trial', 'paid'], true) && !in_array($to, WebLeads::moves($row), true)) {
            throw ValidationException::withMessages(['stage' => 'Pasa solo a «En prueba» o «Pagó» cuando se registra y paga: así el embudo cuadra con las empresas reales.']);
        }

        if (!in_array($to, WebLeads::moves($row), true)) {
            throw ValidationException::withMessages(['stage' => $row->paid_at ? 'Este interesado ya pagó su plan: su etapa no se cambia a mano.' : 'Ya tiene su cuenta creada: su etapa cambia sola. Solo puedes marcarlo como perdido.']);
        }

        if ($to === 'lost' && !in_array($values['reason'], LeadCrm::settings()['lost_reasons'], true)) {
            throw ValidationException::withMessages(['reason' => 'Elige uno de los motivos de la lista.']);
        }

        $moved = DB::transaction(function () use ($request, $row, $values, $from, $to) {
            $changed = DB::table('web_leads')->where('id', $row->id)->where('stage', $from)
                ->update(['stage' => $to, 'stage_since' => now(), 'lost_reason' => $to === 'lost' ? $values['reason'] : null, 'updated_at' => now()]);

            if (!$changed) {
                return false;
            }

            $user = $request->user();
            $note = $to === 'lost' ? trim($values['reason'] . '. ' . ($values['detail'] ?? '')) : ($values['detail'] ?? null);
            WebLeads::event($row->id, 'stage', $from, $to, $note, $user);

            if ($to === 'lost') {
                LeadTasks::closeAll($row->id, $user);

                if ($values['remind'] ?? false) {
                    LeadTasks::create($row->id, LeadTasks::COME_BACK, LeadTasks::dayAt((int) LeadCrm::settings()['lost_reminder_days']), $row->owner_id ?? $user->id);
                }
            } elseif ($from === 'lost') {
                LeadTasks::closeSystem($row->id, [LeadTasks::COME_BACK], $user);
            }

            if ($to === 'demo') {
                if (!empty($values['demo_at'])) {
                    $this->setDemo($request, (object) (['stage' => 'demo'] + (array) $row), $values['demo_at'], $row->owner_id);
                } elseif (!$row->demo_at) {
                    LeadTasks::create($row->id, LeadTasks::SET_DEMO, LeadTasks::soon(), $row->owner_id ?? $user->id);
                }
            }

            return true;
        });

        if (!$moved) {
            return $this->conflict($lead);
        }

        $this->log($request, 'web.lead_stage', $row, ['before' => ['stage' => WebLeads::STAGES[$from]], 'after' => ['stage' => WebLeads::STAGES[$to]]]);

        return response()->json($this->detail($lead));
    }

    private function conflict(string $lead)
    {
        $now = LeadCrm::present($this->row($lead));

        return response()->json(['message' => "Otra persona ya movió a {$now['name']}: ahora está en «{$now['stage_label']}».", 'code' => 'STAGE_CHANGED', 'lead' => $now], 409);
    }

    public function note(Request $request, string $lead)
    {
        $row = $this->row($lead);
        $values = $request->validate(['body' => 'required|string|min:2|max:2000'], ['body.required' => 'Escribe la nota.']);
        LeadActivity::record($row, ['kind' => 'note'] + $values, $request->user());
        $this->log($request, 'web.lead_note', $row);

        return response()->json($this->detail($lead));
    }

    public function activity(Request $request, string $lead)
    {
        $this->row($lead);

        return response()->json(LeadActivity::list($lead, $request->validate(['cursor' => 'nullable|string|max:300'])['cursor'] ?? null));
    }

    public function record(Request $request, string $lead)
    {
        $row = $this->row($lead);
        $values = $request->validate([
            'kind'              => 'required|in:note,call,whatsapp,email',
            'body'              => 'nullable|string|max:2000',
            'subject'           => 'nullable|string|max:150',
            'answered'          => 'boolean',
            'manual'            => 'boolean',
            'template'          => 'nullable|array',
            'template.name'     => 'required_with:template|string|max:120',
            'template.language' => 'nullable|string|max:15',
            'template.params'   => 'nullable|array|max:10',
            'template.params.*' => 'required|string|max:300',
        ], ['template.params.*.required' => 'Completa todos los datos de la plantilla.']);
        $message = LeadActivity::record($row, $values, $request->user());
        $this->log($request, $values['kind'] === 'note' ? 'web.lead_note' : 'web.lead_contacted', $row, $values['kind'] === 'note' ? [] : ['after' => ['canal' => ['call' => 'Llamada', 'whatsapp' => 'WhatsApp', 'email' => 'Correo'][$values['kind']]]]);

        return response()->json($this->detail($lead, ['message' => $message]), 201);
    }

    public function tasks(string $lead)
    {
        $this->row($lead);

        return response()->json(['items' => LeadTasks::forLead($lead)]);
    }

    public function allTasks(Request $request)
    {
        return response()->json(LeadTasks::list($this->filters($request, ['due' => 'nullable|in:overdue,today,next,week,done'])));
    }

    private function taskRules(bool $partial): array
    {
        $need = $partial ? ['sometimes', 'required'] : ['required'];

        return [
            'title'    => [...$need, 'string', 'min:2', 'max:80'],
            'due_at'   => [...$need, 'date'],
            'owner_id' => ['sometimes', ...$this->ownerRule()],
        ];
    }

    private const TASK_MESSAGES = ['title.required' => 'Escribe qué sigue.', 'title.max' => 'Escríbelo en 80 letras o menos.', 'due_at.required' => 'Elige para cuándo.', 'owner_id.exists' => 'Esa persona ya no está activa en el equipo.'];

    public function storeTask(Request $request, string $lead)
    {
        $row = $this->row($lead);
        $values = $request->validate($this->taskRules(false), self::TASK_MESSAGES);
        $id = LeadTasks::create($lead, trim($values['title']), Carbon::parse($values['due_at'], LeadCrm::ZONE), $values['owner_id'] ?? $row->owner_id ?? $request->user()->id, $request->user());
        DB::table('web_leads')->where('id', $lead)->update(['updated_at' => now()]);
        $this->log($request, 'web.lead_task', $row, ['after' => ['tarea' => $values['title']]]);

        return response()->json(LeadTasks::present($this->task($id)), 201);
    }

    private function task(string $task): object
    {
        return LeadTasks::find($task) ?? abort(404, 'Esa tarea ya no existe.');
    }

    public function updateTask(Request $request, string $task)
    {
        $row = $this->task($task);
        $values = $request->validate($this->taskRules(true) + ['done' => 'sometimes|boolean'], self::TASK_MESSAGES);
        $changes = array_diff_key($values, ['done' => 1]);

        if (isset($changes['due_at'])) {
            $changes['due_at'] = Carbon::parse($changes['due_at'], LeadCrm::ZONE)->utc()->toIso8601String();
        }

        if (array_key_exists('done', $values) && $values['done'] !== (bool) $row->done_at) {
            $changes += ['done_at' => $values['done'] ? now()->toIso8601String() : null, 'done_by' => $values['done'] ? $request->user()->id : null];
            WebLeads::event($row->lead_id, 'task', null, null, ($values['done'] ? 'Tarea hecha: ' : 'Tarea abierta de nuevo: ') . $row->title, $request->user(), ['task_id' => $task]);
        }

        if ($changes) {
            DB::table('web_lead_tasks')->where('id', $task)->update($changes + ['updated_at' => now()->toIso8601String()]);
            DB::table('web_leads')->where('id', $row->lead_id)->update(['updated_at' => now()]);
            $this->log($request, 'web.lead_task', (object) ['id' => $row->lead_id, 'name' => $row->lead_name], ['after' => ['tarea' => $changes['title'] ?? $row->title, 'hecha' => array_key_exists('done', $values) ? ($values['done'] ? 'Sí' : 'No') : null]]);
        }

        return response()->json(LeadTasks::present($this->task($task)));
    }

    public function destroyTask(Request $request, string $task)
    {
        $row = $this->task($task);
        DB::table('web_lead_tasks')->where('id', $task)->delete();
        $this->log($request, 'web.lead_task', (object) ['id' => $row->lead_id, 'name' => $row->lead_name], ['before' => ['tarea' => $row->title], 'after' => ['tarea' => null]]);

        return response()->noContent();
    }

    public function proposals(string $lead)
    {
        $this->row($lead);

        return response()->json(['items' => LeadProposals::forLead($lead)]);
    }

    public function storeProposal(Request $request, string $lead)
    {
        $row = $this->row($lead);
        $values = $request->validate([
            'plan_id'     => 'required|uuid',
            'cycle'       => 'required|in:monthly,yearly',
            'coupon_code' => 'nullable|string|max:30',
            'channel'     => 'required_unless:preview,true|in:' . implode(',', array_keys(LeadProposals::CHANNELS)),
            'preview'     => 'boolean',
        ], ['plan_id.required' => 'Elige el plan.', 'cycle.required' => 'Elige cómo pagaría.']);

        if ($row->tenant_id) {
            throw ValidationException::withMessages(['plan_id' => 'Ya creó su cuenta: su plan se cambia desde su empresa.']);
        }

        if ($values['preview'] ?? false) {
            return response()->json(LeadProposals::presentQuote(LeadProposals::quote($values['plan_id'], $values['cycle'], $values['coupon_code'] ?? null), $values['cycle']));
        }

        $proposal = LeadProposals::create($row, $values, $request->user());
        $this->log($request, 'web.lead_proposal', $row, ['after' => ['plan' => $proposal['plan_name'], 'pago' => $values['cycle'] === 'yearly' ? 'Anual' : 'Mensual', 'primer_pago' => $proposal['amount']]]);

        return response()->json($proposal, 201);
    }

    public function results(Request $request)
    {
        $values = $request->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from']);

        return response()->json(LeadCrm::results($values['from'] ?? null, $values['to'] ?? null));
    }

    public function export(Request $request)
    {
        $filters = $this->filters($request, ['sort' => 'nullable|string|max:20', 'dir' => 'nullable|in:asc,desc']);
        $rows = LeadCrm::exportRows($filters);
        Audit::log($request, DataExportController::ACTION, [
            'entity_type'  => 'platform.leads',
            'entity_label' => 'Interesados',
            'after'        => ['title' => 'Interesados', 'format' => 'xlsx', 'scope' => 'filtered', 'rows' => count($rows), 'columns' => LeadCrm::EXPORT_HEADERS, 'filters' => array_keys(array_filter($filters))],
        ]);
        $file = DataExports::xlsx([['sheet' => 'Interesados', 'columns' => array_map(fn ($header) => ['header' => $header], LeadCrm::EXPORT_HEADERS), 'rows' => $rows]]);

        return response($file, 200, [
            'Content-Type'        => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="Interesados.xlsx"',
        ]);
    }

    private function settingsPayload(): array
    {
        return ['settings' => LeadCrm::settings(), 'recipients' => DemoRequests::recipients(), 'team' => LeadCrm::teamOptions(), 'channels' => ['whatsapp' => PlatformWhatsApp::enabled(), 'email' => PlatformMail::ready()]];
    }

    public function settings()
    {
        return response()->json($this->settingsPayload());
    }

    public function saveSettings(Request $request)
    {
        $values = $request->validate([
            'recipients'                  => 'sometimes|array',
            'recipients.mode'             => 'required_with:recipients|in:person,turns',
            'recipients.user_id'          => ['nullable', 'required_if:recipients.mode,person', 'uuid', Rule::exists('users', 'id')->whereNull('tenant_id')->where('status', 'active')],
            'recipients.whatsapp'         => 'required_with:recipients|boolean',
            'recipients.email'            => 'required_with:recipients|boolean',
            'settings'                    => 'sometimes|array',
            'settings.points'             => 'sometimes|array',
            'settings.points.*'           => 'integer|min:-100|max:100',
            'settings.team_min'           => 'sometimes|integer|min:1|max:1000',
            'settings.plan_min'           => 'sometimes|nullable|numeric|min:0|max:999999',
            'settings.idle_days'          => 'sometimes|integer|min:1|max:365',
            'settings.hot_from'           => 'sometimes|integer|min:1|max:500|gt:settings.warm_from',
            'settings.warm_from'          => 'required_with:settings.hot_from|integer|min:0|max:499',
            'settings.lost_reasons'       => 'sometimes|array|min:1|max:20',
            'settings.lost_reasons.*'     => 'required|string|min:2|max:80|distinct:ignore_case',
            'settings.lost_reminder_days' => 'sometimes|integer|min:1|max:365',
            'settings.proposal_days'      => 'sometimes|integer|min:1|max:90',
            'settings.proposal_task_days' => 'sometimes|integer|min:1|max:90',
            'settings.attention'          => 'sometimes|list|min:1|max:7',
            'settings.attention.*'        => 'array:day,from,to',
            'settings.attention.*.day'    => 'required|integer|between:1,7|distinct',
            'settings.attention.*.from'   => 'required|date_format:H:i',
            'settings.attention.*.to'     => 'required|date_format:H:i|after:settings.attention.*.from',
            'settings.demo_wait_hours'    => 'sometimes|integer|min:1|max:48',
            'settings.templates'          => 'sometimes|array|max:15',
            'settings.templates.*.name'   => 'required|string|max:60',
            'settings.templates.*.body'   => 'required|string|max:1000',
        ], [
            'recipients.user_id.required_if' => 'Elige a la persona que recibirá los pedidos.',
            'recipients.user_id.exists'      => 'Esa persona ya no está activa en el equipo.',
            'settings.hot_from.gt'           => 'El puntaje de «Caliente» debe ser mayor que el de «Tibio».',
            'settings.lost_reasons.min'      => 'Deja al menos un motivo.',
            'settings.lost_reasons.*.distinct' => 'Hay un motivo repetido.',
            'settings.attention.min'         => 'Deja al menos un día de atención.',
            'settings.attention.*.from.required' => 'Escribe la hora de apertura de cada día que atienden.',
            'settings.attention.*.to.required'   => 'Escribe la hora de cierre de cada día que atienden.',
            'settings.attention.*.to.after'      => 'La hora de cierre debe ser después de la de apertura.',
        ]);
        $before = ['recipients' => DemoRequests::recipients(), 'settings' => LeadCrm::settings()];
        $put = [];

        if (isset($values['recipients'])) {
            $chosen = $values['recipients'];

            if (!$chosen['whatsapp'] && !$chosen['email']) {
                throw ValidationException::withMessages(['recipients.email' => 'Elige al menos una forma de avisar: correo o WhatsApp.']);
            }

            $put['crm.demo_recipients'] = ['mode' => $chosen['mode'], 'user_id' => $chosen['mode'] === 'person' ? $chosen['user_id'] : null, 'whatsapp' => (bool) $chosen['whatsapp'], 'email' => (bool) $chosen['email']];
        }

        if (isset($values['settings'])) {
            $put['crm.settings'] = array_merge(LeadCrm::settings(), array_intersect_key($values['settings'], LeadCrm::DEFAULTS));
        }

        PlatformSetting::put($put);
        Audit::log($request, 'web.crm_settings', ['before' => array_intersect_key($before, $values), 'after' => array_intersect_key(['recipients' => DemoRequests::recipients(), 'settings' => LeadCrm::settings()], $values)]);

        return response()->json($this->settingsPayload());
    }
}
