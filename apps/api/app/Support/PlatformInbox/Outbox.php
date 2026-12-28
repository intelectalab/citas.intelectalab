<?php

namespace App\Support\PlatformInbox;

use App\Support\MessageRates;
use App\Support\PlatformWhatsApp;
use App\Support\Rls;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Outbox
{
    private const RANK = ['queued' => 0, 'sent' => 1, 'simulated' => 1, 'delivered' => 2, 'read' => 3];

    public static function providerId(?string $id): ?string
    {
        return $id !== null && strlen($id) > 190 ? 'sha256:' . hash('sha256', $id) : ($id ?: null);
    }

    public static function template(string $name, ?string $language = null): ?array
    {
        return collect(PlatformWhatsApp::catalog())->first(fn ($row) => $row['name'] === $name && (!$language || $row['language'] === $language));
    }

    public static function category(?string $template, ?string $language = null): string
    {
        $category = $template ? strtolower((string) (self::template($template, $language)['category'] ?? 'utility')) : 'service';

        return in_array($category, ['marketing', 'utility', 'authentication', 'service'], true) ? $category : 'utility';
    }

    public static function cost(string $channel, string $category): string
    {
        return (string) (MessageRates::current($channel, $category)->cost ?? '0');
    }

    public static function filled(string $name, array $params, ?string $language): string
    {
        $text = (string) (self::template($name, $language)['body'] ?? '') ?: "Plantilla «{$name}»";

        foreach (array_values($params) as $index => $value) {
            $text = preg_replace('/\{\{\s*' . ($index + 1) . '\s*\}\}/', addcslashes((string) $value, '\\$'), $text) ?? $text;
        }

        return $text;
    }

    public static function sentValues(array $sent, string $to, string $body, ?string $template = null, ?string $category = null, string $channel = 'whatsapp'): array
    {
        $category ??= self::category($template);
        $ok = (bool) $sent['ok'];

        return [
            'direction'           => 'out',
            'to_address'          => $to,
            'body'                => mb_substr($body, 0, 20000),
            'template'            => $template,
            'category'            => $category,
            'status'              => $ok ? (!empty($sent['simulated']) ? 'simulated' : 'sent') : 'failed',
            'unit_cost'           => $ok && empty($sent['simulated']) ? self::cost($channel, $category) : 0,
            'provider_message_id' => self::providerId($sent['id'] ?? null),
            'error'               => $ok ? null : mb_substr((string) $sent['message'], 0, 500),
            'sent_at'             => $ok ? now() : null,
        ];
    }

    public static function notice(string $tenantId, string $phone, string $body, ?string $template, array $sent): void
    {
        try {
            Rls::bypass(fn () => DB::transaction(fn () => DB::table('platform_messages')->insert(self::sentValues($sent, $phone, $body, $template, 'utility') + [
                'id' => (string) Str::orderedUuid(), 'channel' => 'whatsapp', 'tenant_ref' => $tenantId, 'created_at' => Conversations::stamp(),
                'conversation_id' => DB::table('platform_conversations')->where('channel', 'whatsapp')->where('external_id', $phone)->value('id'),
            ])));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function status(string $providerId, string $status, ?array $error, mixed $timestamp): bool
    {
        return DB::transaction(function () use ($providerId, $status, $error, $timestamp) {
            $row = DB::table('platform_messages')->where('provider_message_id', self::providerId($providerId))->where('direction', 'out')->lockForUpdate()->first();

            if (!$row) {
                return false;
            }

            $at = is_numeric($timestamp) ? Carbon::createFromTimestamp((int) $timestamp) : now();

            if ($status === 'failed') {
                if (in_array($row->status, ['delivered', 'read'], true)) {
                    return false;
                }

                $detail = (string) ($error['error_data']['details'] ?? $error['title'] ?? $error['message'] ?? 'Meta no pudo entregar el mensaje.');

                return DB::table('platform_messages')->where('id', $row->id)->update(['status' => 'failed', 'unit_cost' => 0, 'error' => mb_substr($detail, 0, 500)]) > 0;
            }

            if (!isset(self::RANK[$status]) || self::RANK[$status] <= (self::RANK[$row->status] ?? -1) || in_array($row->status, ['failed', 'not_sent'], true)) {
                return false;
            }

            return DB::table('platform_messages')->where('id', $row->id)->update(['status' => $status] + match ($status) {
                'delivered' => ['delivered_at' => $at],
                'read'      => ['read_at' => $at, 'delivered_at' => $row->delivered_at ?? $at],
                default     => [],
            }) > 0;
        });
    }
}
