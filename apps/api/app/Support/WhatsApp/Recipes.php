<?php

namespace App\Support\WhatsApp;

use App\Models\Tenant;
use App\Models\User;
use App\Support\Automations;
use App\Support\Coupons;
use App\Support\Flows\FlowRules;
use App\Support\Flows\FlowSteps;
use App\Support\Flows\FlowTriggers;
use App\Support\Surveys;
use App\Support\Waitlist;
use App\Support\WhatsApp;
use App\Support\WhatsAppTemplates;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class Recipes
{
    private const HOUR = 60;

    private const DAY = 1440;

    private const AWAY = [
        'barber' => 35, 'nails' => 35, 'grooming' => 45, 'fitness' => 21, 'dental' => 180, 'vet' => 180, 'tattoo' => 180, 'medical' => 120,
        'podiatry' => 60, 'nutrition' => 45, 'physio' => 30, 'psychology' => 30, 'kids_therapy' => 30, 'dog_training' => 45,
    ];

    private const SUBJECTS = [
        'reminder'        => 'Recordatorio de tu cita en [Empresa]',
        'reminder_second' => 'Falta confirmar tu cita en [Empresa]',
        'waitlist'        => 'Se liberó un horario en [Empresa]',
        'no_show'         => '¿Reprogramamos tu cita en [Empresa]?',
        'inactive'        => 'Te esperamos de nuevo en [Empresa]',
        'inactive_coupon' => 'Un cupón para tu próxima visita',
        'recall'          => 'Se acerca tu control en [Empresa]',
        'first_thanks'    => 'Gracias por elegir [Empresa]',
        'first_return'    => '¿Agendamos tu próxima visita?',
        'birthday_soon'   => 'Se acerca tu cumpleaños',
        'birthday_after'  => 'Celebra con nosotros',
        'visits_gift'     => 'Un regalo por tus visitas',
        'package_low'     => 'A tu paquete le queda poco',
        'deposit'         => 'Falta el adelanto de tu reserva',
        'survey'          => '¿Cómo te fue en [Empresa]?',
    ];

    public static function all(Tenant $tenant): array
    {
        $slug = (string) DB::table('business_types')->where('id', $tenant->business_type_id)->value('slug');
        $away = self::AWAY[$slug] ?? 60;
        $wait = fn (int $minutes) => ['type' => 'wait', 'mode' => 'for', 'minutes' => $minutes];
        $stop = fn (string $what) => ['type' => 'stop_if', 'what' => $what];
        $notice = fn (string $starter) => ['type' => 'send', 'purpose' => 'notice', 'starter' => $starter];
        $promo = fn (string $starter) => ['type' => 'send', 'purpose' => 'promo', 'starter' => $starter];
        $task = fn (string $title) => ['type' => 'task', 'title' => $title, 'due_hours' => 24];
        $tag = fn (string $name) => ['type' => 'tag', 'action' => 'add', 'tag' => $name];

        $recipes = [
            'confirm' => ['group' => 'citas', 'name' => 'Recordar y confirmar', 'about' => 'Avisa un día antes, insiste a quien no confirma y le pide a tu equipo que llame.', 'trigger' => 'appointment_booked',
                'steps' => [['type' => 'wait', 'mode' => 'appointment', 'direction' => 'before', 'minutes' => self::DAY], $notice('reminder'), $wait(3 * self::HOUR), $stop('confirmed'), $notice('reminder_second'), $wait(2 * self::HOUR), $stop('confirmed'), $task('Llamar para confirmar la cita')]],
            'slot' => ['group' => 'citas', 'name' => 'Turno liberado', 'about' => 'Ofrece el horario a la lista de espera, de a una persona, hasta que alguien lo tome.', 'trigger' => 'slot_freed', 'on' => fn () => Waitlist::enabled($tenant),
                'steps' => [$notice('waitlist'), $wait(20), $stop('slot_taken'), ['type' => 'next']]],
            'no_show' => ['group' => 'citas', 'name' => 'No vino', 'about' => 'Invita a reprogramar a quien faltó y lo marca con una etiqueta.', 'trigger' => 'no_show',
                'steps' => [$wait(2 * self::HOUR), $notice('no_show'), $tag('No vino')]],
            'come_back' => ['group' => 'volver', 'name' => 'Dejó de venir', 'about' => "Invita a volver tras {$away} días y, si no reserva, le regala un cupón.", 'trigger' => 'days_without_visit', 'conditions' => ['days' => $away], 'coupon' => true,
                'steps' => [$promo('inactive'), $wait(5 * self::DAY), $stop('booked'), $promo('inactive_coupon'), $wait(7 * self::DAY), $stop('booked'), $tag('Por recuperar')]],
            'recall' => ['group' => 'volver', 'name' => 'Próximo control', 'about' => 'Avisa que se acerca el control y le pide a tu equipo que llame si no reserva.', 'trigger' => 'recall_due', 'conditions' => ['days' => 7],
                'steps' => [$notice('recall'), $wait(4 * self::DAY), $stop('booked'), $task('Llamar para agendar su control')]],
            'first_visit' => ['group' => 'fidelizar', 'name' => 'Primera visita', 'about' => 'Agradece la primera visita e invita a volver a los 20 días.', 'trigger' => 'first_visit',
                'steps' => [$wait(3 * self::HOUR), $promo('first_thanks'), $wait(20 * self::DAY), $stop('booked'), $promo('first_return')]],
            'birthday' => ['group' => 'fidelizar', 'name' => 'Cumpleaños', 'about' => 'Saluda una semana antes y lo recuerda si no reserva.', 'trigger' => 'birthday_before', 'conditions' => ['days' => 7],
                'steps' => [$promo('birthday_soon'), $wait(10 * self::DAY), $stop('booked'), $promo('birthday_after')]],
            'visits' => ['group' => 'fidelizar', 'name' => 'Visita 10', 'about' => 'Marca a quien ya vino 10 veces y le regala un cupón.', 'trigger' => 'visits_reached', 'conditions' => ['visits' => 10], 'coupon' => true,
                'steps' => [$tag('Frecuente'), $promo('visits_gift')]],
            'package' => ['group' => 'cobros', 'name' => 'Paquete por acabarse', 'about' => 'Avisa que quedan pocas sesiones y le pide a tu equipo que llame si no renueva.', 'trigger' => 'package_low', 'on' => fn () => $tenant->hasModule('packages'),
                'steps' => [$notice('package_low'), $wait(7 * self::DAY), $stop('renewed'), $task('Llamar para renovar su paquete')]],
            'deposit' => ['group' => 'cobros', 'name' => 'Adelanto sin pagar', 'about' => 'Recuerda el adelanto a quien reservó en línea y no pagó.', 'trigger' => 'deposit_pending',
                'steps' => [$wait(15), $stop('paid'), $notice('deposit')]],
            'survey' => ['group' => 'opiniones', 'name' => 'Pedir comentario', 'about' => 'Pide un comentario a todos. Si la nota es baja, tu equipo recibe una tarea para llamar.', 'trigger' => 'appointment_done', 'on' => fn () => Surveys::available($tenant),
                'steps' => [$wait(2 * self::HOUR), $notice('survey'), $wait(self::DAY), ['type' => 'only_if', 'what' => 'rating_lte', 'value' => 3], $task('Llamar: dejó una nota baja')]],
        ];

        return array_filter($recipes, fn ($recipe) => !isset($recipe['on']) || $recipe['on']());
    }

    private static function starters(array $recipe): array
    {
        return array_values(array_filter(array_column($recipe['steps'], 'starter')));
    }

    public static function list(Tenant $tenant): array
    {
        $connected = WhatsApp::connected($tenant->id);
        $rules = DB::table('automation_rules')->where('tenant_id', $tenant->id)->whereNotNull('steps')->whereNull('deleted_at')->orderBy('created_at')->get();

        return collect(self::all($tenant))->map(function ($recipe, $key) use ($tenant, $connected, $rules) {
            $keys = self::starters($recipe);
            $templates = StarterTemplates::list($tenant, $keys);
            $states = array_map(fn ($item) => $item['template']['status'] ?? null, $templates);
            $made = $rules->first(fn ($rule) => self::from($rule, $key, $recipe));

            return [
                'key'            => $key,
                'group'          => $recipe['group'],
                'name'           => $recipe['name'],
                'about'          => $recipe['about'],
                'trigger'        => $recipe['trigger'],
                'needs_coupon'   => !empty($recipe['coupon']),
                'notes'          => self::isPromo($recipe) ? 'Las promociones solo llegan a quien aceptó recibirlas.' : null,
                'created'        => $made ? ['id' => $made->id, 'active' => (bool) $made->is_active] : null,
                'template_state' => match (true) {
                    !$connected                                                       => 'email',
                    count(array_filter($states, fn ($s) => $s === 'APPROVED')) === count($states) => 'ready',
                    in_array(null, $states, true) || in_array('REJECTED', $states, true) => 'missing',
                    default                                                           => 'pending',
                },
                'templates'      => $templates,
                'steps'          => array_map(fn ($step) => ['type' => $step['type'], 'text' => self::describe($step)], $recipe['steps']),
            ];
        })->values()->all();
    }

    private static function from(object $rule, string $key, array $recipe): bool
    {
        return $rule->trigger_event === $recipe['trigger']
            && (!$rule->is_custom || (FlowSteps::config($rule)['recipe'] ?? null) === $key || $rule->name === $recipe['name']);
    }

    private static function isPromo(array $recipe): bool
    {
        return in_array('promo', array_column($recipe['steps'], 'purpose'), true);
    }

    private static function describe(array $step): string
    {
        return match ($step['type']) {
            'wait'    => ($step['mode'] === 'appointment' ? self::span($step['minutes']) . ' antes de la cita' : 'Esperar ' . self::span($step['minutes'])),
            'send'    => 'Enviar «' . StarterTemplates::definitions()[$step['starter']]['label'] . '»',
            'stop_if' => 'Terminar si: ' . mb_strtolower(FlowSteps::STOPS[$step['what']]),
            'only_if' => "Seguir solo si dio {$step['value']} estrellas o menos",
            'task'    => 'Tarea para tu equipo: ' . $step['title'],
            'tag'     => "Poner la etiqueta «{$step['tag']}»",
            default   => 'Pasar a la siguiente persona en espera',
        };
    }

    private static function span(int $minutes): string
    {
        [$n, $one, $many] = match (true) {
            $minutes % self::DAY === 0  => [intdiv($minutes, self::DAY), 'día', 'días'],
            $minutes % self::HOUR === 0 => [intdiv($minutes, self::HOUR), 'hora', 'horas'],
            default                     => [$minutes, 'minuto', 'minutos'],
        };

        return "{$n} " . ($n === 1 ? $one : $many);
    }

    public static function create(Tenant $tenant, User $user, string $key, ?string $couponId): object
    {
        $recipe = self::all($tenant)[$key] ?? null;
        abort_unless($recipe !== null, 404, 'No encontramos esa automatización.');

        if (!empty($recipe['coupon'])) {
            $coupon = $couponId ? DB::table('coupons')->where('tenant_id', $tenant->id)->where('id', $couponId)->first() : null;

            if (!$coupon || !in_array(Coupons::state($coupon), ['valid', 'scheduled'], true)) {
                throw ValidationException::withMessages(['coupon_id' => 'Elige el cupón que vas a regalar.']);
            }
        }

        return DB::transaction(function () use ($tenant, $user, $key, $recipe, $couponId) {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 12))', [$tenant->id]);
            $conditions = $recipe['conditions'] ?? [];
            $custom = isset(FlowTriggers::CUSTOM[$recipe['trigger']]);
            $same = $custom
                ? DB::table('automation_rules')->where('tenant_id', $tenant->id)->where('is_custom', true)->whereNull('deleted_at')->get()->first(fn ($rule) => self::from($rule, $key, $recipe))
                : Automations::rules($tenant)[$recipe['trigger']];

            abort_if($custom && $same, 409, 'Ya tienes esta automatización. Ábrela para cambiarla.');
            abort_if(!$custom && ($same->is_active || FlowSteps::of($same) !== null), 409, 'Ya usas esta automatización. Apágala y ábrela para cambiarla.');

            $steps = self::steps($tenant, $recipe, $couponId);

            if (!$custom) {
                return FlowRules::update($tenant, $same, $user, ['steps' => $steps, 'active' => false])['rule'];
            }

            $rule = FlowRules::create($tenant, $user, ['trigger_event' => $recipe['trigger'], 'name' => $recipe['name'], 'conditions' => $conditions, 'steps' => $steps]);
            DB::table('automation_rules')->where('id', $rule->id)->update(['conditions' => DB::raw("conditions || jsonb_build_object('recipe', " . DB::connection()->getPdo()->quote($key) . '::text)')]);

            return FlowRules::find($tenant, $rule->id);
        });
    }

    private static function steps(Tenant $tenant, array $recipe, ?string $couponId): array
    {
        $connected = WhatsApp::connected($tenant->id);
        $starters = collect(StarterTemplates::list($tenant, self::starters($recipe)))->keyBy('key');

        return array_map(function ($step, $i) use ($tenant, $connected, $starters, $couponId) {
            $id = ['id' => 's' . ($i + 1)];

            if ($step['type'] === 'tag') {
                return $id + ['type' => 'tag', 'action' => $step['action'], 'tag_id' => self::tag($tenant, $step['tag'])];
            }

            if ($step['type'] !== 'send') {
                return $id + $step;
            }

            $starter = $starters[$step['starter']];
            $body = $starter['body'];
            $withCoupon = str_contains($body, '[Cupón]');
            $name = $starter['template']['name'] ?? $starter['name'];

            return $id + [
                'type'      => 'send',
                'channel'   => $connected ? 'both' : 'email',
                'purpose'   => $step['purpose'],
                'subject'   => self::SUBJECTS[$step['starter']],
                'body'      => '<p>' . e(trim(str_replace(StarterTemplates::STOP, '', $body))) . '</p>',
                'coupon_id' => $withCoupon ? $couponId : null,
                'template'  => $connected ? [
                    'name'     => $name,
                    'language' => StarterTemplates::LANGUAGE,
                    'params'   => WhatsAppTemplates::vars($tenant->id, $name, StarterTemplates::LANGUAGE) ?? StarterTemplates::compile($step['starter'], $body)['vars'],
                ] : null,
            ];
        }, $recipe['steps'], array_keys($recipe['steps']));
    }

    private static function tag(Tenant $tenant, string $name): string
    {
        $id = DB::table('customer_tags')->where('tenant_id', $tenant->id)->whereRaw('lower(name) = lower(?)', [$name])->value('id');

        if (!$id) {
            $id = (string) Str::uuid();
            DB::table('customer_tags')->insert(['id' => $id, 'tenant_id' => $tenant->id, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    }

    public static function templateChanged(Tenant $tenant, string $starter, object $row, array $vars): void
    {
        $names = array_unique([$row->name, StarterTemplates::definitions()[$starter]['name']]);
        $subject = self::SUBJECTS[$starter] ?? null;

        foreach (DB::table('automation_rules')->where('tenant_id', $tenant->id)->whereNotNull('steps')->whereNull('deleted_at')->where('is_active', false)->get() as $rule) {
            $steps = FlowSteps::of($rule) ?? [];
            $changed = false;

            foreach ($steps as $i => $step) {
                $template = $step['template'] ?? null;

                if ($template && in_array($template['name'], $names, true) && $template['language'] === $row->language && ($template['name'] === $row->name || $step['subject'] === $subject)) {
                    $steps[$i]['template'] = ['name' => $row->name, 'language' => $row->language, 'params' => $vars];
                    $changed = true;
                }
            }

            if ($changed) {
                DB::table('automation_rules')->where('id', $rule->id)->update(['steps' => json_encode($steps), 'updated_at' => now()]);
            }
        }
    }
}
