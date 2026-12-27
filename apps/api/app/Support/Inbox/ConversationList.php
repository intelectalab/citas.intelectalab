<?php

namespace App\Support\Inbox;

use App\Models\Tenant;
use App\Models\User;
use App\Support\Person;
use App\Support\WhatsApp;
use Illuminate\Support\Facades\DB;

class ConversationList
{
    public const VIEWS = ['all', 'mine', 'unassigned', 'unanswered', 'closed'];

    private const ORDER = 'coalesce(c.last_message_at, c.created_at)';

    private static function base(Tenant $tenant, User $user): \Illuminate\Database\Query\Builder
    {
        return Visibility::scope(DB::table('whatsapp_conversations as c')->where('c.tenant_id', $tenant->id), $user);
    }

    private const UNANSWERED = "(c.last_inbound_at IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM whatsapp_messages m WHERE m.conversation_id = c.id AND m.direction = 'out' AND m.message_id IS NULL AND m.status <> 'failed'
        AND NOT (m.by_assistant AND c.status = 'needs_human')
        AND m.created_at >= coalesce((SELECT max(i.created_at) FROM whatsapp_messages i WHERE i.conversation_id = c.id AND i.direction = 'in'), c.last_inbound_at)))";

    private static function view(mixed $query, string $view, User $user): mixed
    {
        return match ($view) {
            'mine'       => $query->where('c.status', '!=', 'closed')->where('c.assigned_to', $user->id),
            'unassigned' => $query->where('c.status', '!=', 'closed')->whereNull('c.assigned_to'),
            'unanswered' => $query->where('c.status', '!=', 'closed')->whereRaw(self::UNANSWERED),
            'closed'     => $query->where('c.status', 'closed'),
            default      => $query->where('c.status', '!=', 'closed'),
        };
    }

    public static function counts(Tenant $tenant, User $user): array
    {
        $row = self::base($tenant, $user)->selectRaw("
            count(*) FILTER (WHERE c.status <> 'closed') AS \"all\",
            count(*) FILTER (WHERE c.status <> 'closed' AND c.assigned_to = ?) AS mine,
            count(*) FILTER (WHERE c.status <> 'closed' AND c.assigned_to IS NULL) AS unassigned,
            count(*) FILTER (WHERE c.status <> 'closed' AND " . self::UNANSWERED . ") AS unanswered,
            count(*) FILTER (WHERE c.status = 'closed') AS closed", [$user->id])->first();

        return array_map('intval', (array) $row);
    }

    private static function cursor(?string $value): ?array
    {
        $parts = explode('|', (string) base64_decode((string) $value, true));

        return count($parts) === 2 && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d(\.\d+)?[+-]\d\d(:?\d\d)?$/', $parts[0]) && \Illuminate\Support\Str::isUuid($parts[1]) ? $parts : null;
    }

    public static function page(Tenant $tenant, User $user, array $filters): array
    {
        $size = (int) config('inbox.page_size');
        $query = self::view(self::base($tenant, $user), $filters['view'] ?? 'all', $user);

        foreach (['category_id', 'source', 'assigned_to', 'channel'] as $field) {
            if (filled($filters[$field] ?? null)) {
                $query->where("c.{$field}", $filters[$field]);
            }
        }

        if (filled($filters['q'] ?? null)) {
            $like = '%' . addcslashes(trim((string) $filters['q']), '%_\\') . '%';
            $query->where(fn ($q) => $q->where('c.contact_name', 'ilike', $like)->orWhere('c.phone', 'ilike', $like)->orWhere('c.email', 'ilike', $like)
                ->orWhereExists(fn ($w) => $w->selectRaw('1')->from('customers as k')->whereColumn('k.id', 'c.customer_id')->whereRaw("(k.first_name || ' ' || coalesce(k.last_name, '')) ILIKE ?", [$like])));
        }

        if ($cursor = self::cursor($filters['cursor'] ?? null)) {
            $query->whereRaw('(' . self::ORDER . ', c.id) < (?::timestamptz, ?::uuid)', $cursor);
        }

        $rows = $query->orderByRaw(self::ORDER . ' DESC')->orderByDesc('c.id')->limit($size + 1)->selectRaw('c.*, ' . self::ORDER . '::text AS order_key')->get();
        $more = $rows->count() > $size;
        $rows = $rows->take($size);
        $end = $rows->last();
        $customers = DB::table('customers')->where('tenant_id', $tenant->id)->whereIn('id', $rows->pluck('customer_id')->filter()->unique()->all())->get(['id', 'first_name', 'last_name'])->keyBy('id');
        $last = DB::table('whatsapp_messages')->whereIn('id', function ($q) use ($rows) {
            $q->selectRaw('distinct on (conversation_id) id')->from('whatsapp_messages')->whereIn('conversation_id', $rows->pluck('id')->all())->orderBy('conversation_id')->orderByDesc('created_at')->orderByRaw("case when direction = 'in' then 1 else 0 end")->orderByDesc('id');
        })->get()->keyBy('conversation_id');
        $extras = self::extras($tenant, $rows);

        return [
            'conversations' => $rows->map(fn ($c) => $extras($c) + WhatsApp::presentConversation($c, $customers[$c->customer_id] ?? null, $last[$c->id] ?? null))->values(),
            'counts'        => self::counts($tenant, $user),
            'next_cursor'   => $more ? base64_encode($end->order_key . '|' . $end->id) : null,
        ];
    }

    public static function extras(Tenant $tenant, \Illuminate\Support\Collection $rows): \Closure
    {
        $people = DB::table('users')->where('tenant_id', $tenant->id)->whereIn('id', $rows->pluck('assigned_to')->filter()->unique()->all())->get(['id', 'first_name', 'last_name'])->keyBy('id');
        $categories = DB::table('conversation_categories')->where('tenant_id', $tenant->id)->whereIn('id', $rows->pluck('category_id')->filter()->unique()->all())->get()->keyBy('id');

        return fn (object $c) => [
            'category' => isset($categories[$c->category_id]) ? Categories::present($categories[$c->category_id]) : null,
            'assignee' => isset($people[$c->assigned_to]) ? ['id' => $c->assigned_to, 'name' => Person::name($people[$c->assigned_to])] : null,
        ];
    }
}
