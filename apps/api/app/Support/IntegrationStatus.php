<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

class IntegrationStatus
{
    public const STATES = ['on' => 'Encendida', 'simulated' => 'Simulada', 'error' => 'Con error', 'off' => 'Sin claves'];

    public const TENANT_KINDS = [
        'payments'  => 'Pagos en línea',
        'invoicing' => 'Facturación electrónica',
        'whatsapp'  => 'WhatsApp',
        'meta'      => 'Instagram y Messenger',
        'email'     => 'Correo de la empresa',
        'sms'       => 'SMS',
        'ai'        => 'Recepcionista con IA (clave propia)',
    ];

    private const PROVIDER_LABELS = [
        'culqi' => 'Culqi', 'mercadopago' => 'Mercado Pago', 'niubiz' => 'Niubiz', 'izipay' => 'Izipay',
        'nubefact' => 'Nubefact', 'cloud' => 'WhatsApp Cloud API (Meta)', 'meta' => 'Meta', '360dialog' => '360dialog',
        'smtp' => 'SMTP', 'api' => 'Servicio de correo por API', 'twilio' => 'Twilio', 'sns' => 'Amazon SNS',
        'anthropic' => 'Claude (Anthropic)', 'openai' => 'OpenAI', 'simulated' => 'Simulación', 'turnstile' => 'Cloudflare Turnstile', 's3' => 'Amazon S3 (o compatible)',
    ];

    public static function label(?string $provider): string
    {
        return self::PROVIDER_LABELS[(string) $provider] ?? ucfirst((string) $provider);
    }

    private static function lastFailure(string $kind): ?string
    {
        $last = DB::table('platform_integration_logs')->where('kind', $kind)->orderByDesc('created_at')->first();

        return $last && !$last->ok && now()->diffInDays($last->created_at, true) <= 7 ? (string) $last->message : null;
    }

    private static function item(string $key, string $name, string $purpose, string $where, string $state, ?string $provider, ?string $detail = null): array
    {
        $failure = in_array($state, ['on', 'simulated'], true) ? self::lastFailure($key) : null;

        return [
            'key'         => $key,
            'name'        => $name,
            'purpose'     => $purpose,
            'where'       => $where,
            'state'       => $failure ? 'error' : $state,
            'state_label' => self::STATES[$failure ? 'error' : $state],
            'provider'    => $provider,
            'detail'      => $failure ?: $detail,
        ];
    }

    public static function storage(): array
    {
        $default = (string) config('filesystems.default');
        $disk = (array) config('filesystems.disks.' . $default, []);
        $cloud = ($disk['driver'] ?? null) === 's3' && filled($disk['key'] ?? null) && filled($disk['secret'] ?? null) && filled($disk['bucket'] ?? null);
        $library = class_exists(\League\Flysystem\AwsS3V3\AwsS3V3Adapter::class);

        return [
            'state'  => $cloud ? ($library ? 'on' : 'error') : 'off',
            'detail' => $cloud
                ? ($library ? 'Los archivos se guardan en el bucket ' . $disk['bucket'] . '.' : 'Hay claves de S3, pero falta instalar en el servidor la librería league/flysystem-aws-s3-v3.')
                : 'Los archivos se guardan en el disco del servidor. Se pasa a la nube con las claves de AWS S3 (o compatible) en el archivo .env del servidor.',
        ];
    }

