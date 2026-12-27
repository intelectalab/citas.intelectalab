<?php

namespace App\Support\Inbox;

use App\Models\Tenant;
use App\Models\User;
use App\Support\Notifier;
use App\Support\Person;
use App\Support\Rls;
use Illuminate\Support\Facades\DB;

class Share
{
    public static function matches(object $rule, object $conversation): bool
    {
        return match ($rule->match_field) {
            'source'   => $rule->match_value === $conversation->source,
            'category' => $rule->match_value === $conversation->category_id,
            'channel'  => $rule->match_value === $conversation->channel,
            default    => false,
        };
    }

    public static function pick(string $mode, array $ids, ?string $last, array $open = []): ?string
    {
        if (!$ids || $mode === 'none') {
            return null;
        }

        sort($ids, SORT_STRING);

        if ($mode === 'least') {
            $fewest = min(array_map(fn ($id) => (int) ($open[$id] ?? 0), $ids));
            $ids = array_values(array_filter($ids, fn ($id) => (int) ($open[$id] ?? 0) === $fewest));
        }

        foreach ($ids as $id) {
            if ($last === null || strcmp($id, $last) > 0) {
                return $id;
            }
        }

        return $ids[0];
    }

    public static function run(Tenant $tenant, string $conversationId, bool $onlyRules = false): ?string
    {
        $conversation = DB::table('whatsapp_conversations')->where('tenant_id', $tenant->id)->where('id', $conversationId)->first();

        if (!$conversation || $conversation->assigned_to || $conversation->status === 'closed') {
            return null;
        }

        $rule = DB::table('conversation_rules')->where('tenant_id', $tenant->id)->orderBy('position')->orderBy('created_at')->get()->first(fn ($r) => self::matches($r, $conversation));

        if (!$rule && $onlyRules) {
            return null;
        }

        $mode = $rule ? 'turns' : InboxSettings::share($tenant->id);

        if (!$rule && $mode === 'none') {
            return null;
        }

        $team = Visibility::team($tenant, Visibility::branchOf($conversation));

        if ($rule?->assign_to) {
            $chosen = $team->firstWhere('id', $rule->assign_to);

            if ($chosen) {
                return DB::transaction(function () use ($tenant, $conversationId, $chosen) {
                    InboxSettings::lock('inbox:' . $tenant->id);

                    return self::assign($tenant, $conversationId, $chosen, null, 'por una regla de reparto', true) ? $chosen->id : null;
                });
            }

            $mode = InboxSettings::share($tenant->id);
        }

        $team = $mode === 'none' ? collect() : $team->filter(fn (User $user) => Shifts::working($tenant, $user))->keyBy('id');

        if ($team->isEmpty()) {
            return null;
        }

        return DB::transaction(function () use ($tenant, $conversationId, $team, $mode) {
            InboxSettings::lock('inbox:' . $tenant->id);
            $ids = $team->keys()->all();
            $open = $mode === 'least'
                ? DB::table('whatsapp_conversations')->where('tenant_id', $tenant->id)->where('status', '!=', 'closed')->whereIn('assigned_to', $ids)->groupBy('assigned_to')->selectRaw('assigned_to, count(*) AS total')->pluck('total', 'assigned_to')->all()
                : [];
            $id = self::pick($mode, $ids, InboxSettings::get($tenant->id, 'inbox.last_user'), $open);

            if (!$id || !self::assign($tenant, $conversationId, $team[$id], null, $mode === 'least' ? 'por tener menos conversaciones abiertas' : 'por turnos', true)) {
                return null;
            }

            InboxSettings::put($tenant->id, ['inbox.last_user' => $id]);

            return $id;
        });
    }

    public static function assign(Tenant $tenant, string $conversationId, ?User $to, ?User $by, ?string $why = null, bool $onlyFree = false): bool
    {
        $before = DB::table('whatsapp_conversations')->where('tenant_id', $tenant->id)->where('id', $conversationId)->first();

        if (!$before || $before->assigned_to === $to?->id) {
            return false;
        }

        $changed = DB::table('whatsapp_conversations')->where('id', $conversationId)->when($onlyFree, fn ($q) => $q->whereNull('assigned_to'))
            ->update(['assigned_to' => $to?->id, 'assigned_at' => $to ? now() : null, 'updated_at' => now()]);

        if (!$changed) {
            return false;
        }

        $name = $to ? Person::name($to) : null;
        Notes::event($before, match (true) {
            !$to                    => ($by ? Person::name($by) : 'El sistema') . ' dejó la conversación sin responsable' . ($why ? " {$why}" : '') . '.',
            $by?->id === $to->id    => "{$name} quedó como responsable" . ($why ? " {$why}" : '') . '.',
            $by !== null            => Person::name($by) . " asignó la conversación a {$name}.",
            default                 => "{$name} quedó como responsable" . ($why ? " {$why}" : '') . '.',
        }, $by);

        if ($to && $to->id !== $by?->id) {
            $who = $before->contact_name ?: ($before->phone ?: ($before->email ?? 'Un contacto'));
            Notifier::send($tenant->id, $to->id, 'inbox.assigned', "Te asignaron la conversación de {$who}", 'Llegó por ' . Sources::channel($before->channel) . '. Ahora eres responsable de responder.', "/messages/whatsapp/{$conversationId}", 'whatsapp_conversation', $conversationId, "inbox-assigned:{$conversationId}:{$to->id}:" . now()->getTimestampMs());
        }

        return true;
    }

    public static function answered(object $conversation, User $user): void
    {
        DB::table('whatsapp_conversations')->where('id', $conversation->id)->update(['category_suggested' => false]);
        DB::table('whatsapp_conversations')->where('id', $conversation->id)->whereNull('first_reply_at')->whereNotNull('first_inbound_at')->update(['first_reply_at' => now()]);
        $tenant = Tenant::find($conversation->tenant_id);

        if ($tenant && $user->tenant_id === $tenant->id && $user->allows('messages.reply')) {
            self::assign($tenant, $conversation->id, $user, $user, 'al responder primero', true);
        }
    }

    public static function release(string $tenantId, string $userId): int
    {
        return Rls::asTenant($tenantId, function () use ($tenantId, $userId) {
            $tenant = Tenant::find($tenantId);
            $ids = DB::table('whatsapp_conversations')->where('tenant_id', $tenantId)->where('assigned_to', $userId)->where('status', '!=', 'closed')->pluck('id');

            foreach ($tenant ? $ids : [] as $id) {
                self::assign($tenant, $id, null, null, 'porque la cuenta de su responsable se desactivó');
                self::run($tenant, $id);
            }

            return $ids->count();
        });
    }
}
