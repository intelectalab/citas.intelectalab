<?php

namespace App\Support\PlatformGrowth;

use App\Support\PlatformInbox\Consents;
use App\Support\PlatformInbox\Conversations;
use App\Support\PlatformInbox\Outbox;
use App\Support\PlatformInbox\Settings;
use App\Support\PlatformMail;
use App\Support\PlatformWhatsApp;
use App\Support\Promotions;
use App\Support\Rls;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Sender
{
    public const BATCH = 200;

    public const LATE_HOURS = 24;

    public const REACHED = ['sent', 'simulated', 'delivered', 'read'];

    private const UNSURE_MINUTES = 15;

    public static function opening(?Carbon $at = null): ?Carbon
    {
        $local = ($at ?? now())->copy()->setTimezone(Audience::zone());
        $hours = Promotions::hours();

        if ($local->hour >= $hours['from'] && $local->hour < $hours['until']) {
            return null;
        }

        $next = $local->copy()->startOfDay()->setTime($hours['from'], 0);

        return ($local->hour < $hours['from'] ? $next : $next->addDay())->utc();
    }

    public static function queue(string $id, string $channel, string $to, array $composed, ?object $person, array $values, ?Carbon $at = null): void
    {
        DB::table('platform_messages')->insertOrIgnore($values + $composed + [
            'id' => $id, 'direction' => 'out', 'channel' => $channel, 'to_address' => $to, 'status' => 'queued', 'lead_id' => $person?->lead_id, 'tenant_ref' => $person?->tenant_ref,
            'scheduled_at' => ($at ?? now())->toIso8601String(), 'created_at' => Conversations::stamp(),
            'conversation_id' => $channel === 'whatsapp' ? DB::table('platform_conversations')->where('channel', 'whatsapp')->where('external_id', $to)->value('id') : null,
        ]);
    }

    public static function skip(string $channel, ?string $to, string $reason, ?object $person, array $values): void
    {
        DB::table('platform_messages')->insertOrIgnore($values + [
            'id' => (string) Str::orderedUuid(), 'direction' => 'out', 'channel' => $channel, 'to_address' => $to ?: null, 'status' => 'not_sent', 'body' => '', 'error' => mb_substr($reason, 0, 500),
            'lead_id' => $person?->lead_id, 'tenant_ref' => $person?->tenant_ref, 'created_at' => Conversations::stamp(),
        ]);
    }

    public static function process(int $limit = 1000): int
    {
        if (!Settings::sending()) {
            return 0;
        }

        DB::table('platform_messages')->where('status', 'queued')->where('attempts', '>', 0)->where('scheduled_at', '<', now()->subMinutes(self::UNSURE_MINUTES)->toIso8601String())
            ->update(['status' => 'failed', 'error' => 'Se cortó el envío y no sabemos si llegó: no se repite para no escribir dos veces.']);
        $done = 0;

        while ($done < $limit && ($row = self::claim())) {
            self::deliver($row);
            $done++;
        }

        return $done;
    }

    private static function claim(): ?object
    {
        return DB::transaction(function () {
            $row = DB::selectOne("SELECT * FROM platform_messages WHERE status = 'queued' AND attempts = 0 AND scheduled_at <= ? ORDER BY scheduled_at, id LIMIT 1 FOR UPDATE SKIP LOCKED", [now()->toIso8601String()]);

            if ($row) {
                DB::table('platform_messages')->where('id', $row->id)->update(['attempts' => 1, 'scheduled_at' => now()]);
            }

            return $row;
        });
    }

    private static function close(object $row, string $status, ?string $error = null, array $more = []): void
    {
        DB::table('platform_messages')->where('id', $row->id)->update(['status' => $status, 'error' => $error ? mb_substr($error, 0, 500) : null] + $more);
    }

    private static function deliver(object $row): void
    {
        $promo = $row->category === 'marketing';

        if (Carbon::parse($row->scheduled_at)->lt(now()->subHours(self::LATE_HOURS))) {
            self::close($row, 'not_sent', 'Se pasó la hora de este mensaje.');

            return;
        }

        if ($promo && !Consents::granted($row->channel, $row->to_address)) {
            self::close($row, 'not_sent', Consents::NO_PERMISSION[$row->channel]);

            return;
        }

        if ($promo && ($opening = self::opening())) {
            DB::table('platform_messages')->where('id', $row->id)->update(['attempts' => 0, 'scheduled_at' => $opening]);

            return;
        }

        if ($row->channel === 'whatsapp') {
            $data = json_decode((string) $row->template_data, true) ?: [];
            $sent = PlatformWhatsApp::direct((string) $row->to_address, null, (string) $row->template, $data['params'] ?? [], $data['language'] ?? null);
            $values = Outbox::sentValues($sent, (string) $row->to_address, $row->body, $row->template, Outbox::category($row->template, $data['language'] ?? null));
            DB::table('platform_messages')->where('id', $row->id)->update(array_diff_key($values, ['category' => 1]));

            return;
        }

        PlatformMail::trySend((string) $row->to_address, (string) $row->subject, $row->body)
            ? self::close($row, 'sent', null, ['sent_at' => now(), 'unit_cost' => Outbox::cost('email', 'marketing')])
            : self::close($row, 'failed', 'El correo no salió: revisa la dirección o el correo de la plataforma.');
    }

    public static function lastPromo(object $person, int $days): ?Carbon
    {
        $at = DB::table('platform_messages')->where('direction', 'out')->where('category', 'marketing')->whereIn('status', ['queued', ...self::REACHED])
            ->where(fn ($q) => $q->whereIn('to_address', array_values(array_filter([$person->email, $person->phone])))
                ->when($person->lead_id, fn ($w, $id) => $w->orWhere('lead_id', $id))->when($person->tenant_ref, fn ($w, $id) => $w->orWhere('tenant_ref', $id)))
            ->selectRaw('max(coalesce(sent_at, scheduled_at, created_at)) AS at')->value('at');

        return $at && Carbon::parse($at)->gt(now()->subDays($days)) ? Carbon::parse($at) : null;
    }

    public static function opened(string $id): void
    {
        Rls::bypass(fn () => DB::table('platform_messages')->where('id', $id)->where('channel', 'email')->whereNull('read_at')->whereIn('status', ['sent', 'delivered'])->update(['status' => 'read', 'read_at' => now()]));
    }
}