    public static function platform(): array
    {
        $mail = PlatformMail::config();
        $mailFailed = !empty($mail['failed_at']) ? ($mail['test_message'] ?? 'Falló el último envío.') : null;
        $wa = PlatformWhatsApp::config();
        $ai = Assistant::platformConfig();
        $captcha = Captcha::config();
        $invoicing = PlanInvoices::integration();
        $errors = ErrorLogs::config();
        $storage = self::storage();
        $antivirus = (string) config('security.antivirus.driver', 'off');
        $offsite = Backups\OffsiteCopy::config();
        $ruc = RucLookup::config();
        $meta = MetaApp::config();
        $partner = GoogleReserve::partner();
        $site = WebSite::settings();
        $payments = collect(PlanBilling::PROVIDERS)->map(fn ($label, $key) => PlanBilling::connected($key) ? $label : null)->filter()->values();

        return [
            self::item('email', 'Correo de la plataforma', 'Correos a las empresas: bienvenida, recuperar contraseña, cobros y avisos.', 'Consola → Configuración → Correo de la plataforma',
                $mail ? (PlatformMail::ready() && !$mailFailed ? 'on' : 'error') : 'off', $mail ? self::label(($mail['transport'] ?? 'smtp') === 'api' ? ($mail['service'] ?? 'api') : 'smtp') : null,
                $mailFailed ?? ($mail && !PlatformMail::ready() ? 'Guardado, pero falta enviar el correo de prueba.' : null)),
            self::item('payments', 'Cobro de los planes', 'Las empresas pagan su plan con tarjeta (Culqi principal, Mercado Pago de respaldo).', 'Consola → Configuración → Cobro de los planes',
                $payments->isNotEmpty() ? 'on' : (PlanBilling::simulated() ? 'simulated' : 'off'), $payments->implode(' y ') ?: null,
                $payments->isNotEmpty() ? 'Principal: ' . PlanBilling::PROVIDERS[PlanBilling::primary()] . '.' : null),
            self::item('invoicing', 'Comprobantes del plan (SUNAT)', 'Boleta o factura de ' . PlatformMail::productName() . ' por cada pago de plan.', 'Consola → Cobros → Boletas y facturas de los planes',
                $invoicing ? ($invoicing->provider === 'nubefact' ? 'on' : 'simulated') : 'off', $invoicing ? self::label($invoicing->provider) : null),
            self::item('ruc', 'Consulta de RUC (SUNAT)', 'Revisa que el RUC exista antes de emitir una factura y trae la razón social y la dirección.', 'Consola → Configuración → Integraciones de la plataforma',
                $ruc ? 'on' : 'off', $ruc ? RucLookup::PROVIDERS[$ruc['provider']] : null, $ruc ? null : 'Mientras tanto solo se revisa que el número esté bien escrito.'),
            self::item('whatsapp', 'WhatsApp de la plataforma', 'Avisos de cobro y mora a los administradores de cada empresa.', 'Consola → Cobros → Avisos del plan por WhatsApp',
                PlatformWhatsApp::enabled() ? (($wa['provider'] ?? null) === 'simulated' ? 'simulated' : 'on') : 'off', $wa ? self::label($wa['provider']) : null),
            self::item('meta_app', 'Conectar WhatsApp con Meta', 'Los negocios conectan su número sin copiar claves.', 'Consola → Configuración → Integraciones de la plataforma',
                MetaApp::ready() ? 'on' : 'off', $meta ? 'Meta' : null, MetaApp::complete($meta) && !$meta['active'] ? 'Las claves están guardadas, pero la conexión está apagada.' : null),
            self::item('ai', 'Inteligencia artificial', 'Recepcionista con IA de las empresas que no ponen clave propia y chat de ventas del sitio.', 'Consola → Configuración → Integraciones de la plataforma',
                $ai ? 'on' : 'off', $ai ? self::label($ai['provider']) : null),
            self::item('captcha', 'Verificación anti-robots', 'Evita registros y reservas automáticas de robots.', 'Consola → Configuración → Integraciones de la plataforma',
                filled($captcha['site_key']) && filled($captcha['secret_key']) ? 'on' : 'off', filled($captcha['site_key']) ? 'Cloudflare Turnstile' : null),
            self::item('monitoring', 'Monitoreo de errores', 'Avisa de cada error del sistema con su código de seguimiento.', 'Consola → Errores del sistema',
                ($errors['sentry_enabled'] ?? false) && filled($errors['sentry_dsn'] ?? null) ? 'on' : 'off', ($errors['sentry_enabled'] ?? false) ? 'Sentry' : null,
                ($errors['sentry_enabled'] ?? false) ? null : 'Los errores igual quedan guardados en la consola; Sentry es opcional.'),
            self::item('storage', 'Archivos en la nube', 'Fichas, adjuntos, comprobantes, logos y exportaciones.', 'Archivo .env del servidor (AWS_ACCESS_KEY_ID, AWS_SECRET_ACCESS_KEY, AWS_BUCKET)',
                $storage['state'], $storage['state'] === 'off' ? null : 'Amazon S3', $storage['detail']),
            self::item('backup_storage', 'Copia de los respaldos fuera del servidor', 'Cada noche manda una copia cifrada de los respaldos a un almacenamiento externo (S3 o compatible) por si se pierde el servidor.', 'Consola → Configuración → Integraciones de la plataforma',
                $offsite ? 'on' : 'off', $offsite ? self::label(Backups\OffsiteCopy::PROVIDER) : null,
                $offsite ? 'Bucket ' . $offsite['bucket'] . '.' : 'Mientras no haya claves, los respaldos solo están en este servidor.'),
            self::item('antivirus', 'Antivirus de archivos', 'Revisa cada archivo subido antes de guardarlo.', 'Archivo .env del servidor (ANTIVIRUS_DRIVER=clamav)',
                $antivirus === 'clamav' ? 'on' : 'off', $antivirus === 'clamav' ? 'ClamAV' : null),
            self::item('google_reserve', 'Reservar con Google (completo)', 'Reserva dentro de Google Maps mediante un socio certificado. El botón «Reservar» con el enlace ya funciona sin esto.', 'Archivo .env del servidor (GOOGLE_RESERVE_PARTNER)',
                $partner ? 'on' : 'off', $partner),
            self::item('analytics', 'Medición del sitio comercial', 'Google Analytics 4 y Píxel de Meta del sitio de ' . PlatformMail::productName() . ' (se cargan solo si aceptan cookies).', 'Consola → Sitio web',
                filled($site['ga4_id'] ?? null) || filled($site['meta_pixel_id'] ?? null) ? 'on' : 'off',
                collect(['GA4' => $site['ga4_id'] ?? null, 'Píxel de Meta' => $site['meta_pixel_id'] ?? null])->filter()->keys()->implode(' y ') ?: null),
        ];
    }

