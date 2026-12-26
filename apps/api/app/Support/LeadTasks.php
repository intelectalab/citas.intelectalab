<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class LeadTasks
{
    public const PAGE = 50;

    public const SET_DEMO = 'Fijar fecha de la demostración';

    public const DO_DEMO = 'Hacer la demostración';

    public const CONFIRM_DEMO = 'Confirmar demo: ';

    public const COME_BACK = 'Volver a escribirle';

    public const ASK_PROPOSAL = 'Preguntar por la propuesta';

    public static function create(string $leadId, string $title, Carbon $due, ?string $ownerId = null, ?object $user = null, bool $log = true): string
    {
        $id = (string) Str::uuid();
        DB::table('web_lead_tasks')->insert([
            'id'         => $id,
            'lead_id'    => $leadId,
            'title'      => mb_substr($title, 0, 80),
            'due_at'     => $due->copy()->utc()->toIso8601String(),
            'owner_id'   => $ownerId,
            'created_by' => $user?->id,
            'created_at' => now()->toIso8601String(),
            'updated_at' => now()->toIso8601String(),
        ]);

        if ($log) {
            WebLeads::event($leadId, 'task', null, null, 'Tarea para el ' . self::when($due) . ": {$title}", $user, ['task_id' => $id]);
        }

        return $id;
    }

    public static function when(Carbon $due): string
    {
        return $due->copy()->setTimezone(LeadCrm::ZONE)->locale('es')->isoFormat('dddd D [de] MMMM, h:mm a');
    }

    public static function dayAt(int $days, string $time = '10:00'): Carbon
    {
        return Carbon::now(LeadCrm::ZONE)->addDays($days)->setTimeFromTimeString($time);
    }

    public static function soon(): Carbon
    {
        $now = Carbon::now(LeadCrm::ZONE);
        $close = $now->copy()->setTimeFromTimeString((string) LeadCrm::settings()['attention']['to']);

        return $now->lt($close) ? $close : self::dayAt(1);
    }

    public static function closeSystem(string $leadId, array $titles, ?object $user = null): void
    {
        DB::table('web_lead_tasks')->where('lead_id', $leadId)->whereNull('created_by')->whereNull('done_at')
            ->where(function (Builder $q) use ($titles) {
                foreach ($titles as $title) {
                    $q->orWhere('title', 'like', "{$title}%");
                }
            })->update(['done_at' => now()->toIso8601String(), 'done_by' => $user?->id, 'updated_at' => now()->toIso8601String()]);
    }

    public static function closeAll(string $leadId, ?object $user = null): void
    {
        DB::table('web_lead_tasks')->where('lead_id', $leadId)->whereNull('done_at')->update(['done_at' => now()->toIso8601String(), 'done_by' => $user?->id, 'updated_at' => now()->toIso8601String()]);
    }

    private static function base(array $filters): Builder
    {
        $lead = array_diff_key($filters, ['owner_id' => 1, 'due' => 1, 'stage' => 1]);
        $owner = $filters['owner_id'] ?? null;

        return LeadCrm::filter(DB::table('web_lead_tasks as k')->join('web_leads as l', 'l.id', '=', 'k.lead_id'), $lead)
            ->when($owner === 'none', fn (Builder $q) => $q->whereNull('k.owner_id'))
            ->when($owner && $owner !== 'none', fn (Builder $q) => $q->where('k.owner_id', $owner));
    }

    private static function due(Builder $query, ?string $due): Builder
    {
        $day = LeadCrm::day();

        return match ($due) {
            'overdue' => $query->whereNull('k.done_at')->where('k.due_at', '<', $day['start']),
            'today'   => $query->whereNull('k.done_at')->whereBetween('k.due_at', [$day['start'], $day['end']]),
            'next'    => $query->whereNull('k.done_at')->where('k.due_at', '>', $day['end']),
            'week'    => $query->whereNull('k.done_at')->where('k.due_at', '>', $day['end'])->where('k.due_at', '<=', Carbon::now(LeadCrm::ZONE)->addDays(7)->endOfDay()->utc()->toIso8601String()),
            'done'    => $query->whereNotNull('k.done_at'),
            default   => $query->whereNull('k.done_at'),
        };
    }

    public static function counts(array $filters): array
    {
        return collect(['overdue', 'today', 'next'])->mapWithKeys(fn ($due) => [$due => self::due(self::base($filters), $due)->count()])->all();
    }

    private static function select(Builder $query): Builder
    {
        return $query->leftJoin('users as u', 'u.id', '=', 'k.owner_id')
            ->select(['k.*', 'l.name as lead_name', 'l.business as lead_business', 'l.business_type as lead_type', 'l.stage as lead_stage', 'u.first_name', 'u.last_name']);
    }

    public static function list(array $filters): array
    {
        $done = ($filters['due'] ?? null) === 'done';
        $column = $done ? 'k.done_at' : 'k.due_at';
        $query = self::select(self::due(self::base($filters), $filters['due'] ?? null));

        if ($after = LeadCrm::cursor($filters['cursor'] ?? null, 2)) {
            $query->whereRaw("({$column}, k.id) " . ($done ? '<' : '>') . ' (?::timestamptz, ?::uuid)', $after);
        }

        $rows = $query->orderBy($column, $done ? 'desc' : 'asc')->orderBy('k.id', $done ? 'desc' : 'asc')->limit(self::PAGE + 1)->get();
        $page = $rows->take(self::PAGE);
        $last = $page->last();

        return [
            'items'       => $page->map(fn ($task) => self::present($task))->values()->all(),
            'next_cursor' => $rows->count() > self::PAGE ? base64_encode((string) json_encode([$done ? $last->done_at : $last->due_at, $last->id])) : null,
            'counts'      => self::counts($filters),
        ];
    }

    public static function forLead(string $leadId): array
    {
        return self::select(DB::table('web_lead_tasks as k')->join('web_leads as l', 'l.id', '=', 'k.lead_id'))->where('k.lead_id', $leadId)
            ->orderByRaw('k.done_at is not null, case when k.done_at is null then k.due_at end, k.done_at desc')->limit(100)->get()->map(fn ($task) => self::present($task))->all();
    }

    public static function find(string $id): ?object
    {
        return self::select(DB::table('web_lead_tasks as k')->join('web_leads as l', 'l.id', '=', 'k.lead_id'))->where('k.id', $id)->first();
    }

    public static function present(object $task): array
    {
        return [
            'id'            => $task->id,
            'lead_id'       => $task->lead_id,
            'lead_name'     => $task->lead_name,
            'lead_business' => $task->lead_business,
            'lead_type'     => $task->lead_type,
            'title'         => $task->title,
            'due_at'        => LeadCrm::iso($task->due_at),
            'owner_id'      => $task->owner_id,
            'owner_name'    => $task->owner_id ? (Person::name($task) ?: null) : null,
            'done_at'       => LeadCrm::iso($task->done_at),
            'created_by'    => $task->created_by,
        ];
    }

    public static function remind(): int
    {
        return Rls::bypass(function () {
            $team = LeadCrm::team();
            $admins = LeadCrm::admins()->pluck('id')->all();
            $today = LeadCrm::day();
            $tasks = DB::table('web_lead_tasks as k')->join('web_leads as l', 'l.id', '=', 'k.lead_id')->whereNull('k.done_at')->where('k.due_at', '<=', $today['end'])
                ->orderBy('k.due_at')->get(['k.id', 'k.title', 'k.due_at', 'k.owner_id', 'l.name', 'l.business']);
            $active = $team->pluck('id')->all();
            $sent = 0;

            foreach ($team as $user) {
                $own = $tasks->filter(fn ($task) => $task->owner_id === $user->id || (!in_array($task->owner_id, $active, true) && in_array($user->id, $admins, true)));

                if ($own->isEmpty()) {
                    continue;
                }

                $late = $own->filter(fn ($task) => Carbon::parse($task->due_at)->lt(Carbon::parse($today['start'])))->count();
                $now = $own->count() - $late;
                $title = collect([$late ? $late . ($late === 1 ? ' tarea vencida' : ' tareas vencidas') : null, $now ? $now . ($now === 1 ? ' tarea para hoy' : ' tareas para hoy') : null])->filter()->implode(' y ');
                $body = $own->take(5)->map(fn ($task) => "{$task->title} ({$task->name}" . ($task->business ? ", {$task->business}" : '') . ')')->implode('. ') . ($own->count() > 5 ? '. Y ' . ($own->count() - 5) . ' más.' : '.');
                $sent += Notifier::platform($user->id, 'lead.tasks', "Interesados: {$title}", $body, '/admin/funnel?vista=tareas', 'web_lead', null, 'lead.tasks:' . Carbon::now(LeadCrm::ZONE)->toDateString()) ? 1 : 0;
            }

            return $sent;
        });
    }
}
