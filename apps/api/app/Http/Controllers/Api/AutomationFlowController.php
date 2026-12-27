<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenant;
use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Support\AppointmentFlow;
use App\Support\Audit;
use App\Support\CustomerConditions;
use App\Support\CustomerProfile;
use App\Support\Flows\FlowCosts;
use App\Support\Flows\FlowEngine;
use App\Support\Flows\FlowRules;
use App\Support\Flows\FlowSteps;
use App\Support\Flows\FlowTest;
use App\Support\Flows\FlowTriggers;
use App\Support\Messaging;
use App\Support\Person;
use App\Support\Promotions;
use App\Support\WhatsApp;
use App\Support\WhatsAppTemplates;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AutomationFlowController extends Controller
{
    use ResolvesTenant;

    public const OFF = 'Las automatizaciones por pasos todavía no están disponibles.';

    private function tenant(Request $request): Tenant
    {
        abort_unless(FlowEngine::enabled(), 404, self::OFF);

        return $this->currentTenant($request, 'settings');
    }

    private function rule(Tenant $tenant, string $id): object
    {
        $rule = FlowRules::find($tenant, $id);
        abort_unless($rule && FlowTriggers::definition($rule->trigger_event), 404, 'No encontramos esa automatización.');

        return $rule;
    }

    public function options(Request $request)
    {
        $tenant = $this->tenant($request);
        $connected = WhatsApp::connected($tenant->id);
        $triggers = [...array_keys(FlowTriggers::CUSTOM), ...array_keys(FlowTriggers::BASE_ABOUT)];

        return response()->json([
            'triggers'   => FlowTriggers::catalog(),
            'step_types' => collect(FlowSteps::TYPES)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            'stops'      => collect(FlowSteps::STOPS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label, 'about' => ['confirmed' => 'appointment', 'slot_taken' => 'slot'][$key] ?? null])->values(),
            'conditions' => CustomerConditions::catalog($tenant),
            'variables'  => (object) collect($triggers)->mapWithKeys(fn ($key) => [$key => collect(FlowSteps::variables($key))->map(fn ($label, $name) => ['key' => $name, 'token' => "[{$name}]", 'label' => $label])->values()])->all(),
            'services'   => DB::table('services')->where('tenant_id', $tenant->id)->orderBy('name')->get(['id', 'name']),
            'tags'       => collect(CustomerProfile::tags($tenant->id))->map(fn ($tag) => ['id' => ((array) $tag)['id'], 'name' => ((array) $tag)['name']])->values(),
            'staff'      => DB::table('users')->where('tenant_id', $tenant->id)->where('status', 'active')->orderBy('first_name')->get(['id', 'first_name', 'last_name'])->map(fn ($u) => ['id' => $u->id, 'name' => Person::name($u)]),
            'coupons'    => DB::table('coupons')->where('tenant_id', $tenant->id)->orderBy('code')->get()->filter(fn ($c) => in_array(\App\Support\Coupons::state($c), ['valid', 'scheduled'], true))->map(fn ($c) => ['id' => $c->id, 'code' => $c->code, 'description' => $c->description])->values(),
            'templates'  => $connected ? WhatsAppTemplates::approved($tenant->id) : [],
            'whatsapp'   => $connected,
            'email'      => Messaging::emailReady($tenant->id),
            'hours'      => Promotions::hours(),
            'max_steps'  => FlowSteps::MAX,
            'max_custom' => FlowRules::MAX_CUSTOM,
            'inactive_days' => (int) AppointmentFlow::rule($tenant, 'crm.inactive_days'),
        ]);
    }

    public function show(Request $request, string $automation)
    {
        $tenant = $this->tenant($request);

        return response()->json(FlowRules::present($tenant, $this->rule($tenant, $automation)));
    }

    public static function rules(): array
    {
        return [
            'name'        => 'sometimes|nullable|string|max:120',
            'conditions'  => 'sometimes|array',
            'condition'   => 'sometimes|nullable|integer|min:1|max:60',
            'steps'       => 'sometimes|array|max:' . FlowSteps::MAX,
            'steps.*'     => 'array',
            'repeat_days' => 'sometimes|integer|min:-1|max:3650',
            'active'      => 'sometimes|boolean',
        ];
    }

    public const MESSAGES = [
        'name.required' => 'Ponle un nombre a la automatización.',
        'name.max'      => 'El nombre tiene hasta 120 letras.',
        'steps.max'     => 'Una automatización tiene hasta 12 pasos.',
        'trigger_event.required_without' => 'Elige cuándo empieza.',
        'trigger_event.in' => 'Elige cuándo empieza.',
    ];

    public function store(Request $request)
    {
        $tenant = $this->tenant($request);
        $data = $request->validate([
            'trigger_event' => ['required_without:from_notice', 'nullable', Rule::in(array_keys(FlowTriggers::CUSTOM))],
            'from_notice'   => ['sometimes', 'nullable', Rule::in(array_keys(FlowRules::NOTICES))],
        ] + array_diff_key(self::rules(), ['active' => 1, 'condition' => 1]), self::MESSAGES);
        $rule = FlowRules::create($tenant, $request->user(), $data);

        $this->audit($request, 'automation.created', $rule, null, ['name' => $rule->name, 'when' => FlowRules::when($rule)]);

        return response()->json(FlowRules::present($tenant, $rule), 201);
    }

    public function save(Request $request, string $automation)
    {
        $tenant = $this->tenant($request);
        $rule = $this->rule($tenant, $automation);
        $done = FlowRules::update($tenant, $rule, $request->user(), $request->validate(self::rules() + ['trigger_event' => ['sometimes', Rule::in(array_keys(FlowTriggers::CUSTOM))]], self::MESSAGES));
        $fresh = $done['rule'];
        $before = $this->auditable($rule);
        $after = $this->auditable($fresh);

        if ($before !== $after) {
            $this->audit($request, (bool) $rule->is_active !== (bool) $fresh->is_active ? ($fresh->is_active ? 'automation.enabled' : 'automation.disabled') : 'automation.updated', $fresh, array_diff_assoc($before, $after), array_diff_assoc($after, $before));
        }

        $message = match (true) {
            $fresh->is_active && !$rule->is_active => 'Automatización encendida.',
            !$fresh->is_active && $rule->is_active => 'Automatización apagada.' . ($done['stopped'] > 0 ? ' ' . ($done['stopped'] === 1 ? 'Se detuvo para 1 persona que estaba dentro.' : "Se detuvo para {$done['stopped']} personas que estaban dentro.") : ''),
            default => 'Automatización guardada.' . ($fresh->is_active && FlowEngine::inside($fresh->id) > 0 ? ' Quienes ya están dentro siguen con los pasos de antes.' : ''),
        };

        if ($done['silenced']) {
            $message .= " Apagamos el aviso «{$done['silenced']}» para que nadie reciba dos mensajes por lo mismo.";
        }

        return response()->json(FlowRules::present($tenant, $fresh) + ['message' => $message]);
    }

    public function destroy(Request $request, string $automation)
    {
        $tenant = $this->tenant($request);
        $rule = $this->rule($tenant, $automation);
        abort_unless($rule->is_custom, 422, 'Las automatizaciones de base se apagan, no se borran.');
        FlowRules::delete($rule, $request->user());
        $this->audit($request, 'automation.deleted', $rule, ['name' => $rule->name], null);

        return response()->noContent();
    }

    public function estimate(Request $request)
    {
        $tenant = $this->tenant($request);
        $data = $request->validate([
            'id'            => 'nullable|uuid',
            'trigger_event' => ['required', Rule::in([...array_keys(FlowTriggers::CUSTOM), ...array_keys(FlowTriggers::BASE_ABOUT)])],
        ] + array_diff_key(self::rules(), ['active' => 1, 'name' => 1]), self::MESSAGES);
        $rule = !empty($data['id']) ? FlowRules::find($tenant, $data['id']) : null;
        $trigger = $rule && !$rule->is_custom ? $rule->trigger_event : $data['trigger_event'];
        $config = isset(FlowTriggers::CUSTOM[$trigger]) ? FlowTriggers::cleanConfig($tenant, $trigger, $data['conditions'] ?? []) : FlowSteps::config($rule ?? (object) []);

        return response()->json(FlowCosts::estimate($tenant, $trigger, $config, (int) ($data['repeat_days'] ?? $rule->repeat_days ?? 0), FlowSteps::clean($tenant, $trigger, $data['steps'] ?? []), $rule));
    }

    public function stats(Request $request, string $automation)
    {
        $tenant = $this->tenant($request);

        return response()->json(FlowCosts::stats($tenant, $this->rule($tenant, $automation)));
    }

    public function test(Request $request, string $automation)
    {
        $tenant = $this->tenant($request);
        abort_if(Audit::impersonatorId($request) !== null, 403, 'Desde soporte no se envían pruebas.');
        $rule = $this->rule($tenant, $automation);
        $data = $request->validate(array_intersect_key(self::rules(), ['steps' => 1, 'steps.*' => 1]), self::MESSAGES);
        $steps = isset($data['steps']) ? FlowSteps::clean($tenant, $rule->trigger_event, $data['steps']) : (FlowSteps::of($rule) ?? FlowSteps::fromLegacy($rule, $rule->trigger_event));
        $why = FlowTest::blocker($tenant, $request->user(), $steps);
        abort_if($why !== null, 422, (string) $why);
        FlowTest::start($tenant, $request->user(), $rule, $steps);

        return response()->json(['started' => true, 'email' => $request->user()->email, 'phone' => $request->user()->phone], 202);
    }

    private function auditable(object $rule): array
    {
        $steps = FlowSteps::of($rule) ?? [];

        return [
            'name'        => $rule->name,
            'active'      => $rule->is_active ? 'Sí' : 'No',
            'when'        => FlowRules::when($rule),
            'steps'       => implode(' → ', array_map(fn ($s) => FlowSteps::TYPES[$s['type']], $steps)) ?: '—',
            'version'     => (string) $rule->version,
            'repeat_days' => (string) $rule->repeat_days,
        ];
    }

    private function audit(Request $request, string $action, object $rule, ?array $before, ?array $after): void
    {
        Audit::log($request, $action, [
            'tenant' => $rule->tenant_id, 'entity_type' => 'automation', 'entity_id' => $rule->id, 'entity_label' => $rule->name, 'before' => $before, 'after' => $after,
        ]);
    }
}
