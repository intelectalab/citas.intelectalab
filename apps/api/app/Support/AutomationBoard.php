<?php

namespace App\Support;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class AutomationBoard
{
    public const DAYS = 30;

    public const TYPES = [
        'citas'     => 'Citas',
        'opiniones' => 'Opiniones',
        'volver'    => 'Volver',
        'fidelizar' => 'Fidelizar',
        'cobros'    => 'Cobros',
    ];

    public const ORIGINS = [
        'message' => 'Aviso',
        'survey'  => 'Encuesta',
        'base'    => 'Promoción',
        'custom'  => 'Propia',
    ];

    private const MESSAGES = [
        'reminder'             => ['type' => 'citas', 'name' => 'Recordatorio de cita', 'books' => false],
        'appointment_released' => ['type' => 'citas', 'name' => 'Cita liberada por no confirmar', 'books' => true],
        'waitlist_slot'        => ['type' => 'citas', 'name' => 'Llenar un turno que se liberó', 'books' => true],
        'package_low'          => ['type' => 'cobros', 'name' => 'Paquete por acabarse', 'books' => true, 'needs' => 'packages'],
        'package_expiring'     => ['type' => 'cobros', 'name' => 'Paquete por vencer', 'books' => true, 'needs' => 'packages'],
        'membership_expiring'  => ['type' => 'cobros', 'name' => 'Membresía por vencer', 'books' => true, 'needs' => 'memberships'],
    ];

    private const RULES = [
        'birthday'              => 'fidelizar',
        'loyal'                 => 'fidelizar',
        'inactive'              => 'volver',
        'first_visit'           => 'volver',
        'no_show'               => 'citas',
        'appointment_cancelled' => 'citas',
        'package_low'           => 'cobros',
        'membership_expiring'   => 'cobros',
        'vip'                   => 'fidelizar',
    ];

    public static function items(Tenant $tenant, User $user): array
    {
        $settings = Messaging::settings($tenant->id);
        $rules = Automations::rules($tenant);
        $sent = self::sentByKind($tenant);
        $booked = self::bookedByKind($tenant);
        $ruleSent = self::sentByRule($tenant);
        $ruleBooked = self::bookedByRule($tenant);
        $items = [];

        foreach (self::MESSAGES as $kind => $def) {
            if (!self::offered($tenant, $def['needs'] ?? null) || self::replacedByRule($kind, $settings, $rules)) {
                continue;
            }

            $items[] = self::item($kind, 'message', $def['type'], $def['name'], $settings[$kind]['when'], self::messageTiming($kind, $settings[$kind]['options']), [
                'trigger_event'  => $kind,
                'channel'        => WhatsApp::channel($tenant),
                'is_active'      => $settings[$kind]['enabled'],
                'sent_30_days'   => $sent[$kind] ?? 0,
                'booked'         => $def['books'] ? ($booked[$kind] ?? 0) : null,
                'blocked_reason' => self::channelProblem($tenant, WhatsApp::channel($tenant)),
                'can_edit'       => $user->allows('settings.edit'),
                'from_notice'    => isset(Flows\FlowRules::NOTICES[$kind]) && Flows\FlowEngine::enabled() ? $kind : null,
            ]);

            if ($kind === 'reminder' && $tenant->hasModule('surveys') && Surveys::available($tenant)) {
                $config = Surveys::config($tenant);
                $items[] = self::item('survey', 'survey', 'opiniones', 'Pedir comentario', 'Después de atenderse.', $config['delay_hours'] === 0 ? 'Apenas termina' : self::hours($config['delay_hours']) . ' después', [
                    'trigger_event'  => 'survey',
                    'channel'        => WhatsApp::channel($tenant),
                    'is_active'      => $config['enabled'],
                    'sent_30_days'   => $sent['survey'] ?? 0,
                    'booked'         => null,
                    'blocked_reason' => self::channelProblem($tenant, WhatsApp::channel($tenant)),
                    'can_edit'       => $user->allows('surveys.edit'),
                    'from_notice'    => Flows\FlowEngine::enabled() ? 'survey' : null,
                ]);
            }
        }

        foreach ($rules as $key => $rule) {
            $twin = in_array($key, Automations::TWINS, true);

            if ($twin && (!self::replacedByRule($key, $settings, $rules) || !self::offered($tenant, self::MESSAGES[$key]['needs']))) {
                continue;
            }

            $channel = Automations::channelOf($rule);
            $items[] = self::item($rule->id, 'base', self::RULES[$key], Automations::TRIGGERS[$key]['label'], Automations::TRIGGERS[$key]['when'], null, [
                'trigger_event'  => $key,
                'channel'        => $channel,
                'is_active'      => (bool) $rule->is_active,
                'sent_30_days'   => $ruleSent[$rule->id] ?? 0,
                'booked'         => $ruleBooked[$rule->id] ?? 0,
                'blocked_reason' => self::channelProblem($tenant, $channel, $rule),
                'can_edit'       => $user->allows('automations.edit'),
                'steps'          => Flows\FlowEngine::handles($rule) ? count(Flows\FlowSteps::of($rule)) : null,
                'inside'         => Flows\FlowEngine::inside($rule->id),
                'cost'           => self::costOf($tenant, $rule->id),
            ]);
        }

        foreach (Flows\FlowRules::custom($tenant) as $rule) {
            $steps = Flows\FlowSteps::of($rule) ?? [];
            $items[] = self::item($rule->id, 'custom', Flows\FlowTriggers::definition($rule->trigger_event)['type'] ?? 'volver', $rule->name, Flows\FlowRules::when($rule), null, [
                'trigger_event'  => $rule->trigger_event,
                'channel'        => Automations::channelOf($rule),
                'is_active'      => (bool) $rule->is_active,
                'sent_30_days'   => $ruleSent[$rule->id] ?? 0,
                'booked'         => $ruleBooked[$rule->id] ?? 0,
                'blocked_reason' => $rule->is_active ? (Flows\FlowSteps::blocker($tenant, $steps)['message'] ?? null) : null,
                'can_edit'       => $user->allows('automations.edit'),
                'steps'          => count($steps),
                'inside'         => Flows\FlowEngine::inside($rule->id),
                'cost'           => self::costOf($tenant, $rule->id),
            ]);
        }

        return $items;
    }

