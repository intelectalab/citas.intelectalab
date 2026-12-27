<?php

namespace App\Support;

use App\Models\PlatformSetting;
use Illuminate\Support\Facades\DB;

class WebSite
{
    public const LEGAL = [
        'terminos'   => 'Términos y condiciones',
        'reserva'    => 'Términos para quien reserva',
        'privacidad' => 'Política de privacidad',
        'cookies'    => 'Política de cookies',
    ];

    public const SOCIALS = [
        'facebook'  => ['Facebook', ['facebook.com', 'fb.com']],
        'instagram' => ['Instagram', ['instagram.com']],
        'tiktok'    => ['TikTok', ['tiktok.com']],
        'youtube'   => ['YouTube', ['youtube.com']],
        'linkedin'  => ['LinkedIn', ['linkedin.com']],
        'x'         => ['X (Twitter)', ['x.com', 'twitter.com']],
    ];

    public const FAQ = [
        ['q' => '¿Necesito tarjeta para la prueba gratis?', 'a' => 'No. Creas tu cuenta, usas todo el plan durante la prueba y recién al final decides si te quedas.'],
        ['q' => '¿Puedo cambiar de plan después?', 'a' => 'Sí, desde Mi empresa. Si subes de plan empieza al momento y pagas solo la diferencia por los días que faltan; si bajas, el cambio se aplica en tu siguiente periodo.'],
        ['q' => '¿Cómo pago?', 'a' => 'Con tarjeta de crédito o débito y cobro automático, o con transferencia, Yape o Plin si eliges el pago anual.'],
        ['q' => '¿Mis datos están seguros?', 'a' => 'Cada empresa ve solo lo suyo, todo viaja cifrado y puedes descargar o pedir la baja de tus datos cuando quieras.'],
        ['q' => '¿Mis clientes pueden reservar solos?', 'a' => 'Sí. Tienes una página de reservas propia con tus servicios y horarios, que puedes compartir por WhatsApp o redes.'],
    ];

    public static function defaults(): array
    {
        return [
            'url'              => null,
            'phone'            => null,
            'whatsapp'         => null,
            'whatsapp_message' => 'Hola, quiero saber más de {producto}.',
            'email'            => null,
            'seo_title'        => null,
            'google_verification' => null,
            'seo_description'  => null,
            'canonical'        => null,
            'noindex'          => false,
            'socials'          => array_fill_keys(array_keys(self::SOCIALS), null),
            'rubros_title'     => 'Empieza con tu rubro ya configurado',
            'rubros_text'      => 'Tu cuenta abre con los servicios, las palabras y las reglas de tu tipo de negocio. Tú ajustas precios y horarios.',
            'pricing_title'    => 'Paga por el tamaño que tiene tu negocio hoy',
            'pricing_text'     => 'Empieza gratis y cambia de plan cuando crezcas.',
            'cta_title'        => 'Prueba gratis, sin tarjeta',
            'cta_text'         => 'Crea tu cuenta en minutos y empieza a agendar hoy.',
            'contact_form'     => true,
            'chat_enabled'     => true,
            'chat_greeting'    => 'Hola, soy el asistente de {producto}. Te ayudo con precios, funciones y qué plan te conviene.',
            'faq'              => self::FAQ,
            'ga4_id'           => null,
            'meta_pixel_id'    => null,
            'cookie_banner'    => true,
            'cookie_text'      => 'Usamos cookies propias para que el sitio funcione y, si aceptas, cookies de medición para saber qué páginas sirven más.',
            'legal'            => [
                'terminos'   => self::defaultTerms(),
                'reserva'    => self::defaultBookingTerms(),
                'privacidad' => self::defaultPrivacy(),
                'cookies'    => self::defaultCookies(),
            ],
            'legal_updated_at' => null,
        ] + self::contentDefaults();
    }

    public static function contentDefaults(): array
    {
        return [
            'promo_enabled'       => false,
            'promo_text'          => null,
            'promo_coupon'        => null,
            'hero_video_url'      => null,
            'video_url'           => null,
            'video_title'         => null,
            'video_chapters'      => [],
            'trust_badges'        => [],
            'results'             => [],
            'testimonials'        => [],
            'partners_enabled'    => false,
            'partners_title'      => null,
            'partners_text'       => null,
            'partners_conditions' => null,
            'popup_enabled'       => false,
            'popup_title'         => null,
            'popup_text'          => null,
            'popup_delay'         => 20,
            'demo_enabled'        => true,
            'sections'            => null,
            'big_rubros'          => ['salon', 'barber', 'dental', 'vet'],
            'home_texts'          => null,
            'demo_page'           => null,
        ];
    }

