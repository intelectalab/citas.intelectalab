<?php

namespace App\Support;

use App\Support\WhatsApp\CloudApiProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class MetaApp
{
    public const KIND = 'meta_app';

    public const PROVIDER = 'meta';

    public const WEEKLY_LIMITS = [10, 200];

    public const WEEK_DAYS = 7;

    public static function row(): ?object
    {
        return DB::table('platform_integrations')->where('kind', self::KIND)->where('provider', self::PROVIDER)->first();
    }

    public static function config(): ?array
    {
        $row = self::row();

        if (!$row) {
            return null;
        }

        $settings = is_string($row->settings) ? (json_decode($row->settings, true) ?: []) : (array) $row->settings;
        $secret = [];

        try {
            $secret = $row->credentials ? (json_decode(Crypt::decryptString($row->credentials), true) ?: []) : [];
        } catch (\Throwable) {
            $secret = [];
        }

        return [
            'app_id'       => (string) ($settings['app_id'] ?? ''),
            'config_id'    => (string) ($settings['config_id'] ?? ''),
            'weekly_limit' => in_array($settings['weekly_limit'] ?? null, self::WEEKLY_LIMITS, true) ? $settings['weekly_limit'] : self::WEEKLY_LIMITS[0],
            'coexistence'  => (bool) ($settings['coexistence'] ?? false),
            'active'       => (bool) ($settings['active'] ?? false),
            'app_secret'   => (string) ($secret['app_secret'] ?? ''),
            'verify_token' => (string) ($secret['verify_token'] ?? ''),
            'updated_at'   => $row->updated_at,
        ];
    }

    public static function save(array $settings, string $appSecret): void
    {
        $old = self::config();
        $values = [
            'mode'        => 'production',
            'status'      => 'active',
            'settings'    => json_encode($settings),
            'credentials' => Crypt::encryptString(json_encode(['app_secret' => $appSecret, 'verify_token' => ($old['verify_token'] ?? '') ?: Str::random(40)])),
            'updated_at'  => now(),
        ];
        $row = self::row();

        $row
            ? DB::table('platform_integrations')->where('id', $row->id)->update($values)
            : DB::table('platform_integrations')->insert($values + ['id' => (string) Str::uuid(), 'kind' => self::KIND, 'provider' => self::PROVIDER, 'created_at' => now()]);
    }

    public static function newVerifyToken(): ?string
    {
        $config = self::config();
        $token = Str::random(40);

        return $config && DB::table('platform_integrations')->where('kind', self::KIND)->update([
            'credentials' => Crypt::encryptString(json_encode(['app_secret' => $config['app_secret'], 'verify_token' => $token])),
        ]) ? $token : null;
    }

    public static function complete(?array $config): bool
    {
        return $config && $config['app_id'] !== '' && $config['config_id'] !== '' && $config['app_secret'] !== '';
    }

    public static function ready(): bool
    {
        $config = self::config();

        return self::complete($config) && $config['active'];
    }

    public static function secret(): string
    {
        return self::config()['app_secret'] ?? '';
    }

    public static function appId(): string
    {
        return self::config()['app_id'] ?? '';
    }

    public static function signingReady(): bool
    {
        return self::secret() !== '';
    }

    public static function signed(string $raw, ?string $header, ?string $secret = null): bool
    {
        $secret ??= self::secret();

        return $secret !== '' && is_string($header) && hash_equals('sha256=' . hash_hmac('sha256', $raw, $secret), $header);
    }

    public static function webhookUrl(): string
    {
        return rtrim((string) config('app.url'), '/') . '/api/webhooks/platform/whatsapp';
    }

    public static function check(string $appId, string $appSecret): array
    {
        try {
            $response = Http::withToken("{$appId}|{$appSecret}")->acceptJson()->connectTimeout(5)->timeout(15)
                ->get(CloudApiProvider::base() . '/' . $appId, ['fields' => 'id,name']);
        } catch (\Throwable) {
            return ['ok' => false, 'message' => 'No se pudo conectar con Meta. Inténtalo de nuevo en unos minutos.'];
        }

        if ($response->failed() || (string) $response->json('id') !== $appId) {
            return ['ok' => false, 'message' => 'Meta no reconoce ese identificador con esa clave secreta. Cópialos de nuevo desde Configuración de la app → Básica.'];
        }

        return ['ok' => true, 'message' => 'Meta reconoce la aplicación «' . mb_substr((string) $response->json('name'), 0, 80) . '».'];
    }

    public static function present(?string $verifyToken = null): array
    {
        $config = self::config();

        return [
            'configured'   => self::complete($config),
            'active'       => (bool) ($config['active'] ?? false),
            'app_id'       => ($config['app_id'] ?? '') ?: null,
            'config_id'    => ($config['config_id'] ?? '') ?: null,
            'secret_saved' => ($config['app_secret'] ?? '') !== '',
            'coexistence'  => (bool) ($config['coexistence'] ?? false),
            'weekly_limit' => $config['weekly_limit'] ?? self::WEEKLY_LIMITS[0],
            'limits'       => self::WEEKLY_LIMITS,
            'webhook_url'  => self::webhookUrl(),
            'verify_token' => $verifyToken,
            'saved_at'     => $config ? Carbon::parse($config['updated_at'])->toIso8601String() : null,
        ];
    }
}