    private static function costOf(Tenant $tenant, string $ruleId): ?array
    {
        $counts = self::ruleLogs($tenant)->where('l.automation_rule_id', $ruleId)->whereIn('m.status', Campaigns::REACHED)->where('l.created_at', '>=', self::since())
            ->groupBy('m.channel', 'l.is_notice')->selectRaw('m.channel, l.is_notice, count(*) AS total')->get();

        if ($counts->isEmpty()) {
            return null;
        }

        $result = ['whatsapp' => null, 'email' => null];

        foreach ($counts as $row) {
            if (array_key_exists($row->channel, $result) && ($amount = Flows\FlowCosts::amount($tenant, $row->channel, $row->is_notice ? 'utility' : 'marketing', (int) $row->total)) !== null) {
                $result[$row->channel] = bcadd($result[$row->channel] ?? '0', $amount, MessageWallet::SCALE);
            }
        }

        return $result;
    }

    public static function cost(Tenant $tenant): array
    {
        $settings = Messaging::settings($tenant->id);
        $active = array_values(array_filter(array_keys(self::MESSAGES), fn ($kind) => $settings[$kind]['enabled']));

        if (Surveys::config($tenant)['enabled']) {
            $active[] = 'survey';
        }

        $notices = DB::table('messages')->where('tenant_id', $tenant->id)->whereIn('kind', $active)->whereIn('status', Campaigns::REACHED)
            ->where('created_at', '>=', self::since())->groupBy('channel')->selectRaw('channel, count(*) AS total')->pluck('total', 'channel')->map(fn ($n) => (int) $n)->all();

        return Flows\FlowCosts::board($tenant, [...array_values(Automations::rules($tenant)), ...Flows\FlowRules::custom($tenant)], $notices);
    }

    private static function item(string $id, string $origin, string $type, string $name, string $when, ?string $timing, array $values): array
    {
        return [
            'id'           => $id,
            'origin'       => $origin,
            'origin_label' => self::ORIGINS[$origin],
            'type'         => $type,
            'type_label'   => self::TYPES[$type],
            'name'         => $name,
            'when'         => $when,
            'timing'       => $timing,
        ] + $values + ['steps' => null, 'cost' => null, 'from_notice' => null, 'inside' => 0];
    }

    private static function replacedByRule(string $kind, array $settings, array $rules): bool
    {
        return in_array($kind, Automations::TWINS, true) && $rules[$kind]->is_active && !$settings[$kind]['enabled'];
    }