    private static function list(mixed $value, array $keys, int $max): array
    {
        return array_slice(array_values(array_filter(array_map(function ($item) use ($keys) {
            if (!is_array($item)) {
                return null;
            }

            $row = [];

            foreach ($keys as $key) {
                $row[$key] = trim(strip_tags((string) ($item[$key] ?? ''))) ?: null;
            }

            return $row;
        }, (array) $value), fn ($row) => $row && $row[$keys[0]] !== null && ($row[$keys[1]] ?? 'x') !== null)), 0, $max);
    }

    public static function cleanContent(array $values): array
    {
        $out = [];

        foreach (['video_chapters' => [['time', 'label'], 12], 'trust_badges' => [['label', 'detail'], 8], 'results' => [['value', 'label'], 6], 'testimonials' => [['text', 'name', 'business', 'rubro', 'result'], 12]] as $key => [$keys, $max]) {
            if (array_key_exists($key, $values)) {
                $out[$key] = $key === 'trust_badges'
                    ? array_slice(array_values(array_filter(array_map(fn ($i) => is_array($i) && trim((string) ($i['label'] ?? '')) !== '' ? ['label' => trim(strip_tags((string) $i['label'])), 'detail' => trim(strip_tags((string) ($i['detail'] ?? ''))) ?: null] : null, (array) $values[$key]))), 0, $max)
                    : self::list($values[$key], $keys, $max);
            }
        }

        return $out;
    }

    public static function isSocialUrl(string $network, ?string $url): bool
    {
        $host = mb_strtolower((string) parse_url((string) $url, PHP_URL_HOST));

        return str_starts_with(mb_strtolower((string) $url), 'https://')
            && collect(self::SOCIALS[$network][1])->contains(fn ($domain) => $host === $domain || str_ends_with($host, '.' . $domain));
    }

    public static function settings(): array
    {
        $stored = PlatformSetting::value('site');
        $stored = is_array($stored) ? $stored : [];
        $defaults = self::defaults();
        $merged = array_merge($defaults, array_intersect_key($stored, $defaults));
        $merged['legal'] = array_merge($defaults['legal'], array_intersect_key((array) ($stored['legal'] ?? []), $defaults['legal']));
        $merged['socials'] = array_merge($defaults['socials'], array_intersect_key((array) ($stored['socials'] ?? []), $defaults['socials']));
        $merged['faq'] = array_values(array_filter((array) $merged['faq'], fn ($item) => is_array($item) && trim((string) ($item['q'] ?? '')) !== '' && trim((string) ($item['a'] ?? '')) !== ''));

        return $merged;
    }

    public static function fill(string $text): string
    {
        $values = PlatformSetting::values();
        $site = PlatformSetting::value('site');

        return strtr($text, [
            '{producto}'  => (string) ($values['product_name'] ?? ''),
            '{empresa}'   => (string) ($values['legal_name'] ?: $values['product_name']),
            '{ruc}'       => (string) ($values['legal_tax_id'] ?: '—'),
            '{direccion}' => (string) ($values['legal_address'] ?: '—'),
            '{correo}'    => (string) ((is_array($site) ? ($site['email'] ?? null) : null) ?: ($values['support_email'] ?: '—')),
        ]);
    }

    public static function publicPayload(?array $draft = null, ?array $landing = null): array
    {
        $site = $draft ?? self::settings();
        $values = PlatformSetting::values();
        $look = PlatformLook::publicPayload()['look'] ?? [];

        return [
            'product_name'     => $values['product_name'],
            'allow_signup'     => (bool) $values['allow_tenant_signup'],
            'url'              => $site['url'],
            'phone'            => $site['phone'],
            'whatsapp'         => $site['whatsapp'] ? preg_replace('/\D/', '', $site['whatsapp']) : null,
            'whatsapp_message' => self::fill((string) $site['whatsapp_message']),
            'email'            => $site['email'] ?: $values['support_email'],
            'seo_title'        => $site['seo_title'],
            'google_verification' => $site['google_verification'],
            'seo_description'  => $site['seo_description'],
            'canonical'        => $site['canonical'],
            'noindex'          => (bool) $site['noindex'],
            'socials'          => array_values(array_filter($site['socials'])),
            'texts'            => array_intersect_key($site, array_flip(['rubros_title', 'rubros_text', 'pricing_title', 'pricing_text', 'cta_title', 'cta_text'])),
            'contact_form'     => (bool) $site['contact_form'],
            'chat'             => ['enabled' => (bool) $site['chat_enabled'], 'greeting' => self::fill((string) $site['chat_greeting'])],
            'faq'              => $site['faq'],
            'analytics'        => ['ga4_id' => $site['ga4_id'], 'meta_pixel_id' => $site['meta_pixel_id']],
            'cookie_banner'    => (bool) $site['cookie_banner'],
            'cookie_text'      => !$site['ga4_id'] && !$site['meta_pixel_id'] && $site['cookie_text'] === self::defaults()['cookie_text']
                ? 'Usamos solo cookies propias, necesarias para que el sitio funcione. No usamos cookies de medición.'
                : $site['cookie_text'],
            'legal_name'       => $values['legal_name'],
            'legal_tax_id'     => $values['legal_tax_id'],
            'legal_address'    => $values['legal_address'],
            'landing'          => $landing ? array_merge($look['landing'] ?? [], $landing) : ($look['landing'] ?? null),
            'brand'            => $look['brand'] ?? null,
            'content'          => self::publicContent($site),
            'home'             => [
                'sections'   => HomePage::sections($site['sections']),
                'texts'      => HomePage::texts($site['home_texts']),
                'big_rubros' => HomePage::big($site['big_rubros']),
            ],
        ];
    }