    public static function tenants(): array
    {
        return Rls::bypass(function () {
            $total = DB::table('tenants')->where('is_demo', false)->count();
            $rows = DB::table('tenant_integrations')->whereIn('kind', array_keys(self::TENANT_KINDS))->get(['tenant_id', 'kind', 'provider', 'status']);
            $failures = DB::table('integration_logs as l')
                ->whereRaw('l.created_at = (SELECT MAX(x.created_at) FROM integration_logs x WHERE x.tenant_id = l.tenant_id AND x.kind = l.kind)')
                ->where('l.ok', false)->where('l.created_at', '>=', now()->subDays(7))
                ->get(['l.tenant_id', 'l.kind'])->map(fn ($r) => $r->kind . '|' . $r->tenant_id)->flip();

            return collect(self::TENANT_KINDS)->map(function ($label, $kind) use ($rows, $failures, $total) {
                $own = $rows->where('kind', $kind)->filter(fn ($r) => $r->provider !== 'none' && $r->status === 'active');
                $error = $own->filter(fn ($r) => $r->provider !== 'simulated' && $failures->has($kind . '|' . $r->tenant_id))->count();
                $simulated = $own->where('provider', 'simulated')->count();
                $on = $own->count() - $simulated - $error;

                return [
                    'kind'      => $kind,
                    'name'      => $label,
                    'on'        => $on,
                    'simulated' => $simulated,
                    'error'     => $error,
                    'off'       => max(0, $total - $own->count()),
                    'providers' => $own->where('provider', '!=', 'simulated')->groupBy('provider')->map(fn ($g, $p) => ['provider' => self::label($p), 'count' => $g->count()])->values()->all(),
                ];
            })->values()->all();
        });
    }
}
