<?php

namespace App\Support\PlatformInbox;

use App\Models\User;
use App\Support\Inbox\Sources;
use App\Support\Person;
use App\Support\PlatformRules;
use App\Support\Rls;
use App\Support\WebLeads;
use App\Support\WhatsApp;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Conversations
{
    public const VIEWS = ['all', 'mine', 'unassigned', 'unanswered', 'closed'];

    public const STATUSES = ['open' => 'Abierta', 'needs_human' => 'Pide una persona', 'closed' => 'Cerrada'];

    public const MESSAGE_STATUSES = [
        'received' => 'Recibido', 'queued' => 'En cola', 'sent' => 'Enviado', 'simulated' => 'Simulado', 'delivered' => 'Entregado',
        'read' => 'Leído', 'failed' => 'Falló', 'not_sent' => 'No se envió',
    ];

    public const THREAD = 300;

    private const ORDER = 'coalesce(c.last_message_at, c.created_at)';

    private const UNANSWERED = "(c.last_inbound_at IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM platform_messages m WHERE m.conversation_id = c.id AND m.direction = 'out' AND m.campaign_id IS NULL AND m.automation_id IS NULL
        AND m.status NOT IN ('failed', 'not_sent') AND NOT (m.by_assistant AND c.status = 'needs_human')
        AND m.created_at >= coalesce((SELECT max(i.created_at) FROM platform_messages i WHERE i.conversation_id = c.id AND i.direction = 'in'), c.last_inbound_at)))";

    public static function stamp(?Carbon $at = null): string
    {
        return ($at ?? now())->format('Y-m-d H:i:s.uP');
    }

    public static function row(string $id): ?object
    {
        return Str::isUuid($id) ? DB::table('platform_conversations')->where('id', $id)->first() : null;
    }

    public static function find(string $id): object
    {
        $row = self::row($id);
        abort_unless($row !== null, 404, 'Esa conversación ya no existe.');

        return $row;
    }

    public static function open(string $channel, string $externalId, array $values = []): object
    {
        DB::table('platform_conversations')->insertOrIgnore([
            'id' => (string) Str::orderedUuid(), 'channel' => $channel, 'external_id' => $externalId, 'created_at' => self::stamp(), 'updated_at' => now(),
            'phone' => $channel === 'whatsapp' ? $externalId : ($values['phone'] ?? null),
        ] + array_intersect_key($values, array_flip(['contact_name', 'email'])));
        $row = DB::table('platform_conversations')->where('channel', $channel)->where('external_id', $externalId)->first();

        if (blank($row->contact_name) && filled($values['contact_name'] ?? null)) {
            DB::table('platform_conversations')->where('id', $row->id)->update(['contact_name' => mb_substr($values['contact_name'], 0, 190)]);
            $row->contact_name = mb_substr($values['contact_name'], 0, 190);
        }

        return $row;
    }

    public static function record(object $conversation, array $values): object
    {
        $id = (string) Str::orderedUuid();
        DB::table('platform_messages')->insert($values + [
            'id' => $id, 'conversation_id' => $conversation->id, 'channel' => $conversation->channel, 'lead_id' => $conversation->lead_id,
            'tenant_ref' => $conversation->tenant_ref, 'created_at' => self::stamp(),
        ]);
        DB::table('platform_conversations')->where('id', $conversation->id)->update(['last_message_at' => self::stamp(), 'updated_at' => now()]);

        return DB::table('platform_messages')->where('id', $values['id'] ?? $id)->first();
    }

    private static function view(Builder $query, string $view, string $userId): Builder
    {
        return match ($view) {
            'mine'       => $query->where('c.status', '!=', 'closed')->where('c.assigned_to', $userId),
            'unassigned' => $query->where('c.status', '!=', 'closed')->whereNull('c.assigned_to'),
            'unanswered' => $query->where('c.status', '!=', 'closed')->whereRaw(self::UNANSWERED),
            'closed'     => $query->where('c.status', 'closed'),
            default      => $query->where('c.status', '!=', 'closed'),
        };
    }

    public static function counts(string $userId): array
    {
        $row = DB::table('platform_conversations as c')->selectRaw("
            count(*) FILTER (WHERE c.status <> 'closed') AS \"all\",
            count(*) FILTER (WHERE c.status <> 'closed' AND c.assigned_to = ?) AS mine,
            count(*) FILTER (WHERE c.status <> 'closed' AND c.assigned_to IS NULL) AS unassigned,
            count(*) FILTER (WHERE c.status <> 'closed' AND " . self::UNANSWERED . ") AS unanswered,
            count(*) FILTER (WHERE c.status = 'closed') AS closed", [$userId])->first();

        return array_map('intval', (array) $row);
    }

    public static function waiting(int $limit = 5): array
    {
        $query = DB::table('platform_conversations as c')->where('c.status', '!=', 'closed')->whereRaw(self::UNANSWERED);
        $rows = (clone $query)->orderBy('c.last_inbound_at')->limit($limit)->get();

        return [
            'total' => $query->count(),
            'items' => $rows->map(fn ($row) => [
                'id' => $row->id, 'name' => self::name($row), 'channel' => $row->channel, 'channel_label' => self::channel($row->channel),
                'assigned_to' => $row->assigned_to, 'waiting_since' => self::iso($row->last_inbound_at),
            ])->all(),
        ];
    }

    private static function cursor(?string $value): ?array
    {
        $parts = explode('|', (string) base64_decode((string) $value, true));

        return count($parts) === 2 && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d(\.\d+)?[+-]\d\d(:?\d\d)?$/', $parts[0]) && Str::isUuid($parts[1]) ? $parts : null;
    }

    public static function page(string $userId, array $filters): array
    {
        $size = (int) config('inbox.page_size');
        $query = self::view(DB::table('platform_conversations as c'), $filters['view'] ?? 'all', $userId);

        foreach (['category', 'source', 'assigned_to', 'channel'] as $field) {
            if (filled($filters[$field] ?? null)) {
                $query->where("c.{$field}", $filters[$field]);
            }
        }

        if (filled($filters['q'] ?? null)) {
            $like = '%' . addcslashes(trim((string) $filters['q']), '%_\\') . '%';
            $query->where(fn ($q) => $q->where('c.contact_name', 'ilike', $like)->orWhere('c.phone', 'ilike', $like)->orWhere('c.email', 'ilike', $like)
                ->orWhereExists(fn ($w) => $w->selectRaw('1')->from('web_leads as l')->whereColumn('l.id', 'c.lead_id')->where(fn ($s) => $s->where('l.name', 'ilike', $like)->orWhere('l.business', 'ilike', $like)))
                ->orWhereExists(fn ($w) => $w->selectRaw('1')->from('tenants as t')->whereColumn('t.id', 'c.tenant_ref')->where('t.name', 'ilike', $like)));
        }

        if ($cursor = self::cursor($filters['cursor'] ?? null)) {
            $query->whereRaw('(' . self::ORDER . ', c.id) < (?::timestamptz, ?::uuid)', $cursor);
        }

        $rows = $query->orderByRaw(self::ORDER . ' DESC')->orderByDesc('c.id')->limit($size + 1)->selectRaw('c.*, ' . self::ORDER . '::text AS order_key')->get();
        $more = $rows->count() > $size;
        $rows = $rows->take($size);
        $end = $rows->last();
        $last = DB::table('platform_messages')->whereIn('id', fn ($q) => $q->selectRaw('distinct on (conversation_id) id')->from('platform_messages')
            ->whereIn('conversation_id', $rows->pluck('id')->all())->orderBy('conversation_id')->orderByDesc('created_at')->orderByDesc('id'))->get()->keyBy('conversation_id');
        $present = self::presenter($rows);

        return [
            'conversations' => $rows->map(fn ($row) => $present($row, $last[$row->id] ?? null))->values()->all(),
            'counts'        => self::counts($userId),
            'next_cursor'   => $more ? base64_encode($end->order_key . '|' . $end->id) : null,
        ];
    }

    public static function name(object $row): string
    {
        return $row->contact_name ?: ($row->phone ?: ($row->email ?: 'Sin nombre'));
    }

    public static function channel(string $channel): string
    {
        return Settings::CHANNELS[$channel] ?? $channel;
    }

    public static function iso(mixed $value): ?string
    {
        return $value ? Carbon::parse($value)->toIso8601String() : null;
    }

    public static function windowOpen(object $row): bool
    {
        return $row->channel === 'web' || WhatsApp::windowOpen($row);
    }

    private static function presenter(Collection $rows): \Closure
    {
        $people = User::whereIn('id', $rows->pluck('assigned_to')->filter()->unique()->all())->get(['id', 'first_name', 'last_name'])->keyBy('id');
        $leads = DB::table('web_leads')->whereIn('id', $rows->pluck('lead_id')->filter()->unique()->all())->get(['id', 'name', 'business', 'stage', 'tenant_id'])->keyBy('id');
        $tenants = DB::table('tenants')->whereIn('id', $rows->pluck('tenant_ref')->merge($leads->pluck('tenant_id'))->filter()->unique()->all())->get(['id', 'name'])->keyBy('id');
        $categories = collect(Settings::all()['categories'])->keyBy('id');

        return function (object $row, ?object $last = null) use ($people, $leads, $tenants, $categories) {
            $lead = $leads[$row->lead_id] ?? null;
            $tenant = $tenants[$row->tenant_ref ?? $lead?->tenant_id] ?? null;
            $category = $categories[$row->category] ?? null;
            $person = $people[$row->assigned_to] ?? null;

            return [
                'id'                 => $row->id,
                'channel'            => $row->channel,
                'channel_label'      => self::channel($row->channel),
                'contact_name'       => $row->contact_name,
                'phone'              => (string) $row->phone,
                'email'              => $row->email,
                'status'             => $row->status,
                'status_label'       => self::STATUSES[$row->status],
                'handoff_reason'     => $row->handoff_reason,
                'unread'             => (int) $row->unread,
                'window_open'        => self::windowOpen($row),
                'window_ends_at'     => $row->channel !== 'web' && $row->last_inbound_at ? Carbon::parse($row->last_inbound_at)->addHours(WhatsApp::WINDOW_HOURS)->toIso8601String() : null,
                'last_inbound_at'    => self::iso($row->last_inbound_at),
                'last_message_at'    => self::iso($row->last_message_at ?? $row->created_at),
                'source'             => $row->source,
                'source_label'       => Sources::label($row->source),
                'source_detail'      => Sources::detail($row),
                'category_suggested' => (bool) $row->category_suggested,
                'category'           => $category ? ['id' => $category['id'], 'name' => $category['name'], 'color' => $category['color'], 'is_complaint' => (bool) $category['is_complaint']] : null,
                'assignee'           => $person ? ['id' => $person->id, 'name' => Person::name($person)] : null,
                'ai_enabled'         => (bool) $row->ai_enabled,
                'lead'               => $lead ? ['id' => $lead->id, 'name' => $lead->name, 'business' => $lead->business, 'stage_label' => WebLeads::STAGES[$lead->stage] ?? $lead->stage] : null,
                'tenant'             => $tenant ? ['id' => $tenant->id, 'name' => $tenant->name] : null,
                'last'               => $last ? ['body' => mb_substr((string) $last->body, 0, 140), 'direction' => $last->direction, 'status' => $last->status] : null,
            ];
        };
    }

    public static function message(object $row, ?string $by = null): array
    {
        return [
            'id'           => $row->id,
            'direction'    => $row->direction,
            'body'         => $row->body,
            'template'     => $row->template,
            'status'       => $row->status,
            'status_label' => self::MESSAGE_STATUSES[$row->status] ?? $row->status,
            'by'           => $row->by_assistant ? 'Asistente' : ($by ?? ($row->campaign_id ? 'Campaña' : ($row->automation_id ? 'Automatización' : null))),
            'by_assistant' => (bool) $row->by_assistant,
            'error'        => $row->error,
            'at'           => self::iso($row->sent_at ?? $row->created_at),
        ];
    }

    public static function thread(object $row): array
    {
        $messages = DB::table('platform_messages as m')->leftJoin('users as u', 'u.id', '=', 'm.sent_by')->where('m.conversation_id', $row->id)
            ->orderByDesc('m.created_at')->orderByDesc('m.id')->limit(self::THREAD)->get(['m.*', 'u.first_name', 'u.last_name'])->reverse();

        return [
            'conversation' => self::presenter(collect([$row]))($row, $messages->last()) + ['contact' => Contacts::panel($row)],
            'messages'     => $messages->map(fn ($m) => self::message($m, $m->first_name ? Person::name($m) : null))->values()->all(),
            'notes'        => Notes::of($row->id),
        ];
    }

    public static function prune(): int
    {
        $months = (int) PlatformRules::get('chat_months');

        if ($months === 0) {
            return 0;
        }

        return Rls::bypass(function () use ($months) {
            $limit = now()->subMonthsNoOverflow($months)->toIso8601String();
            $deleted = 0;

            do {
                $count = DB::transaction(function () use ($limit) {
                    $ids = DB::table('platform_conversations')->whereRaw('coalesce(last_message_at, created_at) < ?', [$limit])->orderBy('id')->limit(200)->lockForUpdate()->pluck('id');
                    DB::table('platform_messages')->whereIn('conversation_id', $ids)->where(fn ($q) => $q->whereNotNull('campaign_id')->orWhereNotNull('automation_id'))
                        ->update(['conversation_id' => null, 'body' => 'Mensaje borrado', 'subject' => null, 'template_data' => null, 'to_address' => null]);

                    return DB::table('platform_conversations')->whereIn('id', $ids)->delete();
                });
                $deleted += $count;
            } while ($count === 200);

            return $deleted;
        });
    }
}
