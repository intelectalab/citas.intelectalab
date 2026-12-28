<?php

namespace App\Support\PlatformGrowth;

use App\Support\PlatformInbox\Consents;
use App\Support\PlatformMail;
use App\Support\Rls;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Unsubscribe
{
    private const SOURCE = 'unsubscribe';

    public static function handle(string $id, ?bool $grant): ?array
    {
        return Rls::bypass(function () use ($id, $grant) {
            $row = Str::isUuid($id) ? DB::table('platform_messages')->where('id', $id)->where('direction', 'out')->where('category', 'marketing')->whereNotNull('to_address')->first() : null;

            if (!$row) {
                return null;
            }

            $current = fn () => DB::table('platform_contact_consents')->where('channel', $row->channel)->where('address', $row->to_address)->first();
            $undo = fn (?object $consent) => $consent && !$consent->granted && $consent->source === self::SOURCE;

            if ($grant === false) {
                Consents::set($row->channel, $row->to_address, false, self::SOURCE, ['message' => $row->id]);
            }

            if ($grant === true) {
                abort_unless($undo($current()), 422, 'Desde este enlace ya no se puede deshacer. Escríbenos y lo cambiamos.');
                Consents::set($row->channel, $row->to_address, true, 'unsubscribe_undo', ['message' => $row->id]);
            }

            $consent = $current();
            $name = $row->tenant_ref ? DB::table('users')->where('tenant_id', $row->tenant_ref)->where('is_owner', true)->value('first_name') : strtok((string) DB::table('web_leads')->where('id', $row->lead_id)->value('name'), ' ');

            return ['company' => PlatformMail::productName(), 'name' => (string) $name, 'unsubscribed' => !$consent?->granted, 'can_undo' => $undo($consent)];
        });
    }
}
