<?php

namespace App\Support;

use App\Models\User;
use App\Support\WhatsApp\SendFailed;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PlatformWhatsApp
{
    public const PROVIDERS = ['cloud' => 'WhatsApp Cloud API (Meta)', '360dialog' => '360dialog', 'simulated' => 'Probar sin enviar'];

    public const KINDS = [
        'overdue'  => 'Plan vencido (recordatorio)',
        'readonly' => 'Empresa en solo lectura',
        'canceled' => 'Plan cancelado',
        'purge'    => 'Aviso de borrado de datos',
        'demo'     => 'Pedido de demostración (al equipo)',
        'proposal' => 'Propuesta para un interesado',
        'weekly'   => 'Resumen de la semana (al dueño)',
    ];

    private static ?array $loaded = null;

    public static function forget(): void
    {
        self::$loaded = null;
    }

    public static function row(): ?object
    {
        self::$loaded ??= [DB::table('platform_integrations')->where('kind', 'whatsapp')->first()];

        return self::$loaded[0];
    }

    public static function config(): ?array
    {
        $row = self::row();

        if (!$row) {
            return null;
        }

        $settings = is_string($row->settings) ? (json_decode($row->settings, true) ?: []) : (array) $row->settings;
        $secret = [];

        if ($row->credentials) {
            try {
                $secret = json_decode(Crypt::decryptString($row->credentials), true) ?: [];
            } catch (\Throwable $e) {
                $secret = [];
            }
        }

        return $settings + ['provider' => $row->provider, 'token' => $secret['token'] ?? null, 'updated_at' => $row->updated_at];
    }

    public static function enabled(): bool
    {
        $config = self::config();

        if (!$config || ($config['active'] ?? true) === false) {
            return false;
        }

        if ($config['provider'] === 'simulated') {
            return !app()->isProduction();
        }

        return !empty($config['token']) && ($config['provider'] === '360dialog' || !empty($config['phone_number_id']));
    }

    public static function recipients(string $tenantId): array
    {
        return User::where('tenant_id', $tenantId)->where('status', 'active')
            ->where(fn ($q) => $q->where('is_owner', true)->orWhereIn('id', Notifier::adminIds($tenantId)))
            ->pluck('phone')->map(fn ($phone) => WhatsApp::phone($phone))->filter()->unique()->values()->all();
    }

    public static function text(string $kind, array $params): string
    {
        [$a, $b, $c, $d] = array_pad(array_map('strval', $params), 4, '');

        return match ($kind) {
            'overdue'  => "Hola. El plan {$b} de {$a} venció y no está pagado ({$c}). Si no se paga antes del {$d}, tu empresa quedará en solo lectura. Págalo en Mi empresa → Plan.",
            'readonly' => "Hola. {$a} quedó en solo lectura porque el plan no está pagado. Puedes ver y descargar tus datos; para volver a agendar y vender, paga el plan en Mi empresa → Plan.",
            'canceled' => "Hola. El plan de {$a} se canceló por falta de pago. Tus datos se conservan: si pagas el plan, tu empresa vuelve a tener todo.",
            'purge'    => "Hola. {$a} está dada de baja y el {$b} se borrarán los datos personales de tus clientes y de tu equipo. Si quieres conservarlos, descárgalos en Mi empresa → Plan o paga tu plan para volver.",
            'demo'     => "Pidieron una demostración: {$a}, {$b}. Prefiere {$c}. Míralo en {$d}",
            'proposal' => "Hola, {$a}. Esta es tu propuesta del plan {$b}: tu primer pago es {$c}. Ábrela aquí: {$d}",
            default    => $a,
        };
    }

    public static function notify(string $tenantId, string $kind, array $params): int
    {
        if (!self::enabled()) {
            return 0;
        }

        $config = self::config();
        $phones = self::recipients($tenantId);

        if (!$phones) {
            return 0;
        }

        $provider = WhatsApp::provider($config);
        $template = trim((string) ($config['templates'][$kind] ?? ''));
        $sent = 0;
        $error = null;

        if ($template !== '' && ($blocked = self::templateBlocker($template, (string) ($config['language'] ?? 'es')))) {
            IntegrationLog::write(null, 'whatsapp', $provider->key(), 'send', false, $blocked);
            PlatformLog::system('subscription.overdue_whatsapp', $tenantId, ['tipo' => self::KINDS[$kind] ?? $kind, 'enviados' => 0, 'resultado' => $blocked]);

            return 0;
        }

        foreach ($phones as $phone) {
            $result = [];
            $failed = null;

            try {
                $result = $template !== ''
                    ? $provider->sendTemplate($config, $phone, $template, (string) ($config['language'] ?? 'es'), array_values(array_map('strval', $params)))
                    : $provider->sendText($config, $phone, self::text($kind, $params));
                $sent++;
            } catch (SendFailed $e) {
                $error = $failed = $e->getMessage();
            } catch (\Throwable $e) {
                report($e);
                $error = $failed = 'No se pudo enviar el WhatsApp.';
            }

            PlatformInbox\Outbox::notice($tenantId, $phone, self::text($kind, $params), $template ?: null, ['ok' => $failed === null, 'message' => $failed] + $result);
        }

        IntegrationLog::write(null, 'whatsapp', $provider->key(), 'send', $error === null, $error ?? 'Aviso del plan enviado por WhatsApp (' . (self::KINDS[$kind] ?? $kind) . ").");
        PlatformLog::system('subscription.overdue_whatsapp', $tenantId, ['tipo' => self::KINDS[$kind] ?? $kind, 'enviados' => $sent, 'resultado' => $error ?? 'Enviado']);

        return $sent;
    }

    public static function direct(string $phone, ?string $text, ?string $template = null, array $params = [], ?string $language = null): array
    {
        if (!self::enabled()) {
            return ['ok' => false, 'message' => 'El WhatsApp de la plataforma no está conectado.'];
        }

        $to = WhatsApp::phone($phone);

        if ($to === '') {
            return ['ok' => false, 'message' => 'Ese celular no sirve para WhatsApp: revísalo.'];
        }

        $config = (array) self::config();
        $provider = WhatsApp::provider($config);
        $language = $language ?: (string) ($config['language'] ?? 'es');
        $result = null;
        $error = $template ? self::templateBlocker($template, $language) : null;
        $error = $error ? str_replace(' El aviso salió por correo.', '', $error) : null;

        if (!$error) {
            try {
                $result = $template
                    ? $provider->sendTemplate($config, $to, $template, $language, array_values(array_map('strval', $params)))
                    : $provider->sendText($config, $to, (string) $text);
            } catch (SendFailed $e) {
                $error = $e->getMessage();
            } catch (\Throwable $e) {
                report($e);
                $error = 'No se pudo enviar el WhatsApp.';
            }
        }

        IntegrationLog::write(null, 'whatsapp', $provider->key(), 'send', $error === null, $error ?? 'Mensaje del equipo de la plataforma enviado por WhatsApp.');

        return ['ok' => $error === null, 'message' => $error ?? 'Enviado.', 'id' => $result['id'] ?? null, 'simulated' => (bool) ($result['simulated'] ?? false)];
    }

    public static function template(string $kind): ?string
    {
        return trim((string) (self::config()['templates'][$kind] ?? '')) ?: null;
    }

    public static function save(array $values): array
    {
        $old = self::config();
        $token = trim((string) ($values['token'] ?? '')) ?: (($old['provider'] ?? null) === $values['provider'] ? ($old['token'] ?? null) : null);
        $settings = [
            'phone_number_id' => trim((string) ($values['phone_number_id'] ?? '')) ?: null,
            'business_account_id' => trim((string) ($values['business_account_id'] ?? '')) ?: null,
            'catalog'         => ($old['provider'] ?? null) === $values['provider'] ? ($old['catalog'] ?? []) : [],
            'catalog_synced_at' => ($old['provider'] ?? null) === $values['provider'] ? ($old['catalog_synced_at'] ?? null) : null,
            'language'        => trim((string) ($values['language'] ?? '')) ?: 'es',
            'templates'       => collect(array_keys(self::KINDS))->mapWithKeys(fn ($kind) => [$kind => trim((string) ($values['templates'][$kind] ?? '')) ?: null])->all(),
            'active'          => (bool) ($values['active'] ?? true),
        ];
        $data = [
            'provider'    => $values['provider'],
            'mode'        => 'production',
            'status'      => 'active',
            'settings'    => json_encode($settings),
            'credentials' => Crypt::encryptString(json_encode(['token' => $token])),
            'updated_at'  => now(),
        ];
        $row = self::row();

        $row
            ? DB::table('platform_integrations')->where('id', $row->id)->update($data)
            : DB::table('platform_integrations')->insert($data + ['id' => (string) Str::uuid(), 'kind' => 'whatsapp', 'created_at' => now()]);

        self::forget();

        return self::present();
    }

    public static function remove(): void
    {
        DB::table('platform_integrations')->where('kind', 'whatsapp')->delete();

        self::forget();
    }

    public static function test(): array
    {
        $config = self::config();

        if (!$config) {
            return ['ok' => false, 'message' => 'Todavía no hay datos de WhatsApp guardados.'];
        }

        $result = WhatsApp::provider($config)->check($config);
        IntegrationLog::write(null, 'whatsapp', (string) $config['provider'], 'test', (bool) $result['ok'], (string) $result['message']);

        return ['ok' => (bool) $result['ok'], 'message' => (string) $result['message']];
    }

    public static function present(): array
    {
        $config = self::config();
        $token = $config['token'] ?? null;

        return [
            'enabled'         => self::enabled(),
            'saved'           => (bool) $config,
            'provider'        => $config['provider'] ?? null,
            'phone_number_id' => $config['phone_number_id'] ?? null,
            'business_account_id' => $config['business_account_id'] ?? null,
            'meta_templates'  => [
                'ready'      => (bool) $config,
                'verifiable' => $config ? self::verifiable($config) : false,
                'catalog'    => self::catalog(),
                'synced_at'  => !empty($config['catalog_synced_at']) ? Carbon::parse($config['catalog_synced_at'])->toIso8601String() : null,
                'categories' => collect(WhatsAppTemplates::CATEGORIES)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values()->all(),
            ],
            'language'        => $config['language'] ?? 'es',
            'templates'       => $config['templates'] ?? array_fill_keys(array_keys(self::KINDS), null),
            'active'          => (bool) ($config['active'] ?? true),
            'token_saved'     => $token ? str_repeat('•', 8) . mb_substr($token, -4) : null,
            'saved_at'        => !empty($config['updated_at']) ? Carbon::parse($config['updated_at'])->toIso8601String() : null,
            'providers'       => collect(self::PROVIDERS)->except(app()->isProduction() ? ['simulated'] : [])->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values()->all(),
            'kinds'           => collect(self::KINDS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values()->all(),
        ];
    }

    public static function verifiable(array $config): bool
    {
        if (WhatsApp::simulated($config)) {
            return false;
        }

        return $config['provider'] === '360dialog' || ($config['provider'] === 'cloud' && !empty($config['business_account_id']));
    }

    public static function catalog(): array
    {
        $config = self::config();
        $order = fn (?string $status) => ['APPROVED' => 0, 'PENDING' => 1, 'REJECTED' => 2][$status ?? ''] ?? 3;

        return collect($config['catalog'] ?? [])
            ->map(fn ($row) => $row + ['id' => $row['name'] . '|' . $row['language'], 'status_label' => WhatsAppTemplates::STATUS_LABELS[$row['status'] ?? 'UNKNOWN'] ?? ($row['status'] ?? ''), 'submitted_at' => null, 'synced_at' => null])
            ->sortBy(fn ($row) => $order($row['status'] ?? null) . '|' . $row['name'])
            ->values()->all();
    }

    private static function storeCatalog(array $catalog, bool $synced): void
    {
        $row = self::row();

        if (!$row) {
            return;
        }

        $settings = is_string($row->settings) ? (json_decode($row->settings, true) ?: []) : (array) $row->settings;
        $settings['catalog'] = array_values($catalog);

        if ($synced) {
            $settings['catalog_synced_at'] = now()->toIso8601String();
        }

        DB::table('platform_integrations')->where('id', $row->id)->update(['settings' => json_encode($settings), 'updated_at' => now()]);
        self::forget();
    }

    public static function syncTemplates(): array
    {
        $config = self::config();

        if (!$config) {
            return ['ok' => false, 'message' => 'Primero guarda los datos de WhatsApp de la plataforma.', 'count' => 0];
        }

        $provider = WhatsApp::provider($config);
        Cache::put('platform-wa-templates-sync', now()->toIso8601String(), now()->addMinutes(WhatsAppTemplates::RETRY_MINUTES));
        $result = $provider->templates($config);

        if (!$result['ok'] || empty($result['listed'])) {
            $message = $result['ok'] ? 'WhatsApp respondió, pero sin la lista de plantillas. Vuelve a intentarlo en unos minutos.' : $result['message'];
            IntegrationLog::write(null, 'whatsapp', $provider->key(), 'templates', false, $message);

            return ['ok' => false, 'message' => $message, 'count' => 0];
        }

        $previous = collect($config['catalog'] ?? [])->keyBy(fn ($row) => $row['name'] . '|' . $row['language']);
        $seen = [];
        $catalog = [];

        foreach ($result['templates'] as $template) {
            $language = mb_substr($template['language'] ?: 'es', 0, 10);
            $name = mb_substr($template['name'], 0, 120);
            $seen[] = "{$name}|{$language}";
            $catalog[] = [
                'name'     => $name,
                'language' => $language,
                'status'   => WhatsAppTemplates::normalizeStatus($template['status'] ?? null),
                'category' => $template['category'] ?? null,
                'body'     => (string) ($template['body'] ?? ''),
                'params'   => (int) ($template['params'] ?? 0),
                'reason'   => !empty($template['reason']) && strtoupper((string) $template['reason']) !== 'NONE' ? mb_substr((string) $template['reason'], 0, 500) : null,
            ];
        }

        foreach ($previous as $key => $row) {
            if (!in_array($key, $seen, true)) {
                $catalog[] = ['status' => 'DELETED'] + $row;
            }
        }

        self::storeCatalog($catalog, true);
        IntegrationLog::write(null, 'whatsapp', $provider->key(), 'templates', true, count($result['templates']) . ' plantillas de la plataforma leídas y guardadas.');

        return ['ok' => true, 'message' => null, 'count' => count($result['templates'])];
    }

    public static function submitTemplate(array $data): array
    {
        $config = self::config();

        if (!$config) {
            throw ValidationException::withMessages(['name' => 'Primero guarda los datos de WhatsApp de la plataforma.']);
        }

        $built = WhatsAppTemplates::payload($data);
        $name = $data['name'];
        $language = $built['payload']['language'];
        $catalog = collect($config['catalog'] ?? []);
        $existing = $catalog->first(fn ($row) => $row['name'] === $name && $row['language'] === $language);

        if ($existing && !in_array($existing['status'], ['DELETED', 'REJECTED'], true)) {
            throw ValidationException::withMessages(['name' => 'Ya hay una plantilla con ese nombre e idioma (' . mb_strtolower(WhatsAppTemplates::STATUS_LABELS[$existing['status']] ?? $existing['status']) . '). Usa otro nombre.']);
        }

        $provider = WhatsApp::provider($config);
        $result = WhatsApp::simulated($config)
            ? ['ok' => true, 'id' => 'sim-' . Str::lower(Str::random(10)), 'status' => 'APPROVED', 'message' => null]
            : $provider->createTemplate($config, $built['payload']);

        IntegrationLog::write(null, 'whatsapp', $provider->key(), 'templates', $result['ok'], $result['ok'] ? "Plantilla «{$name}» de la plataforma enviada a revisión." : $result['message']);

        if (!$result['ok']) {
            throw ValidationException::withMessages(['name' => $result['message']]);
        }

        $row = [
            'name'     => $name,
            'language' => $language,
            'status'   => WhatsAppTemplates::normalizeStatus($result['status'] ?? 'PENDING'),
            'category' => $data['category'],
            'body'     => $built['body'],
            'params'   => $built['params'],
            'reason'   => null,
        ];

        self::storeCatalog($catalog->reject(fn ($r) => $r['name'] === $name && $r['language'] === $language)->push($row)->values()->all(), false);

        return $row + ['status_label' => WhatsAppTemplates::STATUS_LABELS[$row['status']] ?? $row['status']];
    }

    public static function templateBlocker(string $name, string $language): ?string
    {
        $config = self::config();

        if (!$config || !self::verifiable($config)) {
            return null;
        }

        $language = $language ?: 'es';
        $find = fn () => collect(self::config()['catalog'] ?? [])->first(fn ($row) => $row['name'] === $name && $row['language'] === $language);
        $found = $find();
        $stale = empty($config['catalog_synced_at']) || Carbon::parse($config['catalog_synced_at'])->lt(now()->subMinutes(WhatsAppTemplates::STALE_MINUTES));

        if ((!$found || $stale) && !Cache::has('platform-wa-templates-sync')) {
            self::syncTemplates();
            $found = $find();
        }

        if (!$found) {
            return "La plantilla «{$name}» no está en la cuenta de WhatsApp de la plataforma: no se envió. El aviso salió por correo.";
        }

        return ($found['status'] ?? null) === 'APPROVED'
            ? null
            : "La plantilla «{$name}» no está aprobada por Meta (" . mb_strtolower(WhatsAppTemplates::STATUS_LABELS[$found['status']] ?? $found['status']) . '): no se envió. El aviso salió por correo.';
    }
}