    public static function publicContent(array $site): array
    {
        $text = fn ($value) => trim((string) $value) !== '' ? trim((string) $value) : null;
        $video = fn ($value) => is_string($value) && preg_match('#^https://#i', trim($value)) ? trim($value) : null;
        $coupon = $text($site['promo_coupon']);

        return [
            'promo'        => $site['promo_enabled'] && $text($site['promo_text'])
                ? ['text' => $text($site['promo_text']), 'coupon' => $coupon ? mb_strtoupper($coupon) : null]
                : null,
            'hero_video'   => $video($site['hero_video_url']),
            'video'        => $video($site['video_url'])
                ? ['url' => $video($site['video_url']), 'title' => $text($site['video_title']), 'chapters' => array_values((array) $site['video_chapters'])]
                : null,
            'trust_badges' => array_values((array) $site['trust_badges']),
            'results'      => array_values((array) $site['results']),
            'testimonials' => array_values((array) $site['testimonials']),
            'partners'     => $site['partners_enabled'] && $text($site['partners_title'])
                ? ['title' => $text($site['partners_title']), 'text' => $text($site['partners_text']), 'conditions' => $text($site['partners_conditions'])]
                : null,
            'popup'        => $site['popup_enabled'] && $text($site['popup_title'])
                ? ['title' => $text($site['popup_title']), 'text' => $text($site['popup_text']), 'delay' => max(5, min(120, (int) $site['popup_delay']))]
                : null,
            'demo'         => (bool) $site['demo_enabled'],
        ];
    }

    public static function addons(): array
    {
        return Addons::catalog()->map(fn ($a) => [
            'code'          => $a->code,
            'name'          => $a->name,
            'description'   => $a->description,
            'monthly_price' => round((float) $a->monthly_price, 2),
            'currency'      => $a->currency ?? 'PEN',
            'currency_symbol' => Currency::present($a->currency ?? 'PEN')['symbol'],
        ])->values()->all();
    }

    public static function plans(): array
    {
        return DB::table('saas_plans')->where('status', 'active')->where('is_public_catalog', true)->orderBy('presentation_order')->get()
            ->map(function ($plan) {
                $json = fn ($value) => is_string($value) ? (json_decode($value, true) ?: []) : (array) $value;

                return [
                    'id'              => $plan->id,
                    'name'            => $plan->name,
                    'slug'            => $plan->slug,
                    'description'     => $plan->description,
                    'tagline'         => $plan->tagline,
                    'is_popular'      => (bool) $plan->is_popular,
                    'price_monthly'   => round((float) $plan->price_monthly, 2),
                    'price_yearly'    => round((float) $plan->price_yearly, 2),
                    'currency'        => $plan->currency ?? 'PEN',
                    'currency_symbol' => Currency::present($plan->currency ?? 'PEN')['symbol'],
                    'trial_config'    => $json($plan->trial_config),
                    'modules'         => $json($plan->modules),
                    'limits'          => $json($plan->limits),
                    'updated_at'      => $plan->updated_at,
                ];
            })->values()->all();
    }

