<?php

namespace App\Support\Flows;

use App\Models\Appointment;
use App\Models\Tenant;
use App\Models\WaitlistEntry;
use App\Support\AppointmentFlow;
use App\Support\Automations;
use App\Support\Waitlist;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FlowTriggers
{
    public const NOTICE_ABOUT = ['appointment', 'slot', 'deposit', 'recall', 'purchase'];

    public const BASE_ABOUT = [
        'birthday' => null, 'loyal' => null, 'inactive' => null, 'vip' => null,
        'first_visit' => 'appointment', 'no_show' => 'appointment', 'appointment_cancelled' => 'appointment',
        'package_low' => 'purchase', 'membership_expiring' => 'purchase',
    ];

    public const EVERY_TIME = -1;

    public const CUSTOM = [
        'appointment_booked' => ['label' => 'Alguien reserva una cita', 'when' => 'Apenas queda agendada una cita.', 'type' => 'citas', 'about' => 'appointment', 'repeat' => self::EVERY_TIME],
        'appointment_done'   => ['label' => 'Termina una cita', 'when' => 'Apenas una cita queda como atendida.', 'type' => 'opiniones', 'about' => 'appointment', 'repeat' => self::EVERY_TIME],
        'slot_freed'         => ['label' => 'Se libera un turno', 'when' => 'Cuando se cancela una cita y hay alguien en la lista de espera.', 'type' => 'citas', 'about' => 'slot', 'repeat' => self::EVERY_TIME],
        'deposit_pending'    => ['label' => 'Falta pagar un adelanto', 'when' => 'Cuando alguien reserva en línea y aún no paga el adelanto.', 'type' => 'cobros', 'about' => 'deposit', 'repeat' => self::EVERY_TIME],
        'recall_due'         => ['label' => 'Se acerca un control', 'when' => 'Unos días antes de la fecha de un control pendiente.', 'type' => 'volver', 'about' => 'recall', 'repeat' => self::EVERY_TIME, 'field' => ['key' => 'days', 'label' => 'Días antes', 'default' => 3, 'min' => 0, 'max' => 90]],
        'after_visit'        => ['label' => 'Pasó un tiempo desde su visita', 'when' => 'Unas horas o días después de atenderse.', 'type' => 'volver', 'about' => 'appointment', 'repeat' => 30, 'field' => ['key' => 'amount', 'label' => 'Cuánto después', 'default' => 3, 'min' => 1, 'max' => 365, 'unit' => true]],
        'after_service'      => ['label' => 'Pasaron días desde un servicio', 'when' => 'Unos días después de hacerse alguno de los servicios que elijas.', 'type' => 'volver', 'about' => 'appointment', 'repeat' => 30, 'field' => ['key' => 'days', 'label' => 'Días después', 'default' => 30, 'min' => 1, 'max' => 730], 'needs' => 'services'],
        'days_without_visit' => ['label' => 'Dejó de venir', 'when' => 'Cuando cumple los días sin venir y no tiene una próxima cita.', 'type' => 'volver', 'about' => null, 'repeat' => 90, 'field' => ['key' => 'days', 'label' => 'Días sin venir', 'default' => 60, 'min' => 1, 'max' => 1095]],
        'birthday_before'    => ['label' => 'Se acerca su cumpleaños', 'when' => 'Unos días antes de su cumpleaños.', 'type' => 'fidelizar', 'about' => null, 'repeat' => 300, 'field' => ['key' => 'days', 'label' => 'Días antes', 'default' => 7, 'min' => 0, 'max' => 60]],
        'tag_added'          => ['label' => 'Recibe una etiqueta', 'when' => 'Cuando alguien del equipo le pone la etiqueta que elijas.', 'type' => 'fidelizar', 'about' => null, 'repeat' => 30, 'needs' => 'tag'],
        'visits_reached'     => ['label' => 'Llega a un número de visitas', 'when' => 'Cuando completa la cantidad de visitas que elijas.', 'type' => 'fidelizar', 'about' => 'appointment', 'repeat' => 0, 'field' => ['key' => 'visits', 'label' => 'Visitas', 'default' => 10, 'min' => 1, 'max' => 1000]],
    ];

    public static function definition(string $key): ?array
    {
        if (isset(self::CUSTOM[$key])) {
            return self::CUSTOM[$key];
        }

        return isset(Automations::TRIGGERS[$key]) ? Automations::TRIGGERS[$key] + ['about' => self::BASE_ABOUT[$key]] : null;
    }

    public static function catalog(): array
    {
        return collect(self::CUSTOM)->map(fn ($t, $key) => [
            'key'    => $key,
            'label'  => $t['label'],
            'when'   => $t['when'],
            'type'   => $t['type'],
            'about'  => $t['about'],
            'notice' => in_array($t['about'], self::NOTICE_ABOUT, true),
            'repeat' => $t['repeat'],
            'needs'  => $t['needs'] ?? null,
            'field'  => isset($t['field']) ? $t['field'] + ['unit' => false] : null,
        ])->values()->all();
    }

    public static function cleanConfig(Tenant $tenant, string $key, array $config): array
    {
        $definition = self::CUSTOM[$key] ?? null;
        $clean = [];

        if (!$definition) {
            return $config;
        }

        if ($field = $definition['field'] ?? null) {
            $value = filter_var($config[$field['key']] ?? $field['default'], FILTER_VALIDATE_INT);

            if ($value === false || $value < $field['min'] || $value > $field['max']) {
                throw ValidationException::withMessages(['conditions' => "«{$field['label']}» va de {$field['min']} a {$field['max']}."]);
            }

            $clean[$field['key']] = $value;

            if (!empty($field['unit'])) {
                $clean['unit'] = ($config['unit'] ?? 'hours') === 'days' ? 'days' : 'hours';
            }
        }

        if (($definition['needs'] ?? null) === 'services') {
            $ids = array_values(array_unique(array_filter((array) ($config['service_ids'] ?? []), fn ($id) => is_string($id) && Str::isUuid($id))));

            if (!$ids || count($ids) > 50 || DB::table('services')->where('tenant_id', $tenant->id)->whereIn('id', $ids)->count() !== count($ids)) {
                throw ValidationException::withMessages(['conditions' => 'Elige al menos un servicio.']);
            }

            $clean['service_ids'] = $ids;
        }

        if (($definition['needs'] ?? null) === 'tag') {
            $tag = $config['tag_id'] ?? null;

            if (!is_string($tag) || !Str::isUuid($tag) || !DB::table('customer_tags')->where('tenant_id', $tenant->id)->where('id', $tag)->exists()) {
                throw ValidationException::withMessages(['conditions' => 'Elige la etiqueta.']);
            }

            $clean['tag_id'] = $tag;
        }

        return $clean;
    }

    public static function describe(string $key, array $config): string
    {
        $n = (int) ($config['days'] ?? $config['amount'] ?? $config['visits'] ?? 0);
        $days = $n === 1 ? '1 día' : "{$n} días";

        return match ($key) {
            'recall_due'         => $n === 0 ? 'El día de un control pendiente.' : ucfirst("{$days} antes de un control pendiente."),
            'after_visit'        => ucfirst((($config['unit'] ?? 'hours') === 'days' ? $days : ($n === 1 ? '1 hora' : "{$n} horas")) . ' después de atenderse.'),
            'after_service'      => ucfirst("{$days} después de hacerse un servicio elegido."),
            'days_without_visit' => "Cuando cumple {$days} sin venir y no tiene una próxima cita.",
            'birthday_before'    => $n === 0 ? 'El día de su cumpleaños.' : ucfirst("{$days} antes de su cumpleaños."),
            'visits_reached'     => $n === 1 ? 'Cuando completa su primera visita.' : "Cuando completa {$n} visitas.",
            default              => self::definition($key)['when'] ?? '',
        };
    }

    public static function replaces(string $trigger, array $steps): ?string
    {
        $sends = array_filter($steps, fn ($s) => $s['type'] === 'send');

        if (!$sends) {
            return null;
        }

        $before = array_filter($steps, fn ($s) => $s['type'] === 'wait' && $s['mode'] === 'appointment' && ($s['direction'] ?? '') === 'before');

        return match (true) {
            $trigger === 'slot_freed'                      => 'waitlist_slot',
            $trigger === 'recall_due'                      => 'recall_due',
            $trigger === 'appointment_booked' && (bool) $before => 'reminder',
            $trigger === 'appointment_done' && str_contains((string) json_encode($sends, JSON_UNESCAPED_UNICODE), 'Encuesta') => 'survey',
            default                                        => null,
        };
    }

    public static function facts(Tenant $tenant, object $rule): Collection
    {
        $key = $rule->trigger_event;

        if (isset(Automations::TRIGGERS[$key])) {
            $plain = clone $rule;
            $plain->delay_minutes = 0;
            $day = now($tenant->zone())->toDateString();

            return Automations::matching($tenant, $key, $plain, self::fresh(self::customers($tenant), $rule))
                ->map(fn ($row) => self::fact($row->customer_id, isset($row->appointment_id) ? "appt:{$row->appointment_id}" : "day:{$day}", $row->appointment_id ?? null));
        }

        if ($key === 'slot_freed') {
            return self::slots($tenant, $rule);
        }

        $config = FlowSteps::config($rule);
        $enabled = Carbon::parse($rule->enabled_at);
        $now = now();
        $query = self::fresh(self::customers($tenant), $rule);
        $done = fn (Builder $q, Carbon $until) => $q->join('appointments as a', 'a.customer_id', '=', 'c.id')->where('a.tenant_id', $tenant->id)
            ->where('a.status', AppointmentFlow::COMPLETED)
            ->where('a.completed_at', '>=', $enabled->toIso8601String())
            ->where('a.completed_at', '<=', $until->toIso8601String())
            ->where('a.completed_at', '>', $until->copy()->subDays(Automations::LOOKBACK_DAYS)->toIso8601String());

        switch ($key) {
            case 'appointment_booked':
                $query->join('appointments as a', 'a.customer_id', '=', 'c.id')->where('a.tenant_id', $tenant->id)
                    ->whereIn('a.status', [AppointmentFlow::PENDING, AppointmentFlow::CONFIRMED])
                    ->where('a.created_at', '>=', $enabled->toIso8601String())->where('a.starts_at', '>', $now->toIso8601String())
                    ->selectRaw("c.id as customer_id, a.id as appointment_id, 'booked:' || a.id as event_key, '{}' as context");
                break;

            case 'appointment_done':
                $done($query, $now)->selectRaw("c.id as customer_id, a.id as appointment_id, 'done:' || a.id as event_key, '{}' as context");
                break;

            case 'after_visit':
                $done($query, ($config['unit'] ?? 'hours') === 'days' ? $now->copy()->subDays((int) $config['amount']) : $now->copy()->subHours((int) $config['amount']))
                    ->selectRaw("c.id as customer_id, a.id as appointment_id, 'visit:' || a.id as event_key, '{}' as context");
                break;

            case 'after_service':
                $done($query, $now->copy()->subDays((int) $config['days']))->whereIn('a.service_id', (array) $config['service_ids'])
                    ->selectRaw("c.id as customer_id, a.id as appointment_id, 'service:' || a.id as event_key, '{}' as context");
                break;

            case 'days_without_visit':
                $days = (int) $config['days'];
                $last = DB::table('appointments')->where('tenant_id', $tenant->id)->where('status', AppointmentFlow::COMPLETED)
                    ->groupBy('customer_id')->selectRaw('customer_id, max(starts_at) AS last_visit');
                $query->joinSub($last, 'v', 'v.customer_id', '=', 'c.id')
                    ->where('v.last_visit', '<=', $now->copy()->subDays($days)->toIso8601String())
                    ->where('v.last_visit', '>', $now->copy()->subDays($days + Automations::LOOKBACK_DAYS)->toIso8601String())
                    ->where('v.last_visit', '>=', $enabled->copy()->subDays($days)->toIso8601String())
                    ->whereNotExists(\App\Support\CustomerConditions::upcoming())
                    ->selectRaw("c.id as customer_id, null::uuid as appointment_id, 'away:' || extract(epoch from v.last_visit)::bigint as event_key, '{}' as context");
                break;

            case 'birthday_before':
                $day = now($tenant->zone())->addDays((int) $config['days']);
                $query->whereRaw('extract(month from c.birth_date) = ? AND extract(day from c.birth_date) = ?', [$day->month, $day->day])
                    ->selectRaw("c.id as customer_id, null::uuid as appointment_id, 'birthday:{$day->year}' as event_key, '{}' as context");
                break;

            case 'tag_added':
                $query->join('customer_tag_assignments as t', 't.customer_id', '=', 'c.id')->where('t.customer_tag_id', $config['tag_id'] ?? null)
                    ->where('t.created_at', '>=', $enabled->toIso8601String())
                    ->where('t.created_at', '>', $now->copy()->subDays(Automations::LOOKBACK_DAYS)->toIso8601String())
                    ->selectRaw("c.id as customer_id, null::uuid as appointment_id, 'tag:' || extract(epoch from t.created_at)::bigint as event_key, '{}' as context");
                break;

            case 'deposit_pending':
                $query->join('payment_links as p', 'p.customer_id', '=', 'c.id')->where('p.tenant_id', $tenant->id)
                    ->where('p.purpose', 'deposit')->where('p.status', 'pending')
                    ->where('p.created_at', '>=', $enabled->toIso8601String())->where('p.expires_at', '>', $now->toIso8601String())
                    ->selectRaw("c.id as customer_id, null::uuid as appointment_id, 'deposit:' || p.id as event_key, json_build_object('payment_link_id', p.id)::text as context");
                break;

            case 'visits_reached':
                $visits = (int) $config['visits'];
                $counts = DB::table('appointments')->where('tenant_id', $tenant->id)->where('status', AppointmentFlow::COMPLETED)
                    ->groupBy('customer_id')->selectRaw('customer_id, count(*) AS total, max(completed_at) AS last_done');
                $query->joinSub($counts, 'v', 'v.customer_id', '=', 'c.id')->where('v.total', $visits)
                    ->where('v.last_done', '>=', $enabled->toIso8601String())
                    ->where('v.last_done', '>', $now->copy()->subDays(Automations::LOOKBACK_DAYS)->toIso8601String())
                    ->selectRaw("c.id as customer_id, null::uuid as appointment_id, 'visits:{$visits}' as event_key, '{}' as context");
                break;

            case 'recall_due':
                $days = (int) ($config['days'] ?? 3);
                $today = now($tenant->zone())->startOfDay();
                $query->join('recalls as r', 'r.customer_id', '=', 'c.id')->where('r.tenant_id', $tenant->id)
                    ->whereIn('r.status', \App\Models\Recall::OPEN)
                    ->where('r.due_date', '>=', $today->toDateString())
                    ->where('r.due_date', '<=', $today->copy()->addDays($days)->toDateString())
                    ->where('r.due_date', '>=', $enabled->copy()->setTimezone($tenant->zone())->addDays($days)->toDateString())
                    ->selectRaw("c.id as customer_id, null::uuid as appointment_id, 'recall:' || r.id as event_key, json_build_object('recall_id', r.id)::text as context");
                break;

            default:
                return collect();
        }

        $rows = DB::query()->fromSub($query, 'f')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('automation_runs as ar')->where('ar.automation_rule_id', $rule->id)
                ->whereColumn('ar.customer_id', 'f.customer_id')->whereColumn('ar.event_key', 'f.event_key'))
            ->limit(FlowEngine::BATCH)->get();

        return $rows->map(fn ($row) => self::fact($row->customer_id, $row->event_key, $row->appointment_id, json_decode($row->context, true) ?: []));
    }

    public static function fact(string $customerId, string $event, ?string $appointmentId = null, array $context = []): object
    {
        return (object) ['customer_id' => $customerId, 'event_key' => $event, 'appointment_id' => $appointmentId, 'context' => $context];
    }

    private static function customers(Tenant $tenant): Builder
    {
        return DB::table('customers as c')->where('c.tenant_id', $tenant->id)->whereNull('c.deleted_at');
    }

    private static function fresh(Builder $query, object $rule): Builder
    {
        $repeat = (int) $rule->repeat_days;

        if ($repeat < 0) {
            return $query;
        }

        $since = $repeat > 0 ? now()->subDays($repeat)->toIso8601String() : null;

        return $query
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('automation_runs as pr')->whereColumn('pr.customer_id', 'c.id')->where('pr.automation_rule_id', $rule->id)
                ->when($since, fn ($q) => $q->where('pr.entered_at', '>=', $since)))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('automation_logs as pl')->whereColumn('pl.customer_id', 'c.id')->where('pl.automation_rule_id', $rule->id)->where('pl.result', 'sent')
                ->when($since, fn ($q) => $q->where('pl.created_at', '>=', $since)));
    }

    private static function slots(Tenant $tenant, object $rule): Collection
    {
        if (!Waitlist::enabled($tenant)) {
            return collect();
        }

        return Appointment::where('tenant_id', $tenant->id)->with('branch')->whereIn('status', AppointmentFlow::RELEASED)->where('starts_at', '>', now()->toIso8601String())
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('appointment_status_history as h')->whereColumn('h.appointment_id', 'appointments.id')
                ->whereColumn('h.to_status', 'appointments.status')->where('h.created_at', '>=', Carbon::parse($rule->enabled_at)->toIso8601String()))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('automation_runs as ar')->where('ar.automation_rule_id', $rule->id)->whereColumn('ar.appointment_id', 'appointments.id'))
            ->limit(50)->get()
            ->map(fn (Appointment $appointment) => self::nextInLine($tenant, $rule->id, $appointment))->filter()->values();
    }

    public static function nextInLine(Tenant $tenant, string $ruleId, Appointment $appointment): ?object
    {
        if (!Waitlist::stillFree($appointment)) {
            return null;
        }

        $tried = DB::table('automation_runs')->where('automation_rule_id', $ruleId)->where('appointment_id', $appointment->id)->pluck('customer_id')->all();
        $entry = Waitlist::matching($tenant, $appointment)->when($tried, fn ($q) => $q->whereNotIn('customer_id', $tried))->orderByDesc('priority')->orderBy('created_at')->first();

        return $entry instanceof WaitlistEntry ? self::fact($entry->customer_id, "slot:{$appointment->id}", $appointment->id, ['waitlist_entry_id' => $entry->id]) : null;
    }
}
