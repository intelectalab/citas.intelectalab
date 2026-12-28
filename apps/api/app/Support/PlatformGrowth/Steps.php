<?php

namespace App\Support\PlatformGrowth;

use App\Support\Flows\FlowSteps;
use App\Support\LeadCrm;
use App\Support\RichText;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class Steps
{
    public const TYPES = ['wait', 'send', 'stop_if', 'only_if', 'task'];

    public const STOPS = [
        'paid'            => 'Ya pagó',
        'came_back'       => 'Ya volvió a entrar',
        'created_service' => 'Ya creó un servicio',
        'replied'         => 'Ya respondió',
        'topped_up'       => 'Ya recargó su saldo',
        'card_added'      => 'Ya puso su tarjeta en Meta',
        'answered'        => 'Ya le respondieron',
    ];

    private const MAX_TASK_HOURS = 4320;

    private static function fail(string $path, string $message): never
    {
        throw ValidationException::withMessages([$path => $message]);
    }

    public static function fields(string $about): array
    {
        return array_values(array_filter(Audience::fields(), fn ($field) => $field['about'] === $about && $field['key'] !== 'risk'));
    }

    public static function clean(string $trigger, array $steps): array
    {
        if (count($steps) > FlowSteps::MAX) {
            self::fail('steps', 'Una automatización tiene hasta ' . FlowSteps::MAX . ' pasos.');
        }

        $seen = [];

        return array_map(function ($step, $i) use ($trigger, &$seen) {
            $step = (array) $step;
            $id = is_string($step['id'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,40}$/', $step['id']) && !isset($seen[$step['id']]) ? $step['id'] : 's' . Str::lower(Str::random(8));
            $seen[$id] = true;

            return ['id' => $id] + self::one($trigger, $step, "steps.{$i}");
        }, array_values($steps), array_keys(array_values($steps)));
    }

    private static function one(string $trigger, array $step, string $path): array
    {
        $definition = Triggers::ALL[$trigger];
        $about = $definition['about'];

        switch ($step['type'] ?? null) {
            case 'wait':
                $demo = ($step['mode'] ?? 'for') === 'appointment';
                $minutes = filter_var($step['minutes'] ?? null, FILTER_VALIDATE_INT);

                if ($demo && $trigger !== 'demo_scheduled') {
                    self::fail($path, 'Esta automatización no empieza con una demostración: elige esperar un tiempo.');
                }

                if ($minutes === false || $minutes < ($demo ? 0 : 1) || $minutes > FlowSteps::MAX_WAIT) {
                    self::fail($path, 'Escribe cuánto se espera, hasta 180 días.');
                }

                return ['type' => 'wait', 'mode' => $demo ? 'appointment' : 'for', 'minutes' => $minutes] + ($demo ? ['direction' => ($step['direction'] ?? 'before') === 'after' ? 'after' : 'before'] : []);

            case 'send':
                $channel = in_array($step['channel'] ?? null, ['email', 'whatsapp', 'both'], true) ? $step['channel'] : self::fail($path, 'Elige por dónde sale el mensaje.');
                $purpose = ($step['purpose'] ?? null) === 'notice' ? 'notice' : 'promo';

                if ($purpose === 'notice' && $definition['purpose'] !== 'notice') {
                    self::fail($path, 'Este mensaje es una promoción: solo puede llegarle a quien las aceptó.');
                }

                if (mb_strlen((string) ($step['subject'] ?? '')) > 200 || mb_strlen((string) ($step['body'] ?? '')) > 60000) {
                    self::fail($path, 'El asunto o el mensaje es muy largo.');
                }

                return [
                    'type' => 'send', 'channel' => $channel, 'purpose' => $purpose, 'subject' => trim((string) ($step['subject'] ?? '')), 'body' => RichText::normalize((string) ($step['body'] ?? '')), 'coupon_id' => null,
                    'template' => $channel === 'email' ? null : Texts::template($step['template'] ?? null, $path, Texts::variables($about)),
                ];

            case 'stop_if':
                $what = $step['what'] ?? null;

                return in_array($what, $definition['stops'], true) ? ['type' => 'stop_if', 'what' => $what] : self::fail($path, 'Elige cuándo se detiene.');

            case 'only_if':
                if (($step['what'] ?? 'condition') === 'accepts_promos') {
                    return ['type' => 'only_if', 'what' => 'accepts_promos'];
                }

                $condition = Audience::conditions([(array) ($step['condition'] ?? [])], $about, $path)[0];

                return $condition['field'] === 'risk' ? self::fail($path, 'Elige otra condición.') : ['type' => 'only_if', 'what' => 'condition', 'condition' => $condition];

            case 'task':
                $title = trim((string) ($step['title'] ?? ''));
                $hours = filter_var($step['due_hours'] ?? 24, FILTER_VALIDATE_INT);
                $owner = ($step['assigned_to'] ?? null) ?: null;

                if ($title === '' || mb_strlen($title) > 80) {
                    self::fail($path, 'Escribe qué hay que hacer, en 80 letras o menos.');
                }

                if ($hours === false || $hours < 1 || $hours > self::MAX_TASK_HOURS) {
                    self::fail($path, 'Escribe el plazo de la tarea.');
                }

                if ($owner && !LeadCrm::team()->contains('id', $owner)) {
                    self::fail($path, 'Elige a una persona del equipo.');
                }

                return ['type' => 'task', 'title' => $title, 'assigned_to' => $owner, 'due_hours' => $hours];

            default:
                self::fail($path, 'Ese paso no se puede usar aquí.');
        }
    }

    public static function blocker(array $steps): ?string
    {
        if (!array_filter($steps, fn ($step) => in_array($step['type'], ['send', 'task'], true))) {
            return 'Agrega al menos un mensaje o una tarea antes de encenderla.';
        }

        foreach ($steps as $i => $step) {
            if ($step['type'] !== 'send') {
                continue;
            }

            $channels = $step['channel'] === 'both' ? ['whatsapp', 'email'] : [$step['channel']];

            foreach ($channels as $channel) {
                $why = Texts::channelProblem($channel) ?? ($channel === 'whatsapp' ? Texts::templateProblem($step['template'], $step['purpose'] === 'promo') : (Texts::written($step['subject'], $step['body']) ? null : 'escribe el asunto y el mensaje del correo.'));

                if ($why) {
                    return 'Paso ' . ($i + 1) . ': ' . $why;
                }
            }
        }

        return null;
    }
}
