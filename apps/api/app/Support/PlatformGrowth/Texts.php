<?php

namespace App\Support\PlatformGrowth;

use App\Support\Campaigns;
use App\Support\PlatformInbox\Outbox;
use App\Support\PlatformMail;
use App\Support\PlatformWhatsApp;
use App\Support\RichText;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class Texts
{
    public const VARIABLES = [
        'Nombre'    => 'Nombre de la persona',
        'Negocio'   => 'Nombre de su negocio',
        'Plan'      => 'Plan que tiene',
        'Producto'  => 'Nombre del sistema',
        'Panel'     => 'Enlace para entrar al sistema',
        'Vence'     => 'Día en que termina su plan o su prueba',
        'Demo'      => 'Día y hora de su demostración',
    ];

    public const MAX_PARAMS = 10;

    public static function variables(string $about): array
    {
        return array_diff_key(self::VARIABLES, array_flip($about === 'lead' ? ['Plan', 'Vence'] : ['Demo']));
    }

    public static function list(string $about): array
    {
        return collect(self::variables($about))->map(fn ($label, $key) => ['key' => $key, 'token' => "[{$key}]", 'label' => $label])->values()->all();
    }

    public static function values(?object $person): array
    {
        $day = fn (?string $at, string $format) => $at ? Carbon::parse($at)->setTimezone(Audience::zone())->locale('es')->isoFormat($format) : '';

        return [
            'Nombre'   => $person->first_name ?? 'Rosa',
            'Negocio'  => ($person->business ?? '') ?: 'tu negocio',
            'Plan'     => ($person->plan ?? '') ?: '',
            'Producto' => PlatformMail::productName(),
            'Panel'    => rtrim((string) config('app.frontend_url'), '/') . '/login',
            'Vence'    => $day($person->ends_at ?? null, 'D [de] MMMM'),
            'Demo'     => $day($person->demo_at ?? null, 'dddd D [de] MMMM, h:mm a'),
        ];
    }

    public static function template(mixed $raw, string $path, array $allowed): ?array
    {
        if (!is_array($raw) || blank($raw['name'] ?? null)) {
            return null;
        }

        $params = array_values((array) ($raw['params'] ?? []));
        $language = ($raw['language'] ?? null) ?: 'es';

        if (!is_string($raw['name']) || !preg_match('/^[a-z0-9_]{1,120}$/', $raw['name']) || !is_string($language) || !preg_match('/^[A-Za-z]{2,3}(_[A-Za-z]{2,4})?$/', $language)) {
            throw ValidationException::withMessages([$path => 'Elige una plantilla de WhatsApp de la lista.']);
        }

        if (count($params) > self::MAX_PARAMS || array_filter($params, fn ($p) => !is_string($p) || !isset($allowed[$p]))) {
            throw ValidationException::withMessages([$path => 'Uno de los datos de la plantilla no sirve aquí. Elígelo de la lista.']);
        }

        return ['name' => $raw['name'], 'language' => $language, 'params' => $params];
    }

    public static function templateProblem(?array $template, bool $promo): ?string
    {
        if (!$template) {
            return 'elige una plantilla de WhatsApp aprobada por Meta.';
        }

        $found = Outbox::template($template['name'], $template['language']);

        return match (true) {
            ($found['status'] ?? null) !== 'APPROVED'                              => "la plantilla «{$template['name']}» no está aprobada por Meta.",
            count($template['params']) < (int) ($found['params'] ?? 0)             => "completa los datos de la plantilla «{$template['name']}».",
            !$promo && strtoupper((string) ($found['category'] ?? '')) === 'MARKETING' => "la plantilla «{$template['name']}» es de promociones y este mensaje es un aviso.",
            default                                                                => null,
        };
    }

    public static function mailReady(): bool
    {
        return PlatformMail::$outbox !== null || PlatformMail::ready();
    }

    public static function channelProblem(string $channel): ?string
    {
        return match (true) {
            $channel === 'whatsapp' && !PlatformWhatsApp::enabled() => 'conecta primero el WhatsApp de la plataforma.',
            $channel === 'email' && !self::mailReady()              => 'configura primero el correo de la plataforma.',
            default                                                 => null,
        };
    }

    public static function written(?string $subject, ?string $body): bool
    {
        return trim((string) $subject) !== '' && trim(RichText::toText((string) $body)) !== '';
    }

    public static function compose(string $messageId, string $channel, array $text, ?object $person, bool $promo): array
    {
        $values = self::values($person);

        if ($channel === 'whatsapp') {
            $params = array_map(fn ($key) => (string) ($values[$key] ?? ''), $text['template']['params']);

            return [
                'subject' => null, 'template' => $text['template']['name'], 'template_data' => json_encode(['language' => $text['template']['language'], 'params' => $params], JSON_UNESCAPED_UNICODE),
                'body'    => Outbox::filled($text['template']['name'], $params, $text['template']['language']),
            ];
        }

        $body = RichText::toHtml(RichText::fill((string) $text['body'], $values));

        if ($promo) {
            $body = Campaigns::trackLinks($body, $messageId);
            $body = RichText::append($body, "—\nSi no quieres recibir más promociones de {$values['Producto']}, entra aquí: " . Campaigns::unsubscribeUrl($messageId));
            $body = Campaigns::openPixel($body, $messageId);
        }

        return ['subject' => mb_substr(strtr((string) $text['subject'], collect($values)->mapWithKeys(fn ($v, $k) => ["[{$k}]" => $v])->all()), 0, 250), 'template' => null, 'template_data' => null, 'body' => $body];
    }
}
