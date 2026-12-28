<?php

namespace App\Support\PlatformInbox;

use App\Support\IntegrationLog;
use App\Support\Meta\GraphClient;
use App\Support\Meta\MetaEvent;
use App\Support\Meta\MetaInbox;
use App\Support\MetaApp;
use App\Support\WhatsApp\SendFailed;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MetaPage
{
    public const KIND = 'platform_meta';

    public const CHANNELS = ['instagram', 'messenger'];

    private static function row(): ?object
    {
        return DB::table('platform_integrations')->where('kind', self::KIND)->first();
    }

    public static function config(): ?array
    {
        $row = self::row();

        if (!$row) {
            return null;
        }

        try {
            $secret = $row->credentials ? (json_decode(Crypt::decryptString($row->credentials), true) ?: []) : [];
        } catch (\Throwable) {
            $secret = [];
        }

        return (json_decode((string) $row->settings, true) ?: []) + ['page_id' => '', 'instagram_id' => null]
            + array_intersect_key($secret, array_flip(['token', 'app_secret', 'verify_token'])) + ['token' => null, 'app_secret' => null, 'verify_token' => null];
    }

    public static function connected(): bool
    {
        $config = self::config();

        return $config && filled($config['page_id']) && filled($config['token']) && self::secret($config) !== '';
    }

    public static function secret(?array $config): string
    {
        return (string) (($config['app_secret'] ?? null) ?: (MetaApp::config()['app_secret'] ?? ''));
    }

    public static function signed(string $raw, ?string $header): bool
    {
        return MetaInbox::signatureValid(['app_secret' => self::secret(self::config())], $raw, $header);
    }

    public static function save(array $data): void
    {
        $old = self::config() ?? [];
        $taken = DB::table('tenant_integrations')->where('kind', MetaInbox::KIND)->where(fn ($q) => $q->where('settings->page_id', $data['page_id'])
            ->when($data['instagram_id'] ?? null, fn ($w, $id) => $w->orWhere('settings->instagram_id', $id)))->exists();

        if ($taken) {
            throw ValidationException::withMessages(['page_id' => 'Esa página o ese Instagram ya los usa un negocio. Aquí van solo los de CitasPro360.']);
        }

        $settings = ['page_id' => $data['page_id'], 'instagram_id' => ($data['instagram_id'] ?? null) ?: null];
        $values = [
            'provider'    => 'meta',
            'mode'        => 'production',
            'status'      => 'active',
            'settings'    => json_encode($settings),
            'credentials' => Crypt::encryptString(json_encode([
                'token'        => filled($data['token'] ?? null) ? trim($data['token']) : ($old['token'] ?? null),
                'app_secret'   => filled($data['app_secret'] ?? null) ? trim($data['app_secret']) : ($old['app_secret'] ?? null),
                'verify_token' => ($old['verify_token'] ?? null) ?: Str::random(40),
            ])),
            'updated_at'  => now(),
        ];
        $row = self::row();

        $row
            ? DB::table('platform_integrations')->where('id', $row->id)->update($values)
            : DB::table('platform_integrations')->insert($values + ['id' => (string) Str::uuid(), 'kind' => self::KIND, 'created_at' => now()]);
    }

    public static function remove(): void
    {
        DB::table('platform_integrations')->where('kind', self::KIND)->delete();
    }

    public static function test(): void
    {
        $row = self::row();

        if (!$row || !self::connected()) {
            throw ValidationException::withMessages(['page_id' => 'Guarda primero la página, el token y la clave secreta.']);
        }

        $result = MetaInbox::simulated() ? ['ok' => true, 'message' => 'Simulación: no se consultó a Meta.', 'name' => 'Página de prueba'] : (new GraphClient(self::config()))->check();
        DB::table('platform_integrations')->where('id', $row->id)->update([
            'settings'   => json_encode(['page_name' => $result['name'], 'tested_at' => now()->toIso8601String(), 'test_ok' => $result['ok'], 'test_message' => $result['message']] + (json_decode((string) $row->settings, true) ?: [])),
            'updated_at' => now(),
        ]);
        IntegrationLog::write(null, 'meta', 'meta', 'test', $result['ok'], $result['message']);
    }

    public static function present(): array
    {
        $config = self::config();
        $mask = fn (?string $value) => filled($value) ? str_repeat('•', 8) . mb_substr($value, -4) : null;

        return [
            'connected'        => self::connected(),
            'page_id'          => (string) ($config['page_id'] ?? ''),
            'instagram_id'     => $config['instagram_id'] ?? null,
            'page_name'        => $config['page_name'] ?? null,
            'token_saved'      => $mask($config['token'] ?? null),
            'app_secret_saved' => $mask($config['app_secret'] ?? null),
            'shared_secret'    => filled(MetaApp::config()['app_secret'] ?? null),
            'verify_token'     => $config['verify_token'] ?? null,
            'tested_at'        => $config['tested_at'] ?? null,
            'test_ok'          => $config['test_ok'] ?? null,
            'test_message'     => $config['test_message'] ?? null,
            'webhook_url'      => rtrim((string) config('app.url'), '/') . '/api/webhooks/platform/meta',
        ];
    }

    public static function receive(array $payload): int
    {
        $config = self::config();
        $channel = match ($payload['object'] ?? null) {
            'page'      => 'messenger',
            'instagram' => 'instagram',
            default     => null,
        };
        $own = (string) ($channel === 'instagram' ? ($config['instagram_id'] ?? '') : ($config['page_id'] ?? ''));
        $saved = 0;

        if (!$channel || $own === '') {
            return 0;
        }

        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            if ((string) ($entry['id'] ?? '') !== $own) {
                continue;
            }

            foreach ((array) ($entry['messaging'] ?? []) as $event) {
                $found = is_array($event) ? MetaEvent::parse($event, $config, $own) : null;
                $referral = $found?->message['referral'] ?? null;

                if ($found && Inbound::store($channel, $found->sender, $found->mid, $found->body, $found->at, [], is_array($referral) ? $referral : null)) {
                    $saved++;
                }
            }
        }

        return $saved;
    }

    public static function fetchName(object $row): void
    {
        $name = MetaInbox::simulated() || !self::connected() ? null : (new GraphClient(self::config()))->name($row->channel, $row->external_id);

        if ($name) {
            DB::table('platform_conversations')->where('id', $row->id)->update(['contact_name' => $name]);
        }
    }

    public static function send(object $row, string $text): array
    {
        if (!self::connected()) {
            return ['ok' => false, 'message' => 'El Instagram y el Messenger de la plataforma no están conectados: hazlo en «De dónde llegan».'];
        }

        if (MetaInbox::simulated()) {
            return ['ok' => true, 'message' => 'Enviado.', 'id' => 'sim-' . Str::uuid(), 'simulated' => true];
        }

        try {
            return ['ok' => true, 'message' => 'Enviado.', 'id' => (new GraphClient(self::config()))->sendText($row->external_id, $text)];
        } catch (SendFailed $e) {
            $message = str_replace('en Configuración → Mensajes', 'en «De dónde llegan»', $e->getMessage());
            IntegrationLog::write(null, 'meta', 'meta', 'send', false, $message);

            return ['ok' => false, 'message' => $message];
        }
    }
}
