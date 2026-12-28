<?php

namespace App\Support\PlatformInbox;

use App\Models\User;
use App\Support\Inbox\InboxSettings;
use App\Support\Inbox\Share as Rules;
use App\Support\LeadCrm;
use App\Support\Notifier;
use App\Support\Person;
use Illuminate\Support\Facades\DB;

class Share
{
    public static function run(string $conversationId): ?string
    {
        return DB::transaction(function () use ($conversationId) {
            InboxSettings::lock(Settings::LOCK);
            $row = Conversations::row($conversationId);

            if (!$row || $row->assigned_to || $row->status === 'closed') {
                return null;
            }

            $settings = Settings::all();
            $team = LeadCrm::team()->keyBy('id');
            $facts = (object) ['source' => $row->source, 'category_id' => $row->category, 'channel' => $row->channel];
            $rule = collect($settings['rules'])->first(fn ($rule) => Rules::matches((object) $rule, $facts));

            if ($rule && $rule['assign_to'] && $team->has($rule['assign_to'])) {
                return self::assign($row, $team[$rule['assign_to']], null, 'por una regla de reparto', true) ? $rule['assign_to'] : null;
            }

            $mode = $rule && !$rule['assign_to'] ? 'turns' : $settings['share'];

            if ($mode === 'none' || $team->isEmpty()) {
                return null;
            }

            $ids = $team->keys()->all();
            $open = $mode === 'least'
                ? DB::table('platform_conversations')->where('status', '!=', 'closed')->whereIn('assigned_to', $ids)->groupBy('assigned_to')->selectRaw('assigned_to, count(*) AS total')->pluck('total', 'assigned_to')->all()
                : [];
            $id = Rules::pick($mode, $ids, $settings['last_user'], $open);

            if (!$id || !self::assign($row, $team[$id], null, $mode === 'least' ? 'por tener menos conversaciones abiertas' : 'por turnos', true)) {
                return null;
            }

            Settings::put(['last_user' => $id]);

            return $id;
        });
    }

    public static function assign(object $row, ?User $to, ?User $by, ?string $why = null, bool $onlyFree = false): bool
    {
        $current = Conversations::row($row->id);

        if (!$current || $current->assigned_to === $to?->id) {
            return false;
        }

        $changed = DB::table('platform_conversations')->where('id', $row->id)->when($onlyFree, fn ($q) => $q->whereNull('assigned_to'))
            ->update(['assigned_to' => $to?->id, 'assigned_at' => $to ? now() : null, 'updated_at' => now()]);

        if (!$changed) {
            return false;
        }

        $name = $to ? Person::name($to) : null;
        $why = $why ? " {$why}" : '';
        Notes::event($row->id, match (true) {
            !$to                                 => ($by ? Person::name($by) : 'El sistema') . " dejó la conversación sin responsable{$why}.",
            $by !== null && $by->id !== $to->id  => Person::name($by) . " asignó la conversación a {$name}.",
            default                              => "{$name} quedó como responsable{$why}.",
        }, $by);

        if ($to && $to->id !== $by?->id) {
            Notifier::platform($to->id, 'inbox.assigned', 'Te asignaron la conversación de ' . Conversations::name($current), 'Llegó por ' . Conversations::channel($current->channel) . '. Ahora eres responsable de responder.', "/admin/inbox/{$row->id}", 'platform_conversation', $row->id, "platform-inbox:{$row->id}:{$to->id}:" . now()->getTimestampMs());
        }

        return true;
    }

    public static function answered(object $row, User $user): void
    {
        DB::table('platform_conversations')->where('id', $row->id)->update([
            'category_suggested' => false, 'unread' => 0, 'handoff_reason' => null, 'updated_at' => now(),
            'status' => DB::raw("CASE WHEN status = 'needs_human' THEN 'open' ELSE status END"),
            'first_reply_at' => DB::raw('CASE WHEN first_inbound_at IS NOT NULL THEN coalesce(first_reply_at, now()) END'),
        ]);
        self::assign($row, $user, $user, 'al responder primero', true);
    }

    public static function release(string $userId): int
    {
        $rows = DB::table('platform_conversations')->where('assigned_to', $userId)->where('status', '!=', 'closed')->get();

        foreach ($rows as $row) {
            self::assign($row, null, null, 'porque la cuenta de su responsable se desactivó');
            self::run($row->id);
        }

        return $rows->count();
    }
}