    public static function businessTypes(bool $withTemplate = false): array
    {
        return DB::table('business_types')->where('status', 'active')->where('slug', '!=', 'generic')->orderBy('sort_order')->get()
            ->map(function ($type) use ($withTemplate) {
                $vocabulary = is_string($type->vocabulary) ? (json_decode($type->vocabulary, true) ?: []) : (array) $type->vocabulary;
                $row = [
                    'slug'        => $type->slug,
                    'name'        => $type->name,
                    'short_name'  => $type->short_name,
                    'description' => $type->description,
                    'icon'        => $type->icon,
                    'color'       => $type->color,
                    'tones'       => array_diff_key(RubroPalette::of($type->slug, $type->color) ?? Palette::platform(), ['custom' => true, 'menu' => true, 'legacy' => true]),
                    'vocabulary'  => $vocabulary,
                    'updated_at'  => $type->updated_at,
                    'group'       => $type->group ?? null,
                    'tagline'     => trim((string) ($type->tagline ?? '')) ?: (WebRubros::SIGNS[$type->slug][0] ?? self::shorten((string) $type->description)),
                    'own_name'    => trim((string) ($type->own_name ?? '')) ?: (WebRubros::SIGNS[$type->slug][1] ?? 'tu negocio'),
                    'examples'    => self::examples($type->template),
                ];

                if ($withTemplate) {
                    $template = is_string($type->template) ? (json_decode($type->template, true) ?: []) : (array) $type->template;
                    $off = is_string($type->modules_off) ? (json_decode($type->modules_off, true) ?: []) : (array) $type->modules_off;
                    $row['categories'] = collect($template['categories'] ?? [])->map(fn ($category) => [
                        'name'     => $category['name'] ?? '',
                        'services' => collect($category['services'] ?? [])->take(6)->map(fn ($service) => [
                            'name'     => $service['name'] ?? '',
                            'minutes'  => (int) ($service['duration_minutes'] ?? 0),
                            'price'    => (float) ($service['price'] ?? 0),
                            'virtual'  => (bool) ($service['is_virtual'] ?? false),
                            'kind'     => $service['kind'] ?? 'individual',
                        ])->values(),
                    ])->take(4)->values();
                    $row['modules_off'] = array_values($off);
                    $row['dependents'] = is_string($type->dependents) ? (json_decode($type->dependents, true) ?: []) : (array) $type->dependents;
                    $record = $template['record_template'] ?? null;
                    $row['record'] = is_array($record) && !empty($record['fields'])
                        ? ['name' => $record['name'] ?? 'Ficha de atención', 'fields' => collect($record['fields'])->pluck('label')->filter()->take(10)->values()->all()]
                        : null;
                    $row['content'] = WebRubros::content($type->slug);
                    $row['seo'] = WebRubros::seo($type->slug, $type->short_name ?: $type->name, $type->description, $vocabulary);
                }

                return $row;
            })->values()->all();
    }

