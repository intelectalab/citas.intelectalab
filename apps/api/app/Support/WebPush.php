<?php

namespace App\Support;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class WebPush
{
    public const KIND = 'push';

    public const HOSTS = ['fcm.googleapis.com', 'android.googleapis.com', '.push.services.mozilla.com', '.push.apple.com', '.notify.windows.com'];

    public const TTL = 86400;

    private const RECORD = 4096;

    private const LOCK = 'web-push-keys';

    private const PUBLIC_DER = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    public static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function unb64(string $text): string
    {
        return (string) base64_decode(strtr($text, '-_', '+/'), true);
    }

    public static function trusted(string $endpoint): bool
    {
        $url = parse_url($endpoint);

        if (!is_array($url) || ($url['scheme'] ?? '') !== 'https' || isset($url['user']) || isset($url['pass']) || isset($url['port']) || preg_match('/[\s\\\\]/', $endpoint)) {
            return false;
        }

        $host = strtolower((string) ($url['host'] ?? ''));

        return collect(self::HOSTS)->contains(fn ($allowed) => str_starts_with($allowed, '.') ? str_ends_with($host, $allowed) : $host === $allowed);
    }

    public static function validKeys(string $p256dh, string $auth): bool
    {
        $public = self::unb64($p256dh);

        return strlen($public) === 65 && $public[0] === "\x04" && strlen(self::unb64($auth)) === 16 && openssl_pkey_get_public(self::publicPem($public)) !== false;
    }

