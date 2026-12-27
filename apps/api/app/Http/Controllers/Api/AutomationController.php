<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenant;
use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Support\AppointmentFlow;
use App\Support\Audit;
use App\Support\Automations;
use App\Support\Coupons;
use App\Support\Currency;
use App\Support\Messaging;
use App\Support\RichText;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AutomationController extends Controller
{
    use ResolvesTenant;

    private function tenant(Request $request): Tenant
    {
        return $this->currentTenant($request, 'settings');
    }

    private function emailState(Tenant $tenant): array
    {
        $config = Messaging::emailConfig($tenant->id);

        return match (true) {
            !$config || !Messaging::emailReady($tenant->id) => ['state' => 'none', 'label' => 'Tu empresa aún no configura su correo: las automatizaciones no salen hasta que lo hagas en Configuración → Correo de tu empresa.'],
            $config['provider'] === 'simulated' => ['state' => 'simulated', 'label' => 'Tu correo está en "Probar sin enviar": las automatizaciones se arman pero no salen.'],
            $config['provider'] === 'platform' => ['state' => 'ok', 'label' => 'Las automatizaciones salen por el correo de la plataforma (' . $config['from_address'] . ') a nombre de tu empresa.'],
            default => ['state' => 'ok', 'label' => 'Las automatizaciones salen desde ' . ($config['from_address'] ?? 'el correo de tu empresa') . '.'],
        };
    }

    private function present(Tenant $tenant, object $rule, array $results, array $coupons): array
    {
        $key = $rule->trigger_event;
        $definition = Automations::TRIGGERS[$key];
        $template = Automations::template($rule);
        $coupon = $rule->coupon_id ? ($coupons[$rule->coupon_id] ?? DB::table('coupons')->where('id', $rule->coupon_id)->first(['id', 'code'])) : null;

        return [
            'id'           => $rule->id,
            'key'          => $key,
            'label'        => $definition['label'],
            'when'         => $definition['when'],
            'daily'        => $definition['daily'],
            'active'       => (bool) $rule->is_active,
            'subject'      => (string) $rule->subject,
            'body'         => RichText::toHtml((string) $rule->body),
            'coupon_id'    => $rule->coupon_id,
            'coupon_code'  => $coupon->code ?? null,
            'send_time'    => $rule->send_time ? substr((string) $rule->send_time, 0, 5) : $definition['time'],
            'delay_minutes' => (int) $rule->delay_minutes,
            'repeat_days'  => (int) $rule->repeat_days,
            'channel'      => Automations::channelOf($rule),
            'condition'    => Automations::condition($rule, $key),
            'wa_template'  => $template['name'] ?? '',
            'wa_language'  => $template['language'] ?? 'es',
            'wa_params'    => $template['params'] ?? [],
            'enabled_at'   => $rule->enabled_at ? \Illuminate\Support\Carbon::parse($rule->enabled_at)->setTimezone($tenant->zone())->format('Y-m-d\TH:i') : null,
            'results'      => $results[$rule->id] ?? ['sent_month' => 0, 'failed_month' => 0, 'booked_month' => 0, 'last_sent_at' => null],
        ];
    }

    private function coupons(Tenant $tenant): array
    {
        $currency = Currency::of($tenant);

        return DB::table('coupons')->where('tenant_id', $tenant->id)->orderBy('code')->get()
            ->filter(fn ($c) => in_array(Coupons::state($c), ['valid', 'scheduled'], true))
            ->mapWithKeys(fn ($c) => [$c->id => (object) ['id' => $c->id, 'code' => $c->code, 'description' => $c->description, 'benefit' => Coupons::summary($c, 0, $currency)['benefit']]])
            ->all();
    }

    private function payload(Tenant $tenant, \App\Models\User $user): array
    {
        $results = Automations::results($tenant);
        $coupons = $this->coupons($tenant);

        return [
            'items'         => \App\Support\AutomationBoard::items($tenant, $user),
            'flows'         => \App\Support\Flows\FlowEngine::enabled(),
            'cost'          => \App\Support\AutomationBoard::cost($tenant),
            'types'         => collect(\App\Support\AutomationBoard::TYPES)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            'hours'         => \App\Support\Promotions::hours(),
            'automations'   => collect(Automations::rules($tenant))->map(fn ($rule) => $this->present($tenant, $rule, $results, $coupons))->values(),
            'coupons'       => array_values($coupons),
            'variables'     => collect(Automations::VARIABLES)->map(fn ($label, $key) => ['token' => "[{$key}]", 'label' => $label])->values(),
            'email'         => $this->emailState($tenant),
            'whatsapp'      => \App\Support\WhatsApp::connected($tenant->id),
            'wa_templates'  => \App\Support\WhatsApp::connected($tenant->id) ? \App\Support\WhatsAppTemplates::approved($tenant->id) : [],
            'wa_variables'  => collect(\App\Support\Campaigns::WA_VARIABLES)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            'retries'       => Messaging::MAX_ATTEMPTS,
            'inactive_days' => (int) AppointmentFlow::rule($tenant, 'crm.inactive_days'),
            'booked_days'   => Automations::BOOKED_DAYS,
            'history'       => $this->history($tenant),
            'month'         => $this->monthTotals($tenant),
        ];
    }

    private const RESULT_LABELS = ['sent' => 'Enviado', 'skipped' => 'No se envió', 'failed' => 'Con error', 'retrying' => 'Reintentando'];

    private function history(Tenant $tenant): array
    {
        $labels = collect(Automations::TRIGGERS)->map(fn ($t) => $t['label'])->all();

        return DB::table('automation_logs as l')
            ->join('automation_rules as r', 'r.id', '=', 'l.automation_rule_id')
            ->leftJoin('customers as c', 'c.id', '=', 'l.customer_id')
            ->leftJoin('messages as m', 'm.id', '=', 'l.message_id')
            ->where('l.tenant_id', $tenant->id)
            ->orderByDesc('l.created_at')
            ->limit(300)
            ->get(['l.id', 'l.result', 'l.reason', 'l.created_at', 'l.customer_id', 'r.trigger_event', 'r.is_custom', 'r.name as rule_name', 'c.first_name', 'c.last_name', 'm.status as message_status', 'm.channel as message_channel', 'm.error as message_error', 'm.attempts as message_attempts'])
            ->map(function ($row) use ($labels) {
                [$result, $reason] = Automations::outcome($row);

                return [
                    'id'           => $row->id,
                    'automation'   => $row->is_custom ? $row->rule_name : ($labels[$row->trigger_event] ?? $row->rule_name),
                    'customer'     => $row->customer_id ? ['id' => $row->customer_id, 'name' => \App\Support\Person::name($row)] : null,
                    'result'       => $result,
                    'result_label' => $result === 'sent' && ($row->message_status ?? null) === 'simulated' ? 'Simulado' : (self::RESULT_LABELS[$result] ?? $result),
                    'reason'       => $reason,
                    'channel'      => ($row->message_channel ?? null) === 'whatsapp' ? 'WhatsApp' : 'Correo',
                    'at'           => \Illuminate\Support\Carbon::parse($row->created_at)->toIso8601String(),
                ];
            })
            ->values()
            ->all();
    }

    private function monthTotals(Tenant $tenant): array
    {
        $outcome = Automations::OUTCOME_SQL;
        $row = DB::table('automation_logs as l')
            ->leftJoin('messages as m', 'm.id', '=', 'l.message_id')
            ->where('l.tenant_id', $tenant->id)
            ->where('l.created_at', '>=', now($tenant->zone())->startOfMonth()->toIso8601String())
            ->selectRaw("count(*) FILTER (WHERE ({$outcome}) = 'failed') AS failed, count(*) FILTER (WHERE l.result = 'skipped') AS skipped, count(*) AS runs")
            ->first();

        return ['failed' => (int) $row->failed, 'skipped' => (int) $row->skipped, 'runs' => (int) $row->runs];
    }

    public function index(Request $request)
    {
        return response()->json($this->payload($this->tenant($request), $request->user()));
    }

    public function update(Request $request, string $automation)
    {
        $tenant = $this->tenant($request);
        Automations::rules($tenant);
        $rule = DB::table('automation_rules')->where('tenant_id', $tenant->id)->where('id', $automation)->first();
        abort_unless($rule && !$rule->deleted_at && ($rule->is_custom || isset(Automations::TRIGGERS[$rule->trigger_event])), 404);

        if ($rule->is_custom || \App\Support\Flows\FlowEngine::handles($rule)) {
            $request->replace($request->only(['active']));
            $saved = app(AutomationFlowController::class)->save($request, $rule->id)->getData(true);

            return response()->json($this->payload($tenant, $request->user()) + ['message' => $saved['message']]);
        }

        $daily = Automations::TRIGGERS[$rule->trigger_event]['daily'];

        $validated = $request->validate([
            'active'        => 'required|boolean',
            'subject'       => 'sometimes|required|string|max:200',
            'body'          => 'sometimes|required|string|max:20000',
            'coupon_id'     => ['sometimes', 'nullable', 'uuid', Rule::exists('coupons', 'id')->where('tenant_id', $tenant->id)],
            'send_time'     => ['sometimes', 'nullable', 'date_format:H:i'],
            'delay_minutes' => 'sometimes|integer|min:0|max:43200',
            'repeat_days'   => 'sometimes|integer|min:0|max:3650',
            'channel'       => ['sometimes', Rule::in(Automations::CHANNELS)],
            'condition'     => 'sometimes|nullable|integer|min:1|max:60',
            'wa_template'   => ['sometimes', 'nullable', 'string', 'max:512', 'regex:/^[a-z0-9_]+$/'],
            'wa_language'   => ['sometimes', 'nullable', 'string', 'max:15', 'regex:/^[A-Za-z]{2,3}(_[A-Za-z]{2,4})?$/'],
            'wa_params'     => ['sometimes', 'nullable', 'array', 'max:' . \App\Support\Campaigns::WA_MAX_PARAMS],
            'wa_params.*'   => ['required', Rule::in(array_keys(\App\Support\Campaigns::WA_VARIABLES))],
        ], [
            'wa_template.regex'         => 'El nombre de la plantilla va como en Meta: minúsculas, números y guion bajo (ej. vuelve_pronto).',
            'wa_language.regex'         => 'El idioma va como en Meta (ej. es, es_PE, en_US).',
            'wa_params.*.in'            => 'Uno de los datos de la plantilla no es válido: elígelo de la lista.',
            'subject.required'          => 'Escribe el asunto del correo.',
            'body.required'             => 'Escribe el mensaje.',
            'send_time.date_format'     => 'Elige la hora de envío.',
            'delay_minutes.max'         => 'Puede salir hasta 30 días después.',
        ]);

        $subject = $validated['subject'] ?? $rule->subject;
        $body = array_key_exists('body', $validated) ? RichText::normalize($validated['body']) : $rule->body;
        $couponId = array_key_exists('coupon_id', $validated) ? $validated['coupon_id'] : $rule->coupon_id;

        if (!$couponId && (str_contains((string) $body, '[Cupón]') || str_contains((string) $subject, '[Cupón]'))) {
            throw ValidationException::withMessages(['coupon_id' => 'El mensaje usa el dato [Cupón], pero no elegiste un cupón. Elige uno o quita ese dato del mensaje.']);
        }

        $channel = $validated['channel'] ?? Automations::channelOf($rule);
        $canEmail = Messaging::emailReady($tenant->id);
        $canWhatsApp = \App\Support\WhatsApp::connected($tenant->id);

        if ($validated['active'] && (!$rule->is_active || $channel !== Automations::channelOf($rule)) && match ($channel) { 'email' => !$canEmail, 'whatsapp' => !$canWhatsApp && !$canEmail, default => !$canEmail && !$canWhatsApp }) {
            throw ValidationException::withMessages(['active' => $channel === 'email'
                ? 'Antes de encender una automatización, configura el correo de tu empresa en Configuración → Correo de tu empresa.'
                : 'Antes de encender una automatización por WhatsApp, conecta el WhatsApp de tu empresa (Configuración → Mensajes → WhatsApp) o configura su correo.']);
        }

        $template = Automations::template($rule);
        $whatsapp = array_key_exists('wa_template', $validated)
            ? (empty($validated['wa_template']) ? null : ['template' => $validated['wa_template'], 'language' => ($validated['wa_language'] ?? null) ?: 'es', 'params' => array_values($validated['wa_params'] ?? [])])
            : ($template ? ['template' => $template['name'], 'language' => $template['language'], 'params' => $template['params']] : null);

        if ($validated['active'] && $channel !== 'email' && !$whatsapp) {
            throw ValidationException::withMessages(['wa_template' => 'Para encenderla por WhatsApp, elige la plantilla propia de esta automatización, aprobada por Meta.']);
        }

        if ($channel !== 'email' && !$couponId && in_array('Cupón', $whatsapp['params'] ?? [], true)) {
            throw ValidationException::withMessages(['coupon_id' => 'La plantilla usa el dato Cupón, pero no elegiste un cupón. Elige uno o quita ese dato.']);
        }

        $conditions = is_string($rule->conditions ?? null) ? (json_decode($rule->conditions, true) ?: []) : (array) ($rule->conditions ?? []);

        if (isset(Automations::CONDITIONS[$rule->trigger_event]) && array_key_exists('condition', $validated) && $validated['condition'] !== null) {
            $definition = Automations::CONDITIONS[$rule->trigger_event];
            $conditions[$definition['key']] = max($definition['min'], min($definition['max'], (int) $validated['condition']));
        }

        $changes = [
            'is_active'     => $validated['active'],
            'subject'       => $subject,
            'body'          => $body,
            'coupon_id'     => $couponId,
            'send_time'     => $daily ? ($validated['send_time'] ?? $rule->send_time) : null,
            'delay_minutes' => $daily ? 0 : ($validated['delay_minutes'] ?? $rule->delay_minutes),
            'repeat_days'   => $validated['repeat_days'] ?? $rule->repeat_days,
            'channel'       => $channel,
            'whatsapp'      => $whatsapp ? json_encode($whatsapp) : null,
            'conditions'    => json_encode((object) $conditions),
            'enabled_at'    => $validated['active'] ? ($rule->is_active ? $rule->enabled_at : now()) : null,
            'updated_by'    => $request->user()->id,
            'updated_at'    => now(),
        ];

        DB::table('automation_rules')->where('id', $rule->id)->update($changes);

        $silenced = $validated['active'] && Automations::turnOffNotice($tenant->id, $rule->trigger_event, $request->user()->id);

        $before = $this->auditable($rule);
        $after = $this->auditable((object) ($changes + ['trigger_event' => $rule->trigger_event]));
        $action = $validated['active'] !== (bool) $rule->is_active ? ($validated['active'] ? 'automation.enabled' : 'automation.disabled') : 'automation.updated';

        if ($before !== $after) {
            Audit::log($request, $action, [
                'tenant'       => $tenant->id,
                'entity_type'  => 'automation',
                'entity_id'    => $rule->id,
                'entity_label' => Automations::TRIGGERS[$rule->trigger_event]['label'],
                'before'       => array_diff_assoc($before, $after),
                'after'        => array_diff_assoc($after, $before),
            ]);
        }

        return response()->json($this->payload($tenant, $request->user()) + ['message' => ($validated['active'] ? 'Automatización encendida.' : 'Automatización guardada.')
            . ($silenced ? ' Apagamos el aviso «' . Messaging::KINDS[$rule->trigger_event]['label'] . '» para que nadie reciba dos mensajes por lo mismo.' : '')]);
    }

    private function auditable(object $rule): array
    {
        return [
            'active'        => $rule->is_active ? 'Sí' : 'No',
            'subject'       => (string) $rule->subject,
            'message'       => mb_substr(RichText::toText((string) $rule->body), 0, 200),
            'coupon'        => $rule->coupon_id ? (string) DB::table('coupons')->where('id', $rule->coupon_id)->value('code') : '—',
            'send_time'     => $rule->send_time ? substr((string) $rule->send_time, 0, 5) : '—',
            'delay_minutes' => (string) (int) $rule->delay_minutes,
            'repeat_days'   => (string) (int) $rule->repeat_days,
            'channel'       => ['email' => 'Correo', 'whatsapp' => 'WhatsApp', 'both' => 'Correo y WhatsApp'][Automations::channelOf($rule)],
            'condition'     => (string) (Automations::condition($rule, (string) $rule->trigger_event) ?? '—'),
            'wa_template'   => Automations::template($rule)['name'] ?? '—',
        ];
    }
}
