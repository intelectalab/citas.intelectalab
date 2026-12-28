<?php

namespace App\Support\Meta;

use Illuminate\Support\Carbon;

class MetaEvent
{
    public static function parse(array $event, array $config, string $own): ?object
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
        $text = trim((string) ($message['text'] ?? ''));
        $attachment = collect((array) ($message['attachments'] ?? []))->first(fn ($a) => is_array($a));
        $type = $text !== '' && !$attachment ? 'text' : (string) ($attachment['type'] ?? 'other');
        $label = ['text' => '', 'image' => '[Imagen]', 'audio' => '[Audio]', 'video' => '[Video]', 'file' => '[Documento]'][$type] ?? '[Mensaje que el sistema aún no muestra]';
        $stamp = $event['timestamp'] ?? null;

        return (object) [
            'mid'        => strlen($mid) > 190 ? 'sha256:' . hash('sha256', $mid) : $mid,
            'sender'     => $sender,
            'text'       => $text,
            'type'       => $type,
            'body'       => mb_substr(trim("{$label} {$text}"), 0, 20000),
            'at'         => is_numeric($stamp) ? Carbon::createFromTimestampMs((int) $stamp)->min(now()) : now(),
            'message'    => $message,
            'attachment' => $attachment,
        ];
    }
}
