<?php

namespace App\Support\Flows;

use App\Models\Tenant;
use App\Support\Automations;
use App\Support\Campaigns;
use App\Support\CustomerConditions;
use App\Support\Messaging;
use App\Support\RichText;
use App\Support\WhatsApp;
use App\Support\WhatsAppTemplates;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FlowSteps
{
    public const MAX = 12;

    public const MAX_WAIT = 259200;

    public const TYPES = [
        'wait'    => 'Esperar',
        'send'    => 'Enviar un mensaje',
        'stop_if' => 'Detener si ya pasó algo',
        'only_if' => 'Seguir solo si se cumple',
        'task'    => 'Crear una tarea para el equipo',
        'tag'     => 'Poner o quitar una etiqueta',
        'next'    => 'Pasar a la siguiente persona',
    ];

    public const STOPS = [
        'booked'     => 'Ya reservó',
        'confirmed'  => 'Ya confirmó la cita',
        'paid'       => 'Ya pagó',
        'renewed'    => 'Ya renovó',
        'replied'    => 'Ya respondió',
        'slot_taken' => 'El turno ya se ocupó',
    ];

    public const APPOINTMENT_VARS = [
        'Servicio'    => 'Servicio de la cita',
        'Fecha'       => 'Fecha de la cita',
        'Hora'        => 'Hora de la cita',
        'Profesional' => 'Quién atiende',
        'Sede'        => 'Sede de la cita',
        'Código'      => 'Código de la cita',
        'Enlace'      => 'Enlace para confirmar o cancelar la cita',
        'Encuesta'    => 'Enlace para dejar un comentario',
    ];

    public const SLOT_VARS = ['Servicio', 'Fecha', 'Hora', 'Profesional', 'Sede'];

    public static function of(object $rule): ?array
    {
        $steps = is_string($rule->steps ?? null) ? json_decode($rule->steps, true) : ($rule->steps ?? null);

        return is_array($steps) && $steps !== [] ? array_values($steps) : null;
    }

    public static function config(object $rule): array
    {
        return is_string($rule->conditions ?? null) ? (json_decode($rule->conditions, true) ?: []) : (array) ($rule->conditions ?? []);
    }

    public static function variables(string $trigger): array
    {
        $definition = FlowTriggers::definition($trigger);
        $extra = match ($definition['about'] ?? null) {
            'appointment' => self::APPOINTMENT_VARS,
            'slot'        => array_intersect_key(self::APPOINTMENT_VARS, array_flip(self::SLOT_VARS)),
            'deposit'     => ['Servicio' => 'Servicio que quiere reservar', 'Monto' => 'Monto del adelanto', 'Link' => 'Enlace para pagar el adelanto'],
            'recall'      => ['Control' => 'Nombre del control', 'Fecha' => 'Fecha del control'],
            default       => [],
        };

        return ['Nombre' => 'Nombre del cliente', 'Apellido' => 'Apellido del cliente', 'Empresa' => 'Tu empresa', 'Cupón' => 'Código del cupón', 'Portal' => 'Dirección del portal'] + $extra;
    }

    public static function fromLegacy(object $rule, string $key): array
    {
        $steps = [];

        if ((int) $rule->delay_minutes > 0) {
            $steps[] = ['id' => 's1', 'type' => 'wait', 'mode' => 'for', 'minutes' => (int) $rule->delay_minutes];
        }

        $template = Automations::template($rule);
        $steps[] = [
            'id'        => 's' . (count($steps) + 1),
            'type'      => 'send',
            'channel'   => Automations::channelOf($rule) === 'email' ? 'email' : 'both',
            'purpose'   => 'promo',
            'subject'   => (string) $rule->subject,
            'body'      => RichText::toHtml((string) $rule->body),
            'coupon_id' => $rule->coupon_id,
            'template'  => $template,
        ];

        return $steps;
    }

    public static function fromNotice(Tenant $tenant, string $kind): array
    {
        if ($kind === 'survey') {
            $hours = \App\Support\Surveys::config($tenant)['delay_hours'];
            $notice = Messaging::settings($tenant->id)['survey'];

            return array_merge($hours > 0 ? [self::waitStep('s1', 'for', $hours * 60)] : [], [self::noticeStep($tenant, 's2', $notice, 'survey')]);
        }

        $notice = Messaging::settings($tenant->id)[$kind];
        $send = fn (string $id) => self::noticeStep($tenant, $id, $notice, $kind);

        return match ($kind) {
            'reminder' => array_merge(
                [self::waitStep('s1', 'appointment', max(1, (int) ($notice['options']['hours'] ?? 24)) * 60, 'before'), $send('s2')],
                empty($notice['options']['second']) ? [] : [self::waitStep('s3', 'appointment', 120, 'before'), $send('s4')],
            ),
            default => [$send('s1')],
        };
    }

    private static function waitStep(string $id, string $mode, int $minutes, ?string $direction = null): array
    {
        return ['id' => $id, 'type' => 'wait', 'mode' => $mode, 'minutes' => $minutes] + ($direction ? ['direction' => $direction] : []);
    }

    private static function noticeStep(Tenant $tenant, string $id, array $notice, string $kind): array
    {
        $config = WhatsApp::config($tenant->id);
        $template = $config ? WhatsApp::template($config, $kind) : null;

        return [
            'id'        => $id,
            'type'      => 'send',
            'channel'   => WhatsApp::channel($tenant) === 'email' ? 'email' : 'both',
            'purpose'   => 'notice',
            'subject'   => (string) $notice['subject'],
            'body'      => RichText::toHtml((string) $notice['body']),
            'coupon_id' => null,
            'template'  => $template ? $template + ['params' => Messaging::KINDS[$kind]['vars'] ?? []] : null,
        ];
    }

    public static function clean(Tenant $tenant, string $trigger, array $steps): array
    {
        if (count($steps) > self::MAX) {
            self::fail('steps', 'Una automatización tiene hasta ' . self::MAX . ' pasos.');
        }

        $seen = [];

        return array_map(function ($step, $i) use ($tenant, $trigger, &$seen) {
            $step = (array) $step;
            $id = is_string($step['id'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,40}$/', $step['id']) && !isset($seen[$step['id']]) ? $step['id'] : 's' . Str::lower(Str::random(8));
            $seen[$id] = true;

            return ['id' => $id] + self::cleanOne($tenant, $trigger, $step, "steps.{$i}");
        }, $steps, array_keys($steps));
    }

    private static function cleanOne(Tenant $tenant, string $trigger, array $step, string $path): array
    {
        $about = FlowTriggers::definition($trigger)['about'] ?? null;

        switch ($step['type'] ?? null) {
            case 'wait':
                $mode = ($step['mode'] ?? 'for') === 'appointment' ? 'appointment' : 'for';
                $minutes = filter_var($step['minutes'] ?? null, FILTER_VALIDATE_INT);

                if ($mode === 'appointment' && $about !== 'appointment') {
                    self::fail($path, 'Esta automatización no empieza con una cita: elige esperar un tiempo.');
                }

                if ($minutes === false || $minutes < ($mode === 'for' ? 1 : 0) || $minutes > self::MAX_WAIT) {
                    self::fail($path, 'Escribe cuánto se espera, hasta 180 días.');
                }

                return ['type' => 'wait', 'mode' => $mode, 'minutes' => $minutes] + ($mode === 'appointment' ? ['direction' => ($step['direction'] ?? 'before') === 'after' ? 'after' : 'before'] : []);

            case 'send':
                return self::cleanSend($tenant, $trigger, $step, $path);

            case 'stop_if':
                $what = $step['what'] ?? null;

                if (!isset(self::STOPS[$what])) {
                    self::fail($path, 'Elige cuándo se detiene.');
                }

                if (($what === 'confirmed' && $about !== 'appointment') || ($what === 'slot_taken' && $about !== 'slot')) {
                    self::fail($path, '«' . self::STOPS[$what] . '» no se puede usar con el hecho que elegiste para empezar.');
                }

                return ['type' => 'stop_if', 'what' => $what];

            case 'only_if':
                $what = $step['what'] ?? 'condition';

                if ($what === 'accepts_promos') {
                    return ['type' => 'only_if', 'what' => 'accepts_promos'];
                }

                if ($what === 'rating_lte') {
                    $stars = filter_var($step['value'] ?? null, FILTER_VALIDATE_INT);

                    if ($about !== 'appointment' || $stars === false || $stars < 1 || $stars > 5) {
                        self::fail($path, $about !== 'appointment' ? 'La nota solo se puede revisar cuando la automatización empieza con una cita.' : 'Elige de 1 a 5 estrellas.');
                    }

                    return ['type' => 'only_if', 'what' => 'rating_lte', 'value' => $stars];
                }

                return ['type' => 'only_if', 'what' => 'condition', 'condition' => CustomerConditions::one($tenant, (array) ($step['condition'] ?? []), $path)];

            case 'task':
                $title = trim((string) ($step['title'] ?? ''));
                $who = $step['assigned_to'] ?? null;
                $due = filter_var($step['due_hours'] ?? 24, FILTER_VALIDATE_INT);

                if ($title === '' || mb_strlen($title) > 160) {
                    self::fail($path, 'Escribe qué hay que hacer, en hasta 160 letras.');
                }

                if ($who && (!Str::isUuid((string) $who) || !DB::table('users')->where('tenant_id', $tenant->id)->where('id', $who)->where('status', 'active')->exists())) {
                    self::fail($path, 'Elige a alguien activo de tu equipo.');
                }

                if ($due === false || $due < 0 || $due > 2160) {
                    self::fail($path, 'Elige un plazo de hasta 90 días.');
                }

                return ['type' => 'task', 'title' => $title, 'assigned_to' => $who ?: null, 'due_hours' => $due];

            case 'tag':
                $tag = $step['tag_id'] ?? null;

                if (!is_string($tag) || !Str::isUuid($tag) || !DB::table('customer_tags')->where('tenant_id', $tenant->id)->where('id', $tag)->exists()) {
                    self::fail($path, 'Elige la etiqueta.');
                }

                return ['type' => 'tag', 'action' => ($step['action'] ?? 'add') === 'remove' ? 'remove' : 'add', 'tag_id' => $tag];

            case 'next':
                if ($about !== 'slot') {
                    self::fail($path, 'Pasar a la siguiente persona solo sirve cuando se libera un turno.');
                }

                return ['type' => 'next'];
        }

        self::fail($path, 'Elige un paso de la lista.');
    }

    private static function cleanSend(Tenant $tenant, string $trigger, array $step, string $path): array
    {
        $channel = in_array($step['channel'] ?? null, Automations::CHANNELS, true) ? $step['channel'] : 'email';
        $purpose = ($step['purpose'] ?? 'promo') === 'notice' ? 'notice' : 'promo';
        $subject = trim((string) ($step['subject'] ?? ''));
        $body = (string) ($step['body'] ?? '');
        $couponId = $step['coupon_id'] ?? null;
        $vars = self::variables($trigger);

        if ($purpose === 'notice' && !in_array(FlowTriggers::definition($trigger)['about'] ?? null, FlowTriggers::NOTICE_ABOUT, true)) {
            self::fail($path, 'Un aviso habla de una cita, un turno, un pago o algo que ya compró. Este mensaje es una promoción.');
        }

        if ($purpose === 'notice' && $couponId) {
            self::fail($path, 'Un aviso no lleva cupón: con cupón es una promoción.');
        }

        if (mb_strlen($subject) > 200 || mb_strlen($body) > 20000) {
            self::fail($path, 'El mensaje es muy largo.');
        }

        if ($couponId && (!is_string($couponId) || !Str::isUuid($couponId) || !DB::table('coupons')->where('tenant_id', $tenant->id)->where('id', $couponId)->exists())) {
            self::fail($path, 'Ese cupón ya no existe. Elige otro.');
        }

        $template = (array) ($step['template'] ?? []);
        $clean = null;

        if ($channel !== 'email' && !empty($template['name'])) {
            $params = array_values((array) ($template['params'] ?? []));
            $allowed = $vars + ['Baja' => ''] + ($purpose === 'notice' ? array_fill_keys(array_merge(...array_values(array_map(fn ($k) => $k['vars'], Messaging::KINDS))), '') : []);

            if (!preg_match('/^[a-z0-9_]{1,512}$/', (string) $template['name']) || !preg_match('/^[A-Za-z]{2,3}(_[A-Za-z]{2,4})?$/', (string) (($template['language'] ?? null) ?: 'es'))) {
                self::fail($path, 'Elige una plantilla de WhatsApp de la lista.');
            }

            if (count($params) > Campaigns::WA_MAX_PARAMS + 6 || array_filter($params, fn ($p) => !is_string($p) || !isset($allowed[$p]))) {
                self::fail($path, 'Uno de los datos de la plantilla no sirve para esta automatización. Elígelo de la lista.');
            }

            $clean = ['name' => (string) $template['name'], 'language' => ($template['language'] ?? null) ?: 'es', 'params' => $params];
        }

        if (!$couponId && (str_contains($body . $subject, '[Cupón]') || in_array('Cupón', $clean['params'] ?? [], true))) {
            self::fail($path, 'El mensaje usa el dato [Cupón], pero no elegiste un cupón.');
        }

        return [
            'type'      => 'send',
            'channel'   => $channel,
            'purpose'   => $purpose,
            'subject'   => $subject,
            'body'      => $body !== '' ? RichText::normalize($body) : '',
            'coupon_id' => $couponId ?: null,
            'template'  => $clean,
        ];
    }

    public static function blocker(Tenant $tenant, array $steps): ?array
    {
        if (!array_filter($steps, fn ($s) => in_array($s['type'], ['send', 'task'], true))) {
            return ['index' => null, 'message' => 'Agrega al menos un mensaje o una tarea antes de encenderla.'];
        }

        $email = Messaging::emailReady($tenant->id);
        $whatsapp = WhatsApp::connected($tenant->id);

        foreach ($steps as $i => $step) {
            if ($step['type'] !== 'send') {
                continue;
            }

            $n = $i + 1;

            if ($step['channel'] !== 'email') {
                if (!$whatsapp) {
                    return ['index' => $i, 'message' => "Paso {$n}: conecta el WhatsApp de tu empresa o cambia este mensaje a correo."];
                }

                if (empty($step['template'])) {
                    return ['index' => $i, 'message' => "Paso {$n}: elige una plantilla de WhatsApp aprobada por Meta."];
                }

                if ($why = WhatsAppTemplates::check($tenant, WhatsApp::config($tenant->id), $step['template']['name'], $step['template']['language'])) {
                    return ['index' => $i, 'message' => "Paso {$n}: {$why}"];
                }
            }

            if ($step['channel'] !== 'whatsapp') {
                if (!$email && $step['channel'] === 'email') {
                    return ['index' => $i, 'message' => "Paso {$n}: configura el correo de tu empresa en Configuración → Correo."];
                }

                if ($step['subject'] === '' || trim(RichText::toText($step['body'])) === '') {
                    return ['index' => $i, 'message' => "Paso {$n}: escribe el asunto y el mensaje del correo."];
                }
            }
        }

        return null;
    }

    public static function isPromo(array $steps): bool
    {
        return (bool) array_filter($steps, fn ($s) => $s['type'] === 'send' && $s['purpose'] === 'promo');
    }

    public static function onlyPromo(array $steps): bool
    {
        return self::isPromo($steps) && !array_filter($steps, fn ($s) => $s['type'] === 'task' || ($s['type'] === 'send' && $s['purpose'] === 'notice'));
    }

    public static function channel(array $steps): string
    {
        $channels = array_unique(array_merge(...array_map(fn ($s) => $s['type'] === 'send' ? Campaigns::channelsOf($s['channel']) : [], $steps) ?: [[]]));

        return count($channels) > 1 ? 'both' : ($channels === [] ? 'email' : reset($channels));
    }

    private static function fail(string $path, string $message): never
    {
        throw ValidationException::withMessages([$path => $message]);
    }
}