    private static function shorten(string $text, int $max = 45): ?string
    {
        $text = rtrim(trim((string) preg_replace('/\s+/u', ' ', $text)), '.');

        if ($text === '' || mb_strlen($text) <= $max) {
            return $text ?: null;
        }

        $cut = mb_substr($text, 0, $max);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space ? mb_substr($cut, 0, $space) : $cut, ' ,.;:');
    }

    private static function examples(mixed $template): array
    {
        $template = is_string($template) ? (json_decode($template, true) ?: []) : (array) $template;

        return collect($template['categories'] ?? [])->flatMap(fn ($category) => $category['services'] ?? [])->pluck('name')->filter()->take(3)->values()->all();
    }

    private static function defaultTerms(): string
    {
        return '<h2>1. Quiénes somos</h2><p>{producto} es un servicio de {empresa} (RUC {ruc}), con domicilio en {direccion}. Para cualquier consulta escríbenos a {correo}.</p>'
            . '<h2>2. El servicio</h2><p>Ofrecemos un sistema en línea para agendar citas, atender clientes, vender y llevar la caja de tu negocio. El alcance de cada plan se muestra en la página de precios.</p>'
            . '<h2>3. Tu cuenta</h2><p>Eres responsable de los datos que registras y de quienes usan tu cuenta. Cuida tu contraseña y avísanos si notas un ingreso que no reconoces.</p>'
            . '<h2>4. Prueba gratis y pagos</h2><p>La prueba gratis no pide tarjeta. Al terminar, eliges un plan y lo pagas por mes o por año. Si un pago no se completa, tienes unos días de gracia; después la cuenta queda en solo lectura hasta que se pague. Tus datos se conservan.</p>'
            . '<h2>5. Cupones y promociones</h2><p>Un cupón vale por el descuento, los meses y la vigencia que indica, y no se cambia por dinero.</p>'
            . '<h2>6. Baja del servicio</h2><p>Puedes pedir la baja cuando quieras desde Mi empresa. Antes puedes descargar todos tus datos.</p>'
            . '<h2>7. Reclamos</h2><p>Tienes a tu disposición nuestro Libro de Reclamaciones virtual. Respondemos dentro del plazo que fija la ley.</p>';
    }

    private static function defaultBookingTerms(): string
    {
        return '<h2>1. Para quién son estos términos</h2><p>Son para ti, que reservas una cita o miras la página de un negocio que usa {producto}. Al reservar, los aceptas junto con las reglas del negocio que elegiste.</p>'
            . '<h2>2. Quién te atiende</h2><p>El servicio te lo da el negocio, no {producto}. El negocio decide sus servicios, precios, horarios y quién atiende, y responde por la atención y por la información que publica. {producto} pone el sistema con el que reservas.</p>'
            . '<h2>3. Tu reserva</h2><p>Escribe datos verdaderos: el negocio los usa para confirmar tu cita y avisarte si algo cambia. Algunas citas quedan pendientes hasta que el negocio las confirme. Si reservas para otra persona, hazlo con su permiso; si es menor de edad, debe hacerlo su madre, padre o apoderado.</p>'
            . '<h2>4. Precios, adelantos y pagos</h2><p>Los precios los pone el negocio. Cuando dice «desde», el precio final puede cambiar según lo que necesites. Algunos negocios piden un adelanto para separar la hora: verás el monto antes de reservar. Lo que pagas es para el negocio, que te entrega tu comprobante.</p>'
            . '<h2>5. Cambios, cancelaciones y tardanzas</h2><p>Cada negocio pone su plazo para cambiar o cancelar, y sus reglas si llegas tarde o no vas. Las verás en su página antes de reservar. Si necesitas la devolución de un pago, pídesela al negocio.</p>'
            . '<h2>6. Reseñas</h2><p>Solo puede opinar quien ya fue atendido. Cuenta tu experiencia con respeto y sin datos personales de otros. {producto} puede ocultar una reseña falsa u ofensiva.</p>'
            . '<h2>7. Tus datos</h2><p>El negocio es responsable de los datos que le das al reservar, y {producto} los guarda por encargo suyo. En «Privacidad», al pie de la página del negocio, ves cómo los usa y cómo pedir que los corrija o los borre.</p>'
            . '<h2>8. Reclamos</h2><p>Si tienes un problema con la atención, el precio o un pago, habla con el negocio o usa su Libro de Reclamaciones, al pie de su página. Si falla el sistema de reservas, escríbenos a {correo}.</p>'
            . '<h2>9. Quién administra {producto}</h2><p>{empresa}, con RUC {ruc} y domicilio en {direccion}. Nada de lo que dice aquí te quita los derechos que te da la ley como consumidor.</p>';
    }

    private static function defaultPrivacy(): string
    {
        return '<h2>Responsable</h2><p>{empresa} (RUC {ruc}), {direccion}, es responsable de los datos personales que se recogen en este sitio, conforme a la Ley N.° 29733 de Protección de Datos Personales y su reglamento.</p>'
            . '<h2>Qué datos usamos y para qué</h2><p>Los datos que nos das al registrarte o al pedir que te llamemos (nombre, correo, teléfono y datos de tu negocio) los usamos para crear tu cuenta, atenderte, cobrar tu plan y, si lo aceptas, enviarte novedades.</p>'
            . '<h2>Datos de tus clientes</h2><p>Lo que registras de tus propios clientes es tuyo: lo tratamos solo para darte el servicio, por encargo tuyo, y no lo usamos para nada más.</p>'
            . '<h2>Con quién se comparten</h2><p>Solo con los proveedores que necesitamos para dar el servicio (alojamiento, correo y pasarelas de pago), con las mismas reglas de cuidado.</p>'
            . '<h2>Tus derechos</h2><p>Puedes pedir acceso, rectificación, cancelación u oposición escribiendo a {correo}.</p>';
    }

    private static function defaultCookies(): string
    {
        return '<h2>Qué son</h2><p>Las cookies son pequeños archivos que el navegador guarda para recordar información de tu visita.</p>'
            . '<h2>Las que usamos siempre</h2><p>Las necesarias para que el sitio funcione y para recordar tu elección sobre las cookies. Para contar visitas usamos un conteo anónimo, sin datos personales.</p>'
            . '<h2>Las que usamos solo si aceptas</h2><p>Google Analytics y el píxel de Meta, para medir qué páginas y anuncios funcionan mejor. No se cargan hasta que pulses «Aceptar».</p>'
            . '<h2>Cómo cambiar tu elección</h2><p>Desde el enlace «Cookies» al pie de cada página puedes volver a elegir cuando quieras.</p>';
    }
}
