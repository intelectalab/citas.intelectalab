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
            ]);
        }

        return $items;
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
        ] + $values;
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
