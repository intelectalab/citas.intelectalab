<?php

namespace App\Support\Flows;

use App\Models\Tenant;
use App\Models\User;
use App\Support\Automations;
use App\Support\Messaging;
use App\Support\Surveys;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FlowRules
{
    public const MAX_CUSTOM = 20;

    public const NOTICES = [
        'reminder'      => ['trigger' => 'appointment_booked', 'name' => 'Recordar y confirmar'],
        'waitlist_slot' => ['trigger' => 'slot_freed', 'name' => 'Turno liberado'],
        'recall_due'    => ['trigger' => 'recall_due', 'name' => 'Próximo control'],
        'survey'        => ['trigger' => 'appointment_done', 'name' => 'Pedir comentario'],
    ];

    public static function find(Tenant $tenant, string $id): ?object
    {
        return Str::isUuid($id) ? DB::table('automation_rules')->where('tenant_id', $tenant->id)->where('id', $id)->whereNull('deleted_at')->first() : null;
    }

    public static function custom(Tenant $tenant): array
    {
        return FlowEngine::enabled()
            ? DB::table('automation_rules')->where('tenant_id', $tenant->id)->where('is_custom', true)->whereNull('deleted_at')->orderBy('created_at')->get()->all()
            : [];
    }

    public static function starting(Tenant $tenant, string $trigger): array
    {
        $about = FlowTriggers::definition($trigger)['about'] ?? null;

        return [[
            'id' => 's1', 'type' => 'send', 'channel' => 'email', 'purpose' => in_array($about, ['appointment', 'slot', 'deposit', 'recall'], true) && !in_array($trigger, ['after_visit', 'after_service', 'visits_reached'], true) ? 'notice' : 'promo',
            'subject' => '', 'body' => '', 'coupon_id' => null, 'template' => null,
        ]];
    }

    public static function create(Tenant $tenant, User $user, array $data): object
    {
        $notice = isset($data['from_notice']) ? (self::NOTICES[$data['from_notice']] ?? null) : null;
        $trigger = $notice['trigger'] ?? $data['trigger_event'];
        $config = FlowTriggers::cleanConfig($tenant, $trigger, (array) ($data['conditions'] ?? []));
        $steps = $notice ? FlowSteps::fromNotice($tenant, $data['from_notice']) : FlowSteps::clean($tenant, $trigger, ($data['steps'] ?? []) ?: self::starting($tenant, $trigger));
        $id = (string) Str::uuid();

        DB::transaction(function () use ($tenant, $user, $data, $notice, $trigger, $config, $steps, $id) {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 11))', [$tenant->id]);

            if (DB::table('automation_rules')->where('tenant_id', $tenant->id)->where('is_custom', true)->whereNull('deleted_at')->count() >= self::MAX_CUSTOM) {
                throw ValidationException::withMessages(['name' => 'Ya tienes ' . self::MAX_CUSTOM . ' automatizaciones propias. Borra una que no uses para crear otra.']);
            }

            DB::table('automation_rules')->insert(self::columns($trigger, $steps) + [
                'id'            => $id,
                'tenant_id'     => $tenant->id,
                'name'          => trim((string) ($data['name'] ?? '')) ?: ($notice['name'] ?? FlowTriggers::CUSTOM[$trigger]['label']),
                'trigger_event' => $trigger,
                'conditions'    => json_encode((object) $config),
                'repeat_days'   => $data['repeat_days'] ?? FlowTriggers::CUSTOM[$trigger]['repeat'],
                'is_custom'     => true,
                'is_active'     => false,
                'updated_by'    => $user->id,
                'created_at'    => now(),
                'updated_at'    => now(),
            ]);
        });

        return self::find($tenant, $id);
    }

    private static function columns(string $trigger, array $steps): array
    {
        $first = collect($steps)->firstWhere('type', 'send');

        return [
            'steps'    => json_encode($steps),
            'channel'  => FlowSteps::channel($steps),
            'subject'  => $first['subject'] ?? null,
            'body'     => $first['body'] ?? null,
            'coupon_id' => $first['coupon_id'] ?? null,
            'whatsapp' => !empty($first['template']) ? json_encode(['template' => $first['template']['name'], 'language' => $first['template']['language'], 'params' => $first['template']['params']]) : null,
            'replaces' => isset(FlowTriggers::CUSTOM[$trigger]) ? FlowTriggers::replaces($trigger, $steps) : null,
        ];
    }

    public static function update(Tenant $tenant, object $rule, User $user, array $data): array
    {
        $trigger = $rule->is_custom && isset(FlowTriggers::CUSTOM[$data['trigger_event'] ?? '']) ? $data['trigger_event'] : $rule->trigger_event;
        $before = FlowSteps::of($rule);
        $steps = array_key_exists('steps', $data)
            ? FlowSteps::clean($tenant, $trigger, $data['steps'])
            : ($before ?? FlowSteps::fromLegacy($rule, $trigger));
        $config = (array_key_exists('conditions', $data) || $trigger !== $rule->trigger_event) && $rule->is_custom ? FlowTriggers::cleanConfig($tenant, $trigger, (array) ($data['conditions'] ?? [])) : FlowSteps::config($rule);

        if (!$rule->is_custom && isset(Automations::CONDITIONS[$trigger]) && isset($data['condition'])) {
            $definition = Automations::CONDITIONS[$trigger];
            $config[$definition['key']] = max($definition['min'], min($definition['max'], (int) $data['condition']));
        }

        $active = (bool) ($data['active'] ?? $rule->is_active);

        if ($active && ($why = FlowSteps::blocker($tenant, $steps))) {
            throw ValidationException::withMessages([$why['index'] === null ? 'active' : "steps.{$why['index']}" => $why['message']]);
        }

        $changed = json_encode($before) !== json_encode($steps);
        $changes = self::columns($trigger, $steps) + [
            'name'        => $rule->is_custom && filled($data['name'] ?? null) ? trim($data['name']) : $rule->name,
            'trigger_event' => $trigger,
            'conditions'  => json_encode((object) $config),
            'repeat_days' => $data['repeat_days'] ?? $rule->repeat_days,
            'version'     => (int) $rule->version + ($changed ? 1 : 0),
            'is_active'   => $active,
            'enabled_at'  => $active ? ($rule->is_active && $before && $trigger === $rule->trigger_event ? $rule->enabled_at : now()) : null,
            'updated_by'  => $user->id,
            'updated_at'  => now(),
        ];

        $stopped = 0;
        $silenced = null;

        DB::transaction(function () use ($tenant, $rule, $trigger, $user, $changes, $active, &$stopped, &$silenced) {
            DB::table('automation_rules')->where('id', $rule->id)->update($changes);

            if (!$active) {
                $stopped = FlowEngine::stopRule($rule->id);

                return;
            }

            $silenced = self::silence($tenant, $rule->is_custom ? $changes['replaces'] : $trigger, $rule->id, $user);
        });

        return ['rule' => self::find($tenant, $rule->id), 'stopped' => $stopped, 'silenced' => $silenced];
    }

    private static function silence(Tenant $tenant, ?string $kind, string $ruleId, User $user): ?string
    {
        if ($kind === null) {
            return null;
        }

        DB::table('automation_rules')->where('tenant_id', $tenant->id)->where('replaces', $kind)->where('id', '!=', $ruleId)->where('is_active', true)->pluck('id')
            ->each(function ($id) use ($user) {
                DB::table('automation_rules')->where('id', $id)->update(['is_active' => false, 'enabled_at' => null, 'updated_by' => $user->id, 'updated_at' => now()]);
                FlowEngine::stopRule($id);
            });

        if ($kind === 'survey') {
            $config = Surveys::config($tenant);

            if (!$config['enabled']) {
                return null;
            }

            Surveys::saveConfig($tenant, ['enabled' => false] + $config);

            return Messaging::KINDS['survey']['label'];
        }

        $settings = Messaging::settings($tenant->id)[$kind] ?? null;

        if (!$settings || !$settings['enabled'] || (!isset(self::NOTICES[$kind]) && !in_array($kind, Automations::TWINS, true))) {
            return null;
        }

        DB::table('message_settings')->upsert([[
            'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'kind' => $kind, 'enabled' => false,
            'options' => json_encode($settings['options']), 'updated_by' => $user->id, 'created_at' => now(), 'updated_at' => now(),
        ]], ['tenant_id', 'kind'], ['enabled', 'updated_by', 'updated_at']);

        return $settings['label'];
    }

    public static function delete(object $rule, User $user): int
    {
        return DB::transaction(function () use ($rule, $user) {
            DB::table('automation_rules')->where('id', $rule->id)->update(['is_active' => false, 'enabled_at' => null, 'deleted_at' => now(), 'updated_by' => $user->id, 'updated_at' => now()]);

            return FlowEngine::stopRule($rule->id);
        });
    }

    public static function when(object $rule): string
    {
        return FlowTriggers::describe($rule->trigger_event, FlowSteps::config($rule));
    }

    public static function present(Tenant $tenant, object $rule): array
    {
        $steps = FlowSteps::of($rule) ?? FlowSteps::fromLegacy($rule, $rule->trigger_event);
        $definition = FlowTriggers::definition($rule->trigger_event);

        return [
            'id'            => $rule->id,
            'name'          => $rule->name,
            'custom'        => (bool) $rule->is_custom,
            'by_steps'      => FlowSteps::of($rule) !== null,
            'trigger_event' => $rule->trigger_event,
            'trigger_label' => $definition['label'],
            'when'          => self::when($rule),
            'about'         => $definition['about'],
            'conditions'    => (object) FlowSteps::config($rule),
            'condition'     => $rule->is_custom ? null : Automations::condition($rule, $rule->trigger_event),
            'steps'         => $steps,
            'active'        => (bool) $rule->is_active,
            'repeat_days'   => (int) $rule->repeat_days,
            'version'       => (int) $rule->version,
            'inside'        => FlowEngine::inside($rule->id),
            'replaces'      => $rule->replaces ? (Messaging::KINDS[$rule->replaces]['label'] ?? null) : null,
            'problem'       => FlowSteps::blocker($tenant, $steps),
            'enabled_at'    => $rule->enabled_at ? Carbon::parse($rule->enabled_at)->toIso8601String() : null,
        ];
    }
}
