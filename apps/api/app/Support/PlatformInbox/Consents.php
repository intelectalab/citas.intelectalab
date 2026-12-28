<?php

namespace App\Support\PlatformInbox;

use App\Support\WhatsApp;
use Illuminate\Support\Facades\DB;

class Consents
{
    public const CHANNELS = ['email', 'whatsapp'];

    public const NO_PERMISSION = [
        'email'    => 'No aceptó recibir promociones por correo.',
        'whatsapp' => 'No aceptó recibir promociones por WhatsApp.',
    ];

    public static function address(string $channel, ?string $value): string
    {
        return $channel === 'whatsapp' ? WhatsApp::phone($value) : mb_substr(mb_strtolower(trim((string) $value)), 0, 190);
    }

    public static function set(string $channel, ?string $value, bool $granted, string $source, array $evidence = []): void
    {
        $address = self::address($channel, $value);

        if ($address === '') {
            return;
        }

        DB::table('platform_contact_consents')->upsert(
            [['channel' => $channel, 'address' => $address, 'granted' => $granted, 'source' => mb_substr($source, 0, 60), 'evidence' => json_encode((object) $evidence), 'updated_at' => now()]],
            ['channel', 'address'],
            ['granted', 'source', 'evidence', 'updated_at'],
        );

        if (!$granted) {
            DB::table('platform_messages')->where('channel', $channel)->where('to_address', $address)->where('status', 'queued')->where('category', 'marketing')
                ->update(['status' => 'not_sent', 'error' => 'Pidió no recibir promociones.', 'scheduled_at' => null]);
        }
    }

    public static function granted(string $channel, ?string $value): bool
    {
        $address = self::address($channel, $value);

        return $address !== '' && (bool) DB::table('platform_contact_consents')->where('channel', $channel)->where('address', $address)->value('granted');
    }

    public static function map(string $channel, array $addresses): array
    {
        $granted = [];

        foreach (array_chunk(array_values(array_unique(array_filter($addresses))), 1000) as $chunk) {
            $granted += DB::table('platform_contact_consents')->where('channel', $channel)->where('granted', true)->whereIn('address', $chunk)->pluck('granted', 'address')->all();
        }

        return $granted;
    }
}
