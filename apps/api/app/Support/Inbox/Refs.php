<?php

namespace App\Support\Inbox;

use App\Models\Tenant;
use App\Support\PublicBooking;
use App\Support\WhatsApp;
use Illuminate\Support\Facades\DB;

class Refs
{
    public const TEXTS = [
        'microsite' => 'Hola, vengo de su página web y quiero más información.',
        'qr'        => 'Hola, quiero más información.',
    ];

    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    private static function code(): string
    {
        $code = '';

        for ($i = 0; $i < 4; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $code;
    }

    public static function all(string $tenantId): array
    {
        $saved = (array) InboxSettings::get($tenantId, 'inbox.refs', []);

        if (count(array_intersect_key($saved, self::TEXTS)) === count(self::TEXTS)) {
            return $saved;
        }

        return DB::transaction(function () use ($tenantId) {
            InboxSettings::lock('inbox-refs:' . $tenantId);
            $codes = (array) InboxSettings::get($tenantId, 'inbox.refs', []);

            foreach (array_keys(self::TEXTS) as $source) {
                while (empty($codes[$source])) {
                    $code = self::code();

                    if (!in_array($code, $codes, true)) {
                        $codes[$source] = $code;
                    }
                }
            }

            InboxSettings::put($tenantId, ['inbox.refs' => $codes]);

            return $codes;
        });
    }

    public static function text(Tenant $tenant, string $source): string
    {
        return (self::TEXTS[$source] ?? self::TEXTS['microsite']) . ' (ref ' . self::all($tenant->id)[$source] . ')';
    }

    public static function phone(Tenant $tenant): ?string
    {
        $config = WhatsApp::config($tenant->id);
        $phone = WhatsApp::phone($config['display_phone'] ?? null);

        if ($phone === '') {
            $phone = WhatsApp::phone(PublicBooking::page($tenant)['socials']['whatsapp'] ?? null);
        }

        return $phone !== '' ? $phone : null;
    }

    public static function link(Tenant $tenant, string $source): ?string
    {
        $phone = self::phone($tenant);

        return $phone ? 'https://wa.me/' . $phone . '?text=' . rawurlencode(self::text($tenant, $source)) : null;
    }

    public static function sourceIn(string $tenantId, string $text): ?string
    {
        if (!preg_match('/\(\s*ref\s+([A-Z0-9]{4,8})\s*\)\s*$/iu', trim($text), $found)) {
            return null;
        }

        $source = array_search(strtoupper($found[1]), (array) InboxSettings::get($tenantId, 'inbox.refs', []), true);

        return is_string($source) && isset(self::TEXTS[$source]) ? $source : null;
    }
}
