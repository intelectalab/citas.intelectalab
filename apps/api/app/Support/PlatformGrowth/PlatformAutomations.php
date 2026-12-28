<?php

namespace App\Support\PlatformGrowth;

use App\Models\User;
use App\Support\Flows\FlowSteps;
use App\Support\LeadCrm;
use App\Support\MessageRates;
use App\Support\Person;
use App\Support\PlatformInbox\Conversations;
use App\Support\PlatformInbox\Settings;
use App\Support\PlatformMail;
use App\Support\PlatformWhatsApp;
use App\Support\Promotions;
use App\Support\WhatsApp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PlatformAutomations
{
    public const MAX = 30;

    public const DAYS = 30;

    private const GOOD = ['paid', 'came_back', 'created_service', 'topped_up', 'card_added', 'answered'];

    private static array $entries = [];

    public static function find(string $id): object
    {
        $row = Str::isUuid($id) ? DB::table('platform_automations')->where('id', $id)->first() : null;
        abort_unless($row !== null, 404, 'Esa automatización ya no existe.');

        return $row;
    }

    public static function options(): array
    {
        return [
            'triggers'    => collect(Triggers::ALL)->map(fn ($one, $key) => ['key' => $key, 'label' => $one['label'], 'about' => $one['about'], 'notice' => $one['purpose'] === 'notice', 'area' => $one['area'], 'stops' => $one['stops']])->values()->all(),
            'areas'       => collect(Triggers::AREAS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values()->all(),
            'recipes'     => Recipes::list(),
            'step_types'  => collect(Steps::TYPES)->map(fn ($key) => ['key' => $key, 'label' => FlowSteps::TYPES[$key]])->all(),
            'stops'       => collect(Steps::STOPS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values()->all(),
            'conditions'  => ['lead' => Steps::fields('lead'), 'tenant' => Steps::fields('tenant')],
            'variables'   => ['lead' => Texts::list('lead'), 'tenant' => Texts::list('tenant')],
            'templates'   => PlatformCampaigns::templates(),
            'team'        => LeadCrm::team()->map(fn (User $user) => ['id' => $user->id, 'name' => Person::name($user) ?: (string) $user->email])->values()->all(),
            'whatsapp'    => PlatformWhatsApp::enabled(),
            'email'       => Texts::mailReady(),
            'hours'       => Promotions::hours(),
            'max_steps'   => FlowSteps::MAX,
            'sending'     => Settings::sending(),
        ];
    }

    public static function save(?object $current, array $data, User $user): object
    {
        $recipe = !$current && !empty($data['recipe']) ? Recipes::get($data['recipe']) : null;
        $trigger = $recipe['trigger'] ?? $data['trigger_event'] ?? $current?->trigger_event;
        $steps = Steps::clean($trigger, $recipe['steps'] ?? $data['steps'] ?? ($current ? (json_decode($current->steps, true) ?: []) : []));
        $active = $current ? (bool) ($data['active'] ?? $current->is_active) : false;
        $sends = array_values(array_filter($steps, fn ($step) => $step['type'] === 'send'));

        if ($active && ($why = Steps::blocker($steps))) {
            throw ValidationException::withMessages(['steps' => $why]);
        }

        if ($active && !$current->is_active && !Settings::sending()) {
            throw ValidationException::withMessages(['active' => 'Los envíos de la plataforma están apagados. Enciéndelos primero en Automatizaciones.']);
        }

        if ($active && DB::table('platform_automations')->where('trigger_event', $trigger)->where('is_active', true)->where('id', '<>', $current->id)->exists()) {
            throw ValidationException::withMessages(['active' => 'Ya hay otra automatización encendida que empieza igual. Apágala antes de encender esta.']);
        }

        $first = $sends[0] ?? null;
        $values = [
            'name' => trim($data['name'] ?? $recipe['name'] ?? $current->name ?? ''), 'trigger_event' => $trigger, 'steps' => json_encode($steps, JSON_UNESCAPED_UNICODE),
            'channel' => ($first['channel'] ?? 'email') === 'whatsapp' ? 'whatsapp' : 'email', 'category' => array_filter($sends, fn ($step) => $step['purpose'] === 'promo') ? 'marketing' : 'utility',
            'subject' => ($first['subject'] ?? '') ?: null, 'body' => $first['body'] ?? '', 'whatsapp' => ($first['template'] ?? null) ? json_encode($first['template']) : null, 'updated_by' => $user->id, 'updated_at' => now(),
        ];

        if (!$current) {
            if (DB::table('platform_automations')->count() >= self::MAX) {
                throw ValidationException::withMessages(['name' => 'Ya hay ' . self::MAX . ' automatizaciones. Borra una que no uses para crear otra.']);
            }

            $id = (string) Str::orderedUuid();
            DB::table('platform_automations')->insert($values + ['id' => $id, 'is_active' => false, 'created_at' => now()]);

            return self::find($id);
        }

        $starts = $active && (!$current->is_active || $trigger !== $current->trigger_event);
        DB::table('platform_automations')->where('id', $current->id)->update($values + ['is_active' => $active, 'enabled_at' => $starts ? now()->toIso8601String() : ($active ? $current->enabled_at : null), 'version' => (int) $current->version + 1]);

        if ($current->is_active && (!$active || $trigger !== $current->trigger_event)) {
            PlatformFlows::stopAll($current->id);
        }

        return self::find($current->id);
    }

    public static function delete(object $row): void
    {
        DB::transaction(function () use ($row) {
            PlatformFlows::stopAll($row->id);
            DB::table('platform_automations')->where('id', $row->id)->delete();
        });
    }

    private static function entries(string $trigger): int
    {
        return self::$entries[$trigger] ??= count(Triggers::facts((object) ['trigger_event' => $trigger, 'enabled_at' => now()->subDays(self::DAYS)->toIso8601String()]));
    }

    public static function forget(): void
    {
        self::$entries = [];
    }

    public static function estimate(string $trigger, array $steps): array
    {
        $people = self::entries($trigger);
        $total = ['email' => '0', 'whatsapp' => '0'];

        foreach (array_filter($steps, fn ($step) => $step['type'] === 'send') as $step) {
            $channel = $step['channel'] === 'both' ? 'whatsapp' : $step['channel'];
            $category = $channel === 'email' || $step['purpose'] === 'promo' ? 'marketing' : 'utility';
            $total[$channel] = bcadd($total[$channel], bcmul((string) (MessageRates::current($channel, $category)->cost ?? '0'), (string) $people, 6), 6);
        }

        return ['people' => $people, 'email' => $total['email'], 'whatsapp' => $total['whatsapp'], 'total' => bcadd($total['email'], $total['whatsapp'], 6), 'currency' => MessageRates::CURRENCY];
    }

    public static function present(object $row, bool $full = false): array
    {
        $steps = json_decode($row->steps, true) ?: [];
        $trigger = Triggers::ALL[$row->trigger_event] ?? null;
        $since = now()->subDays(self::DAYS)->toIso8601String();
        $runs = DB::table('platform_automation_runs')->where('automation_id', $row->id)->selectRaw(
            "count(*) FILTER (WHERE entered_at >= ?) AS entered, count(*) FILTER (WHERE status = 'waiting') AS inside, count(*) FILTER (WHERE entered_at >= ? AND stop_reason IN ('" . implode("', '", self::GOOD) . "')) AS good",
            [$since, $since],
        )->first();
        $messages = DB::table('platform_messages')->where('automation_id', $row->id)->where('created_at', '>=', $since)
            ->selectRaw("count(*) FILTER (WHERE status IN ('sent', 'simulated', 'delivered', 'read')) AS sent, count(*) FILTER (WHERE status = 'read') AS read, count(*) FILTER (WHERE status = 'failed') AS failed, count(*) FILTER (WHERE status = 'not_sent') AS skipped, coalesce(sum(unit_cost), 0) AS cost")->first();
        $base = [
            'id' => $row->id, 'name' => $row->name, 'trigger_event' => $row->trigger_event, 'trigger_label' => $trigger['label'] ?? $row->trigger_event, 'about' => $trigger['about'] ?? 'tenant', 'area' => $trigger['area'] ?? 'sell', 'area_label' => Triggers::AREAS[$trigger['area'] ?? 'sell'],
            'active' => (bool) $row->is_active, 'steps_count' => count($steps), 'inside' => (int) $runs->inside, 'category' => $row->category, 'blocked' => $row->is_active ? Steps::blocker($steps) : null,
            'month' => ['entered' => (int) $runs->entered, 'good' => (int) $runs->good, 'sent' => (int) $messages->sent, 'read' => (int) $messages->read, 'failed' => (int) $messages->failed, 'skipped' => (int) $messages->skipped, 'cost' => (string) $messages->cost],
            'estimate' => self::estimate($row->trigger_event, $steps),
        ];

        return !$full ? $base : $base + [
            'steps' => $steps, 'enabled_at' => Conversations::iso($row->enabled_at),
            'passed' => self::passed($row->id, count($steps)),
            'stopped' => DB::table('platform_automation_runs')->where('automation_id', $row->id)->where('entered_at', '>=', $since)->whereNotNull('stop_reason')->groupBy('stop_reason')->orderByRaw('count(*) DESC')
                ->selectRaw('stop_reason, count(*) AS total')->get()->map(fn ($one) => ['reason' => $one->stop_reason, 'label' => PlatformFlows::REASONS[$one->stop_reason] ?? $one->stop_reason, 'total' => (int) $one->total])->all(),
        ];
    }

    private static function passed(string $id, int $steps): array
    {
        $rows = DB::table('platform_automation_runs')->where('automation_id', $id)->where('entered_at', '>=', now()->subDays(self::DAYS)->toIso8601String())->groupBy('step')
            ->selectRaw("step, count(*) AS total, count(*) FILTER (WHERE status = 'waiting') AS waiting")->get();

        return array_map(fn (int $i) => ['reached' => (int) $rows->where('step', '>=', $i)->sum('total'), 'waiting' => (int) $rows->where('step', $i)->sum('waiting')], $steps ? range(0, $steps - 1) : []);
    }

    public static function index(): array
    {
        $items = DB::table('platform_automations')->orderByDesc('is_active')->orderBy('created_at')->orderBy('id')->get()->map(fn ($row) => self::present($row))->all();
        $active = array_filter($items, fn ($one) => $one['active']);

        return [
            'items'      => $items,
            'summary'    => ['active' => count($active), 'sent' => array_sum(array_map(fn ($one) => $one['month']['sent'], $items)), 'good' => array_sum(array_map(fn ($one) => $one['month']['good'], $items))],
            'month_cost' => array_reduce($active, fn ($sum, $one) => bcadd($sum, $one['estimate']['total'], 6), '0'),
            'currency'   => MessageRates::CURRENCY,
            'recipes'    => Recipes::list(),
            'sending'    => Settings::sending(),
            'days'       => self::DAYS,
        ];
    }

    public static function test(string $trigger, array $step, User $user): string
    {
        if ($why = Steps::blocker([$step])) {
            throw ValidationException::withMessages(['steps' => Str::ucfirst(Str::after($why, 'Paso 1: '))]);
        }

        $channel = $step['channel'] === 'both' ? 'whatsapp' : $step['channel'];
        $composed = Texts::compose((string) Str::uuid(), $channel, $step, null, false);

        if ($channel === 'email') {
            abort_unless(PlatformMail::trySend((string) $user->email, 'Prueba: ' . $composed['subject'], $composed['body']), 422, 'La prueba no salió: revisa el correo de la plataforma.');

            return 'Te enviamos la prueba a tu correo.';
        }

        if (WhatsApp::phone($user->phone) === '') {
            throw ValidationException::withMessages(['steps' => 'Agrega tu celular en Mi cuenta para recibir la prueba por WhatsApp.']);
        }

        $data = json_decode((string) $composed['template_data'], true);
        $sent = PlatformWhatsApp::direct((string) $user->phone, null, (string) $composed['template'], $data['params'], $data['language']);
        abort_unless($sent['ok'], 422, (string) $sent['message']);

        return 'Te enviamos la prueba a tu WhatsApp.';
    }
}