    public static function keys(): array
    {
        return Rls::bypass(function () {
            $read = fn () => DB::table('platform_integrations')->where('kind', self::KIND)->value('credentials');

            if (!$stored = $read()) {
                $stored = DB::transaction(function () use ($read) {
                    DB::select('select pg_advisory_xact_lock(hashtext(?))', [self::LOCK]);

                    if ($existing = $read()) {
                        return $existing;
                    }

                    $pair = self::newPair();
                    $credentials = Crypt::encryptString((string) json_encode(['public' => self::b64($pair['public']), 'private' => self::b64($pair['private'])]));
                    DB::table('platform_integrations')->insert(['id' => (string) Str::uuid(), 'kind' => self::KIND, 'provider' => 'vapid', 'mode' => 'production', 'credentials' => $credentials, 'settings' => '{}', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

                    return $credentials;
                });
            }

            return json_decode(Crypt::decryptString($stored), true);
        });
    }

    public static function publicKey(): string
    {
        return self::keys()['public'];
    }

    public static function newPair(): array
    {
        $options = ['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC];
        $key = @openssl_pkey_new($options);

        foreach ([dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf', dirname((string) php_ini_loaded_file()) . '/extras/ssl/openssl.cnf'] as $config) {
            $key = $key ?: (is_file($config) ? @openssl_pkey_new($options + ['config' => $config]) : false);
        }

        if (!$key) {
            throw new \RuntimeException('El servidor no pudo crear las llaves de los avisos.');
        }

        $ec = openssl_pkey_get_details($key)['ec'];
        $pad = fn (string $bytes) => str_pad($bytes, 32, "\0", STR_PAD_LEFT);

        return ['public' => "\x04" . $pad($ec['x']) . $pad($ec['y']), 'private' => $pad($ec['d'])];
    }

    private static function pem(string $label, string $der): string
    {
        return "-----BEGIN {$label}-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END {$label}-----\n";
    }

    private static function publicPem(string $public): string
    {
        return self::pem('PUBLIC KEY', hex2bin(self::PUBLIC_DER) . $public);
    }

    private static function privatePem(string $private, string $public): string
    {
        return self::pem('EC PRIVATE KEY', hex2bin('30770201010420') . $private . hex2bin('a00a06082a8648ce3d030107a144034200') . $public);
    }

    public static function encrypt(string $text, string $p256dh, string $auth, ?array $pair = null, ?string $salt = null): string
    {
        $pair ??= self::newPair();
        $salt ??= random_bytes(16);
        $receiver = self::unb64($p256dh);
        $secret = openssl_pkey_derive(self::publicPem($receiver), self::privatePem($pair['private'], $pair['public']), 32);

        if ($secret === false) {
            throw new \RuntimeException('Las llaves de este dispositivo no sirven.');
        }

        $mac = fn (string $key, string $data) => hash_hmac('sha256', $data, $key, true);
        $input = $mac($mac(self::unb64($auth), str_pad($secret, 32, "\0", STR_PAD_LEFT)), "WebPush: info\0" . $receiver . $pair['public'] . "\x01");
        $base = $mac($salt, $input);
        $key = substr($mac($base, "Content-Encoding: aes128gcm\0\x01"), 0, 16);
        $nonce = substr($mac($base, "Content-Encoding: nonce\0\x01"), 0, 12);
        $cipher = openssl_encrypt($text . "\x02", 'aes-128-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag);

        return $salt . pack('N', self::RECORD) . chr(65) . $pair['public'] . $cipher . $tag;
    }

    public static function authorization(string $endpoint): string
    {
        $keys = self::keys();
        $url = parse_url($endpoint);
        $site = (string) config('app.frontend_url');
        $head = self::b64((string) json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $body = self::b64((string) json_encode(['aud' => "https://{$url['host']}", 'exp' => now()->addHours(12)->getTimestamp(), 'sub' => str_starts_with($site, 'https://') ? $site : 'https://localhost'], JSON_UNESCAPED_SLASHES));
        openssl_sign("{$head}.{$body}", $der, self::privatePem(self::unb64($keys['private']), self::unb64($keys['public'])), OPENSSL_ALGO_SHA256);

        return "vapid t={$head}.{$body}." . self::b64(self::rawSignature($der)) . ", k={$keys['public']}";
    }

    public static function rawSignature(string $der): string
    {
        $at = 2;
        $parts = [];

        for ($i = 0; $i < 2; $i++) {
            $length = ord($der[$at + 1]);
            $parts[] = str_pad(ltrim(substr($der, $at + 2, $length), "\0"), 32, "\0", STR_PAD_LEFT);
            $at += 2 + $length;
        }

        return implode('', $parts);
    }

    public static function hash(string $endpoint): string
    {
        return hash('sha256', $endpoint);
    }

    public static function subscribe(string $tenantId, string $userId, string $endpoint, string $p256dh, string $auth, ?string $device): void
    {
        Rls::bypass(fn () => DB::transaction(function () use ($tenantId, $userId, $endpoint, $p256dh, $auth, $device) {
            $values = ['tenant_id' => $tenantId, 'user_id' => $userId, 'endpoint' => $endpoint, 'p256dh' => $p256dh, 'auth' => $auth, 'device' => $device ? mb_substr($device, 0, 120) : null, 'updated_at' => now()];
            DB::table('push_subscriptions')->upsert([$values + ['id' => (string) Str::uuid(), 'endpoint_hash' => self::hash($endpoint), 'created_at' => now()]], ['endpoint_hash'], array_keys($values));
        }));
    }

    public static function forget(string $userId, string $endpoint): void
    {
        Rls::bypass(fn () => DB::table('push_subscriptions')->where('user_id', $userId)->where('endpoint_hash', self::hash($endpoint))->delete());
    }

    public static function queue(string $tenantId, string $userId, string $title, ?string $body, ?string $link, ?string $type = null): void
    {
        if (GatewayRefunds::rehearsing() || DemoBusinesses::is($tenantId) || !DB::table('push_subscriptions')->where('tenant_id', $tenantId)->where('user_id', $userId)->exists()) {
            return;
        }

        [$title, $body] = self::discreet($tenantId, $type, $title, $body);
        $send = function () use ($tenantId, $userId, $title, $body, $link) {
            try {
                self::deliver($tenantId, $userId, $title, $body, $link);
            } catch (\Throwable $e) {
                report($e);
            }
        };

        if (app()->runningInConsole() && !app()->runningUnitTests()) {
            DB::afterCommit(fn () => Rls::asTenant($tenantId, $send));
        } else {
            TenantJobs::afterResponse($send, $tenantId);
        }
    }

    private const PLAIN = ['team', 'stock', 'summary'];

    private const DISCREET = [
        'appointments'  => 'Hay novedades en tu agenda',
        'confirmations' => 'Hay citas sin confirmar',
        'walkin'        => 'Hay movimiento en la cola o en la lista de espera',
        'money'         => 'Hay un aviso de caja o pagos',
        'records'       => 'Hay un aviso de fichas o atenciones',
    ];

    private static function discreet(string $tenantId, ?string $type, string $title, ?string $body): array
    {
        $category = $type === null ? null : Notifier::categoryOf($type);
        $tenant = in_array($category, self::PLAIN, true) || ($type !== null && str_starts_with($type, 'subscription.')) ? null : Tenant::with(['settings', 'businessType'])->find($tenantId);

        return !$tenant || RuleCatalog::value($tenant, 'notices.phone_details')
            ? [$title, $body]
            : [self::DISCREET[$category] ?? 'Tienes un aviso nuevo', 'Ábrelo para ver el detalle.'];
    }

    public static function internal(?string $link): string
    {
        return is_string($link) && preg_match('#^/(?![/\\\\])[^\s\\\\]*$#', $link) ? $link : '/';
    }

    public static function deliver(string $tenantId, string $userId, string $title, ?string $body, ?string $link, ?string $only = null): int
    {
        $devices = DB::table('push_subscriptions')->where('tenant_id', $tenantId)->where('user_id', $userId)->when($only, fn ($q, $hash) => $q->where('endpoint_hash', $hash))->get();
        $user = $devices->isEmpty() ? null : User::find($userId);

        if (!$user instanceof User || $user->status !== 'active' || $user->tenant_id !== $tenantId || !$user->tokens()->exists()) {
            DB::table('push_subscriptions')->whereIn('id', $devices->pluck('id'))->delete();

            return 0;
        }

        $payload = (string) json_encode(['title' => mb_substr($title, 0, 120), 'body' => $body ? mb_substr($body, 0, 240) : null, 'link' => self::internal($link)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $sent = 0;

        foreach ($devices as $device) {
            if (!self::trusted($device->endpoint)) {
                DB::table('push_subscriptions')->where('id', $device->id)->delete();

                continue;
            }

            try {
                $response = Http::timeout(6)->connectTimeout(3)->withoutRedirecting()
                    ->withHeaders(['Authorization' => self::authorization($device->endpoint), 'Content-Encoding' => 'aes128gcm', 'TTL' => (string) self::TTL, 'Urgency' => 'normal'])
                    ->withBody(self::encrypt($payload, $device->p256dh, $device->auth), 'application/octet-stream')->post($device->endpoint);
            } catch (\Throwable $e) {
                report($e);

                continue;
            }

            if (in_array($response->status(), [404, 410], true)) {
                DB::table('push_subscriptions')->where('id', $device->id)->delete();
            } elseif ($response->successful()) {
                $sent++;
            }
        }

        return $sent;
    }
}
