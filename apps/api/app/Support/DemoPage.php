<?php

namespace App\Support;

use App\Models\PlatformSetting;

class DemoPage
{
    public const DEFAULTS = [
        'title'         => 'Mira {producto} funcionando con tu negocio',
        'text'          => 'Una persona del equipo te lo muestra en {minutos} minutos por videollamada, con servicios y precios como los tuyos.',
        'points'        => ['Ves la agenda, la caja y los recordatorios con ejemplos de tu rubro.', 'Preguntas todo lo que quieras.', 'Puedes invitar a tu socio o a tu equipo.'],
        'minutes'       => 20,
        'slots'         => [
            'morning'   => ['from' => '09:00', 'to' => '12:00'],
            'noon'      => ['from' => '12:00', 'to' => '15:00'],
            'afternoon' => ['from' => '15:00', 'to' => '19:00'],
        ],
        'steps'         => [
            ['title' => 'Nos cuentas cómo trabajas', 'text' => 'Cuántas personas atienden, qué servicios das y cómo te reservan hoy.'],
            ['title' => 'Lo ves con tus servicios', 'text' => 'Armamos una cita, la cobramos y vemos el recordatorio que recibe tu cliente.'],
            ['title' => 'Resolvemos tus dudas', 'text' => 'Precios, boletas, cómo pasar tus clientes y qué plan te conviene.'],
        ],
        'prepare'       => ['Tus servicios más pedidos, con precio y duración.', 'Cuántas personas atienden y en qué horario.', 'Cómo te reservan hoy: cuaderno, WhatsApp o redes.'],
        'faq'           => [
            ['q' => '¿Tiene costo?', 'a' => 'No. La demostración es gratis y no pide tarjeta.'],
            ['q' => '¿Tengo que contratar?', 'a' => 'No. Puedes probar el sistema por tu cuenta y decidir después.'],
            ['q' => '¿Puedo invitar a mi socio?', 'a' => 'Sí. Te enviamos el enlace de la videollamada y lo compartes con quien quieras.'],
            ['q' => '¿Y si no puedo ese día?', 'a' => 'Respóndenos por WhatsApp o en la llamada y elegimos otra hora.'],
        ],
        'closing_title' => 'También puedes empezar por tu cuenta',
        'closing_text'  => 'Crea tu cuenta y prueba el sistema con tus propios servicios.',
    ];

    public static function values(): array
    {
        $stored = WebSite::settings()['demo_page'];
        $stored = is_array($stored) ? array_intersect_key($stored, self::DEFAULTS) : [];

        return array_merge(self::DEFAULTS, $stored, ['slots' => array_merge(self::DEFAULTS['slots'], array_intersect_key((array) ($stored['slots'] ?? []), self::DEFAULTS['slots']))]);
    }

    public static function rules(): array
    {
        return [
            'title'            => 'required|string|max:120',
            'text'             => 'required|string|max:300',
            'points'           => 'present|array|max:3',
            'points.*'         => 'required|string|max:120',
            'minutes'          => 'required|integer|min:10|max:90',
            'slots'            => 'required|array:' . implode(',', array_keys(DemoRequests::SLOTS)),
            'slots.*'          => 'required|array:from,to',
            'slots.*.from'     => 'required|date_format:H:i',
            'slots.*.to'       => 'required|date_format:H:i|after:slots.*.from',
            'steps'            => 'required|array|size:3',
            'steps.*.title'    => 'required|string|max:80',
            'steps.*.text'     => 'required|string|max:240',
            'prepare'          => 'present|array|max:5',
            'prepare.*'        => 'required|string|max:160',
            'faq'              => 'present|array|max:8',
            'faq.*.q'          => 'required|string|max:200',
            'faq.*.a'          => 'required|string|max:1000',
            'closing_title'    => 'required|string|max:120',
            'closing_text'     => 'nullable|string|max:300',
        ];
    }

    public const MESSAGES = [
        'title.required'         => 'Escribe el título.',
        'text.required'          => 'Escribe el texto de arriba.',
        'minutes.min'            => 'La demostración dura al menos 10 minutos.',
        'minutes.max'            => 'La demostración dura como mucho 90 minutos.',
        'slots.*.from.required'  => 'Escribe desde qué hora va cada parte del día.',
        'slots.*.to.required'    => 'Escribe hasta qué hora va cada parte del día.',
        'slots.*.to.after'       => 'La hora final debe ser después de la inicial.',
        'steps.*.title.required' => 'Cada parte necesita su título.',
        'steps.*.text.required'  => 'Cada parte necesita su texto.',
        'points.*.required'      => 'Completa la frase o quítala.',
        'prepare.*.required'     => 'Completa la frase o quítala.',
        'faq.*.q.required'       => 'Cada pregunta necesita su texto.',
        'faq.*.a.required'       => 'Cada pregunta necesita su respuesta.',
    ];

    public static function save(?array $values): void
    {
        $site = PlatformSetting::value('site');
        PlatformSetting::put(['site' => array_merge(is_array($site) ? $site : [], ['demo_page' => $values])]);
    }

    public static function publicPayload(): array
    {
        $values = self::values();
        $openings = DemoRequests::openings();
        $fill = fn (mixed $value) => is_string($value) ? strtr(WebSite::fill($value), ['{minutos}' => (string) $values['minutes']]) : $value;
        array_walk_recursive($values, function (&$value) use ($fill) {
            $value = $fill($value);
        });

        return [
            'page'  => array_diff_key($values, ['slots' => true]),
            'open'  => $openings !== [] && WebSite::settings()['contact_form'],
            'days'  => collect($openings)->map(fn ($slots, $date) => [
                'date'  => $date,
                'slots' => collect($slots)->map(fn ($range, $slot) => ['value' => $slot, 'label' => DemoRequests::hourLabel($range), 'spoken' => DemoRequests::SLOTS[$slot]])->values()->all(),
            ])->values()->all(),
        ];
    }
}
