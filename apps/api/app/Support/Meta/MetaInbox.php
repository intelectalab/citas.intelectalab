<?php

namespace App\Support\Meta;

use App\Models\Tenant;
use App\Models\User;
use App\Support\Inbox\Inbound;
use App\Support\IntegrationLog;
use App\Support\WhatsApp;
use App\Support\WhatsApp\SendFailed;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MetaInbox
{
    public const KIND = 'meta';

    public const CHANNELS = ['instagram', 'messenger'];

    public const PART_CHARS = 950;

    public static function row(string $tenantId): ?object
    {
        return DB::table('tenant_integrations')->where('tenant_id', $tenantId)->where('kind', self::KIND)->first();
    }

    public static function config(string $tenantId): ?array
    {
        $row = self::row($tenantId);

        if (!$row) {
            return null;
        }

        $settings = is_string($row->settings) ? (json_decode($row->settings, true) ?: []) : (array) $row->settings;

        try {
            $secret = $row->credentials ? (json_decode(Crypt::decryptString($row->credentials), true) ?: []) : [];
        } catch (\Throwable) {
            $secret = [];
        }

        return $settings + ['page_id' => '', 'instagram_id' => null, 'token' => $secret['token'] ?? null, 'app_secret' => $secret['app_secret'] ?? null, 'verify_token' => $secret['verify_token'] ?? null];
    }

    public static function connected(string $tenantId): bool
    {
        $config = self::config($tenantId);

        return $config && filled($config['page_id']) && filled($config['token']) && filled($config['app_secret']);
    }

    public static function simulated(): bool
    {
        return (bool) config('services.whatsapp.simulate');
    }

    public static function save(Tenant $tenant, array $data): void
    {
        $old = self::config($tenant->id) ?? [];
        $same = ($old['page_id'] ?? null) === $data['page_id'] && ($old['instagram_id'] ?? null) === ($data['instagram_id'] ?? null) && blank($data['token'] ?? null);
        $settings = ['page_id' => $data['page_id'], 'instagram_id' => ($data['instagram_id'] ?? null) ?: null]
            + ($same ? array_intersect_key($old, array_flip(['page_name', 'tested_at', 'test_ok', 'test_message'])) : []);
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
        $row = self::row($tenant->id);

        $row
            ? DB::table('tenant_integrations')->where('id', $row->id)->update($values)
            : DB::table('tenant_integrations')->insert($values + ['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'kind' => self::KIND, 'created_at' => now()]);
    }

    public static function test(Tenant $tenant): array
    {
        $config = self::config($tenant->id);
        $result = self::simulated() ? ['ok' => true, 'message' => 'Simulación: no se consultó a Meta.', 'name' => 'Página de prueba'] : (new GraphClient($config))->check();
        $row = self::row($tenant->id);
        $settings = is_string($row->settings) ? (json_decode($row->settings, true) ?: []) : (array) $row->settings;
        DB::table('tenant_integrations')->where('id', $row->id)->update([
            'settings'   => json_encode(['page_name' => $result['name'] ?? ($settings['page_name'] ?? null), 'tested_at' => now()->toIso8601String(), 'test_ok' => $result['ok'], 'test_message' => $result['message']] + $settings),
            'updated_at' => now(),
        ]);
        IntegrationLog::write($tenant->id, self::KIND, 'meta', 'test', $result['ok'], $result['message']);

        return $result;
    }

    private static function mask(?string $value): ?string
    {
        return filled($value) ? str_repeat('•', 8) . mb_substr($value, -4) : null;
    }

    public static function present(Tenant $tenant, bool $edit): array
    {
        $config = self::config($tenant->id);

        return [
            'connected'        => self::connected($tenant->id),
            'page_id'          => (string) ($config['page_id'] ?? ''),
            'instagram_id'     => $config['instagram_id'] ?? null,
            'page_name'        => $config['page_name'] ?? null,
            'token_saved'      => self::mask($config['token'] ?? null),
            'app_secret_saved' => self::mask($config['app_secret'] ?? null),
            'verify_token'     => $edit ? ($config['verify_token'] ?? null) : null,
            'tested_at'        => $config['tested_at'] ?? null,
            'test_ok'          => $config['test_ok'] ?? null,
            'test_message'     => $config['test_message'] ?? null,
            'webhook_url'      => rtrim((string) config('app.url'), '/') . '/api/webhooks/meta/' . $tenant->id,
            'can_edit'         => $edit,
        ];
    }

    public static function signatureValid(array $config, string $raw, ?string $header): bool
    {
        $secret = (string) ($config['app_secret'] ?? '');

        return $secret !== '' && is_string($header) && hash_equals('sha256=' . hash_hmac('sha256', $raw, $secret), $header);
    }

    public static function receive(Tenant $tenant, array $config, array $payload): int
    {
        $channel = match ($payload['object'] ?? null) {
            'page'      => 'messenger',
            'instagram' => 'instagram',
            default     => null,
        };
        $own = (string) ($channel === 'instagram' ? ($config['instagram_id'] ?? '') : $config['page_id']);
        $saved = 0;

        if (!$channel || $own === '') {
            return 0;
        }

        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            if ((string) ($entry['id'] ?? '') !== $own) {
                continue;
            }

            foreach ((array) ($entry['messaging'] ?? []) as $event) {
                $saved += is_array($event) && self::inbound($tenant, $config, $channel, $own, $event) ? 1 : 0;
            }
        }

        return $saved;
    }

    private static function conversationFor(Tenant $tenant, array $config, string $channel, string $externalId): object
    {
        $find = fn () => DB::table('whatsapp_conversations')->where('tenant_id', $tenant->id)->where('channel', $channel)->where('external_id', $externalId)->first();

        if ($row = $find()) {
            return $row;
        }

        DB::table('whatsapp_conversations')->insertOrIgnore([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'channel' => $channel, 'external_id' => $externalId, 'phone' => null,
            'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $find();
    }

    private static function inbound(Tenant $tenant, array $config, string $channel, string $own, array $event): ?object
    {
        $message = $event['message'] ?? null;
        $sender = (string) ($event['sender']['id'] ?? '');

        if (!is_array($message) && is_array($event['postback'] ?? null)) {
            $message = ['mid' => $event['postback']['mid'] ?? null, 'text' => $event['postback']['title'] ?? '', 'referral' => $event['postback']['referral'] ?? null];
        }

        if (!is_array($message) || empty($message['mid']) || !empty($message['is_echo']) || !empty($message['is_deleted'])
            || $sender === '' || strlen($sender) > 64 || $sender === $own || $sender === (string) $config['page_id'] || $sender === (string) ($config['instagram_id'] ?? '')) {
            return null;
        }

        $mid = (string) $message['mid'];
        $mid = strlen($mid) > 190 ? 'sha256:' . hash('sha256', $mid) : $mid;
        $text = trim((string) ($message['text'] ?? ''));
        $attachment = collect((array) ($message['attachments'] ?? []))->first(fn ($a) => is_array($a));
        $type = $text !== '' && !$attachment ? 'text' : (string) ($attachment['type'] ?? 'other');
        $label = ['text' => '', 'image' => '[Imagen]', 'audio' => '[Audio]', 'video' => '[Video]', 'file' => '[Documento]'][$type] ?? '[Mensaje que el sistema aún no muestra]';
        $stamp = $event['timestamp'] ?? null;
        $at = is_numeric($stamp) ? Carbon::createFromTimestampMs((int) $stamp)->min(now()) : now();

        $row = Inbound::store($tenant, $mid, fn () => self::conversationFor($tenant, $config, $channel, $sender), [
            'type' => $type === 'text' ? 'text' : 'other',
            'body' => mb_substr(trim("{$label} {$text}"), 0, 20000),
        ], $at);

        if (!$row) {
            return null;
        }

        if (!DB::table('whatsapp_conversations')->where('id', $row->conversation_id)->value('contact_name') && !self::simulated()
            && ($name = (new GraphClient($config))->name($channel, $sender))) {
            DB::table('whatsapp_conversations')->where('id', $row->conversation_id)->update(['contact_name' => $name]);
        }

        $url = $attachment['payload']['url'] ?? null;

        if (is_string($url) && in_array($type, ['image', 'audio', 'video', 'file'], true)) {
            WhatsApp::keepMedia($tenant, $row, GraphClient::download($url), null, self::KIND, 'meta');
        }

        Inbound::process($tenant, $row, $text, $message, $at, $type);

        return $row;
    }

    public static function parts(string $text): array
    {
        $parts = [];
        $rest = trim($text);

        while (mb_strlen($rest) > self::PART_CHARS) {
            $piece = mb_substr($rest, 0, self::PART_CHARS);
            $cut = max((int) mb_strrpos($piece, "\n"), (int) mb_strrpos($piece, ' '));
            $cut = $cut > self::PART_CHARS / 2 ? $cut : self::PART_CHARS;
            $parts[] = trim(mb_substr($rest, 0, $cut));
            $rest = trim(mb_substr($rest, $cut));
        }

        return $rest === '' ? $parts : [...$parts, $rest];
    }

    public static function reply(Tenant $tenant, object $conversation, string $text, ?User $user, bool $assistant = false): object
    {
        $text = trim($text);
        $config = self::config($tenant->id);

        if ($text === '') {
            throw ValidationException::withMessages(['body' => 'Escribe el mensaje.']);
        }

        if (!$config || !self::connected($tenant->id)) {
            throw ValidationException::withMessages(['body' => 'Tu empresa no tiene conectados Instagram y Messenger: hazlo en Configuración → Mensajes.']);
        }

        if (!WhatsApp::windowOpen($conversation)) {
            throw ValidationException::withMessages(['body' => 'Pasaron más de 24 horas desde el último mensaje de la persona: Meta no deja responder hasta que vuelva a escribir.']);
        }

        $last = null;

        foreach (self::parts($text) as $part) {
            $error = null;
            $id = null;

            try {
                $id = self::simulated() ? 'sim-' . Str::uuid() : (new GraphClient($config))->sendText((string) $conversation->external_id, $part);
            } catch (SendFailed $e) {
                $error = mb_substr($e->getMessage(), 0, 500);
                IntegrationLog::write($tenant->id, self::KIND, 'meta', 'send', false, $error);
            }

            $last = WhatsApp::record($conversation, [
                'direction' => 'out', 'type' => 'text', 'body' => $part, 'status' => $error ? 'failed' : (self::simulated() ? 'simulated' : 'sent'),
                'provider_message_id' => $id && strlen($id) > 190 ? 'sha256:' . hash('sha256', $id) : $id,
                'sent_by' => $user?->id, 'by_assistant' => $assistant, 'error' => $error, 'sent_at' => $error ? null : now(),
            ]);

            if ($error) {
                return $last;
            }
        }

        if (!$assistant) {
            DB::table('whatsapp_conversations')->where('id', $conversation->id)->update(['unread' => 0, 'assistant_started_at' => null]);
        }

        return $last;
    }
}
