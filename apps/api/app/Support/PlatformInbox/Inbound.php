<?php

namespace App\Support\PlatformInbox;

use App\Jobs\SortPlatformConversationJob;
use App\Support\Assistant;
use App\Support\Assistant\Classifier;
use App\Support\Inbox\CategorySuggester;
use App\Support\Inbox\InboxSettings;
use App\Support\Inbox\Sources;
use App\Support\IntegrationLog;
use App\Support\PlatformWhatsApp;
use App\Support\Promotions;
use App\Support\Queues;
use App\Support\Rls;
use App\Support\WhatsApp;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class Inbound
{
    public static function store(string $channel, string $externalId, string $providerId, string $body, Carbon $at, array $contact = [], ?array $referral = null, mixed $contextId = null): ?object
    {
        $providerId = Outbox::providerId($providerId);
        $row = DB::transaction(function () use ($channel, $externalId, $providerId, $body, $at, $contact, $referral, $contextId) {
            InboxSettings::lock("platform-inbound:{$providerId}");

            if (DB::table('platform_messages')->where('provider_message_id', $providerId)->exists()) {
                return null;
            }

            $row = Conversations::open($channel, $externalId, $contact);
            $row = Contacts::link($row);
            Conversations::record($row, ['direction' => 'in', 'status' => 'received', 'body' => mb_substr($body, 0, 20000), 'provider_message_id' => $providerId, 'sent_at' => $at]);
            $values = ['last_inbound_at' => $at, 'unread' => DB::raw('unread + 1'), 'status' => $row->status === 'closed' ? 'open' : $row->status];

            if (!$row->first_inbound_at) {
                [$source, $detail] = self::source($row, $referral, $contextId, $at);
                $values += ['first_inbound_at' => $at, 'source' => $source, 'source_detail' => $detail ? json_encode($detail) : null];
            }

            DB::table('platform_conversations')->where('id', $row->id)->update($values);
            Contacts::log($row, 'in', $body);

            return Conversations::row($row->id);
        });

        if ($row) {
            self::after($row, $body);
        }

        return $row;
    }

    private static function source(object $row, ?array $referral, mixed $contextId, Carbon $at): array
    {
        if ($row->channel === 'web') {
            return ['web', null];
        }

        if ($referral && ($detail = Sources::adDetail($referral))) {
            return ['ad', $detail];
        }

        $sent = fn () => DB::table('platform_messages')->whereNotNull('campaign_id')->where('direction', 'out');
        $id = is_string($contextId) && $contextId !== '' ? $sent()->where('provider_message_id', Outbox::providerId($contextId))->value('campaign_id') : null;

        if (!$id && filled($row->phone)) {
            $id = $sent()->where('channel', 'whatsapp')->where('to_address', $row->phone)->whereIn('status', ['sent', 'simulated', 'delivered', 'read'])
                ->where('sent_at', '<=', $at->copy()->addMinute()->toIso8601String())
                ->where('sent_at', '>=', $at->copy()->subHours((int) config('inbox.campaign_hours'))->toIso8601String())->orderByDesc('sent_at')->value('campaign_id');
        }

        return $id ? ['campaign', array_filter(['campaign_id' => $id, 'headline' => DB::table('platform_campaigns')->where('id', $id)->value('name')])] : ['direct', null];
    }

    private static function after(object $row, string $text): void
    {
        if ($row->channel === 'whatsapp' && Promotions::asksToStop($text)) {
            Consents::set('whatsapp', $row->phone, false, 'whatsapp_stop', ['text' => mb_substr($text, 0, 200), 'at' => now()->toIso8601String()]);
            Notes::event($row->id, 'Pidió no recibir más promociones por WhatsApp. Los avisos de su cuenta le siguen llegando.');
        }

        Queues::run(new SortPlatformConversationJob($row->id), fn () => self::sort($row->id));
    }

    public static function sort(string $conversationId): void
    {
        Rls::bypass(function () use ($conversationId) {
            $row = Conversations::row($conversationId);

            if (!$row || $row->status === 'closed') {
                return;
            }

            $text = (string) DB::table('platform_messages')->where('conversation_id', $row->id)->where('direction', 'in')->orderByDesc('created_at')->orderByDesc('id')->value('body');

            if ($row->channel === 'whatsapp' && Promotions::asksToStop($text)) {
                self::attempt(fn () => self::confirmStop($row));

                return;
            }

            if (blank($row->contact_name) && in_array($row->channel, MetaPage::CHANNELS, true)) {
                self::attempt(fn () => MetaPage::fetchName($row));
            }

            if (!$row->category) {
                self::attempt(fn () => self::suggest($row, $text));
            }

            $row = Conversations::row($conversationId);

            if (Settings::isComplaint($row->category) && $row->ai_enabled) {
                self::complaint($row);
            }

            self::attempt(fn () => Share::run($conversationId));
        });
    }

    private static function confirmStop(object $row): void
    {
        $text = 'Listo: ya no te enviaremos promociones por WhatsApp. Si necesitas ayuda, escríbenos por aquí.';
        Conversations::record($row, Outbox::sentValues(PlatformWhatsApp::direct((string) $row->phone, $text), (string) $row->phone, $text));
    }

    public static function complaint(object $row): void
    {
        DB::table('platform_conversations')->where('id', $row->id)->where('status', '!=', 'closed')
            ->update(['status' => 'needs_human', 'ai_enabled' => false, 'handoff_reason' => 'Es un reclamo: responde una persona.', 'updated_at' => now()]);
    }

    private static function attempt(callable $step): void
    {
        try {
            $step();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private static function suggest(object $row, string $text): void
    {
        $provider = Settings::ai() && $row->ai_enabled && trim($text) !== '' ? Assistant::provider() : null;

        if (!$provider instanceof Classifier || !($categories = Settings::active())) {
            return;
        }

        try {
            $index = CategorySuggester::choose($provider, array_column($categories, 'name'), $text);
        } catch (\Throwable $e) {
            IntegrationLog::write(null, 'ai', $provider->key(), 'answer', false, 'Categoría sugerida: ' . $e->getMessage());

            return;
        }

        if ($index !== null) {
            DB::table('platform_conversations')->where('id', $row->id)->whereNull('category')->update(['category' => $categories[$index]['id'], 'category_suggested' => true]);
        }
    }

    public static function whatsapp(array $value): int
    {
        $names = collect((array) ($value['contacts'] ?? []))->mapWithKeys(fn ($c) => [(string) ($c['wa_id'] ?? '') => $c['profile']['name'] ?? null])->all();
        $done = 0;

        foreach ((array) ($value['messages'] ?? []) as $message) {
            $from = is_array($message) ? WhatsApp::phone((string) ($message['from'] ?? '')) : '';

            if ($from === '' || empty($message['id'])) {
                continue;
            }

            $at = is_numeric($message['timestamp'] ?? null) ? Carbon::createFromTimestamp((int) $message['timestamp'])->min(now()) : now();
            $name = $names[$message['from']] ?? null;
            $stored = self::store('whatsapp', $from, (string) $message['id'], self::text($message), $at, ['contact_name' => is_string($name) ? $name : null], is_array($message['referral'] ?? null) ? $message['referral'] : null, $message['context']['id'] ?? null);
            $done += $stored ? 1 : 0;
        }

        foreach ((array) ($value['statuses'] ?? []) as $status) {
            if (!empty($status['id']) && Outbox::status((string) $status['id'], (string) ($status['status'] ?? ''), $status['errors'][0] ?? null, $status['timestamp'] ?? null)) {
                $done++;
            }
        }

        return $done;
    }

    private static function text(array $message): string
    {
        $type = (string) ($message['type'] ?? 'text');

        return trim(match ($type) {
            'text'        => (string) ($message['text']['body'] ?? ''),
            'button'      => (string) ($message['button']['text'] ?? ''),
            'interactive' => (string) ($message['interactive']['button_reply']['title'] ?? $message['interactive']['list_reply']['title'] ?? ''),
            'image'       => '[Imagen] ' . ($message['image']['caption'] ?? ''),
            'audio'       => '[Audio]',
            'video'       => '[Video] ' . ($message['video']['caption'] ?? ''),
            'document'    => '[Documento] ' . ($message['document']['filename'] ?? ''),
            'location'    => '[Ubicación]',
            'sticker'     => '[Sticker]',
            default       => '[Mensaje que el sistema aún no muestra]',
        });
    }
}