    private static function offered(Tenant $tenant, ?string $needs): bool
    {
        return match ($needs) {
            null          => true,
            'memberships' => Memberships::enabled($tenant),
            default       => $tenant->hasModule($needs),
        };
    }

    private static function hours(int $hours): string
    {
        return $hours === 1 ? '1 hora' : "{$hours} horas";
    }

    private static function messageTiming(string $kind, array $options): string
    {
        $days = max(1, (int) ($options['days'] ?? 7));

        return match ($kind) {
            'reminder' => self::hours(max(1, (int) ($options['hours'] ?? 24))) . ' antes' . (!empty($options['second']) ? ' y 2 horas antes' : ''),
            'package_low' => 'Cuando le queda 1 sesión',
            'package_expiring', 'membership_expiring' => $days === 1 ? '1 día antes' : "{$days} días antes",
            default => 'Apenas pasa',
        };
    }

    private static function channelProblem(Tenant $tenant, string $channel, ?object $rule = null): ?string
    {
        $email = Messaging::emailReady($tenant->id);
        $whatsapp = WhatsApp::connected($tenant->id);

        if ($channel === 'email') {
            return $email ? null : 'Falta configurar el correo.';
        }

        if (!$whatsapp) {
            return $email ? 'WhatsApp no está conectado: sale por correo.' : 'Falta conectar WhatsApp o configurar el correo.';
        }

        if (!$rule) {
            return $channel === 'both' && !$email ? 'Falta configurar el correo: solo sale por WhatsApp.' : null;
        }

        $template = Automations::template($rule);

        if (!$template) {
            return 'Falta elegir su plantilla de WhatsApp.';
        }

        $row = WhatsAppTemplates::find($tenant->id, $template['name'], $template['language']);

        return $row && $row->status !== 'APPROVED' ? 'Meta aún no aprueba su plantilla de WhatsApp.' : null;
    }

    private static function since(): string
    {
        return now()->subDays(self::DAYS)->toIso8601String();
    }

    private static function kinds(): array
    {
        return [...array_keys(self::MESSAGES), 'survey'];
    }

    private static function sentByKind(Tenant $tenant): array
    {
        return DB::table('messages')->where('tenant_id', $tenant->id)->whereIn('kind', self::kinds())->whereIn('status', Campaigns::REACHED)
            ->where('created_at', '>=', self::since())->groupBy('kind')->selectRaw('kind, count(*) AS total')->pluck('total', 'kind')->map(fn ($n) => (int) $n)->all();
    }

    private static function bookedByKind(Tenant $tenant): array
    {
        return self::followed(DB::table('messages as m')->where('m.tenant_id', $tenant->id)->whereIn('m.kind', array_keys(self::MESSAGES)), 'm')
            ->groupBy('m.kind')->selectRaw('m.kind, count(DISTINCT m.customer_id) AS total')->pluck('total', 'kind')->map(fn ($n) => (int) $n)->all();
    }

    private static function ruleLogs(Tenant $tenant): \Illuminate\Database\Query\Builder
    {
        return DB::table('automation_logs as l')->join('messages as m', 'm.id', '=', 'l.message_id')->where('l.tenant_id', $tenant->id);
    }

    private static function sentByRule(Tenant $tenant): array
    {
        return self::ruleLogs($tenant)->whereIn('m.status', Campaigns::REACHED)->where('l.created_at', '>=', self::since())
            ->groupBy('l.automation_rule_id')->selectRaw('l.automation_rule_id, count(*) AS total')->pluck('total', 'automation_rule_id')->map(fn ($n) => (int) $n)->all();
    }

    private static function bookedByRule(Tenant $tenant): array
    {
        return self::followed(self::ruleLogs($tenant), 'l')
            ->groupBy('l.automation_rule_id')->selectRaw('l.automation_rule_id, count(DISTINCT l.customer_id) AS total')->pluck('total', 'automation_rule_id')->map(fn ($n) => (int) $n)->all();
    }

    private static function followed(\Illuminate\Database\Query\Builder $query, string $from): \Illuminate\Database\Query\Builder
    {
        return $query->join('appointments as a', fn ($j) => $j->on('a.customer_id', '=', "{$from}.customer_id")
            ->whereColumn('a.created_at', '>=', "{$from}.created_at")
            ->whereRaw("a.created_at < {$from}.created_at + interval '" . Automations::BOOKED_DAYS . " days'"))
            ->whereIn('m.status', Campaigns::REACHED)
            ->where("{$from}.created_at", '>=', self::since());
    }
}
