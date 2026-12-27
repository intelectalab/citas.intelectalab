<?php

namespace App\Support\Inbox;

use App\Models\Tenant;
use App\Support\Assistant;
use App\Support\Meta\MetaInbox;
use App\Support\Promotions;
use App\Support\WhatsApp;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class Inbound
{
    private const TEXT_TYPES = ['text', 'button', 'interactive'];

    public static function store(Tenant $tenant, string $providerId, callable $conversation, array $values, Carbon $at): ?object
    {
        return DB::transaction(function () use ($tenant, $providerId, $conversation, $values, $at) {
            InboxSettings::lock("inbound:{$tenant->id}:{$providerId}");

            if (DB::table('whatsapp_messages')->where('tenant_id', $tenant->id)->where('provider_message_id', $providerId)->exists()) {
                return null;
            }

            $target = $conversation();
            $row = WhatsApp::record($target, $values + ['direction' => 'in', 'status' => 'received', 'provider_message_id' => $providerId, 'sent_at' => $at]);

            DB::table('whatsapp_conversations')->where('id', $target->id)->update([
                'last_inbound_at' => $at,
                'unread'          => DB::raw('unread + 1'),
                'status'          => $target->status === 'closed' ? 'open' : $target->status,
            ]);

            return $row;
        });
    }

    private static function attempt(callable $step): mixed
    {
        try {
            return $step();
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    private static function fresh(string $id): object
    {
        return DB::table('whatsapp_conversations')->where('id', $id)->first();
    }

    private static function attends(Tenant $tenant, object $conversation): bool
    {
        return Assistant::enabled($tenant) && $conversation->status !== 'needs_human';
    }

    private static function passToPerson(Tenant $tenant, object $row, string $reason): void
    {
        $conversation = self::fresh($row->conversation_id);

        if ($conversation->status === 'needs_human') {
            return;
        }

        Assistant::handoff($tenant, $conversation, $reason, true);
        Assistant::log($tenant, $conversation, $row, 'system', 'handoff', null, $reason);
    }

    public static function process(Tenant $tenant, object $row, string $text, array $message, Carbon $at, string $type): void
    {
        $id = $row->conversation_id;
        $meta = in_array(self::fresh($id)->channel, MetaInbox::CHANNELS, true);
        $audio = null;

        if ($type === 'audio' && !$meta && self::attends($tenant, self::fresh($id))) {
            $audio = self::attempt(fn () => self::transcribe($tenant, $row)) ?? ['reason' => 'Mandó un audio y no se pudo pasar a texto: escúchalo y responde tú.'];

            if (isset($audio['text'])) {
                $text = $audio['text'];
                DB::table('whatsapp_messages')->where('id', $row->id)->update(['body' => '[Audio] ' . $text]);
            }
        }

        $first = self::attempt(fn () => Sources::firstInbound($tenant, self::fresh($id), $text, $message, $at)) === true;

        if (!$meta && in_array($type, self::TEXT_TYPES, true) && Promotions::asksToStop($text)) {
            self::attempt(fn () => Promotions::stopFromWhatsApp($tenant, self::fresh($id)));

            return;
        }

        if ($first && self::attends($tenant, self::fresh($id))) {
            self::attempt(fn () => CategorySuggester::propose($tenant, self::fresh($id), $text));
        }

        self::attempt(fn () => Share::run($tenant, $id));
        $conversation = self::fresh($id);

        if ($conversation->status !== 'needs_human' && Categories::isComplaint($conversation->category_id)) {
            self::attempt(fn () => self::passToPerson($tenant, $row, 'Parece un reclamo: responde una persona.'));

            return;
        }

        if (isset($audio['reason'])) {
            self::attempt(fn () => self::passToPerson($tenant, $row, $audio['reason']));

            return;
        }

        if ($type === 'image') {
            $image = DB::table('whatsapp_messages')->where('id', $row->id)->first();

            if (self::attempt(fn () => ChatDeposits::voucher($tenant, $conversation, $image))) {
                return;
            }
        }

        if ($meta && $type !== 'text') {
            if (self::attends($tenant, $conversation)) {
                self::attempt(fn () => self::passToPerson($tenant, $row, 'Mandó una imagen, un audio o un archivo: revísalo y responde tú.'));
            }

            return;
        }

        $question = clone $row;
        $question->body = isset($audio['text']) ? $text : $row->body;
        self::attempt(fn () => Assistant::handle($tenant, $conversation, $question));
    }

    private static function transcribe(Tenant $tenant, object $row): array
    {
        $tenant->loadMissing('activeSubscription.plan');

        if (Assistant::quota($tenant, $row->conversation_id)['reached']) {
            return ['reason' => 'Mandó un audio y el asistente llegó a su tope del mes: escúchalo y responde tú.'];
        }

        return Transcriber::run($tenant, DB::table('whatsapp_messages')->where('id', $row->id)->first());
    }
}
