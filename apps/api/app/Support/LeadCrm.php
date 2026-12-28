<?php

namespace App\Support;

use App\Models\PlatformSetting;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class LeadCrm
{
    public const ZONE = 'America/Lima';

    public const OPEN = ['new', 'contacted', 'demo', 'trial'];

    public const COLUMN_SIZE = 50;

    public const RESULT_DAYS = 90;

    public const INTEREST = ['hot' => 'Caliente', 'warm' => 'Tibio', 'cold' => 'Frío'];

    public const CHANNELS = [
        'demo'      => 'Página de demostración',
        'blog'      => 'Blog',
        'whatsapp'  => 'WhatsApp',
        'instagram' => 'Instagram',
        'facebook'  => 'Facebook',
        'google'    => 'Google',
        'tiktok'    => 'TikTok',
        'youtube'   => 'YouTube',
        'linkedin'  => 'LinkedIn',
        'referido'  => 'Referidos',
        'evento'    => 'Feria o evento',
    ];

    public const CHANNEL_SQL = <<<'SQL'
        case
            when l.source in ('demo', 'whatsapp') then l.source
            when coalesce(l.utm->>'post', '') <> '' then 'blog'
            when coalesce(l.utm->>'source', '') <> '' then
                case lower(l.utm->>'source') when 'ig' then 'instagram' when 'fb' then 'facebook' when 'wa' then 'whatsapp' else lower(l.utm->>'source') end
            when l.heard_from is not null and l.heard_from <> 'otro' then l.heard_from
            else l.source
        end
        SQL;

    public const DEFAULTS = [
        'points'             => ['demo' => 30, 'trial' => 35, 'responded' => 15, 'team' => 20, 'plan' => 15, 'idle' => -20],
        'team_min'           => 3,
        'plan_min'           => null,
        'idle_days'          => 7,
        'hot_from'           => 60,
        'warm_from'          => 35,
        'lost_reasons'       => ['Dejó de responder', 'Precio', 'Eligió otro sistema', 'Le faltó una función', 'No es el momento', 'Otro'],
        'lost_reminder_days' => 60,
        'proposal_days'      => 15,
        'proposal_task_days' => 2,
        'attention'          => [
            ['day' => 1, 'from' => '09:00', 'to' => '18:00'],
            ['day' => 2, 'from' => '09:00', 'to' => '18:00'],
            ['day' => 3, 'from' => '09:00', 'to' => '18:00'],
            ['day' => 4, 'from' => '09:00', 'to' => '18:00'],
            ['day' => 5, 'from' => '09:00', 'to' => '18:00'],
            ['day' => 6, 'from' => '09:00', 'to' => '13:00'],
        ],
        'demo_wait_hours'    => 2,
        'templates'          => [
            ['name' => 'Primer saludo', 'body' => 'Hola, {nombre}. Te escribo de {producto} porque pediste información para {negocio}. ¿Cuántas personas atienden hoy?'],
            ['name' => 'Coordinar la demostración', 'body' => 'Hola, {nombre}. ¿Qué día y a qué hora te acomoda ver {producto} con los servicios de {negocio}?'],
            ['name' => 'Después de la propuesta', 'body' => 'Hola, {nombre}. ¿Pudiste ver la propuesta para {negocio}? Si algo no quedó claro, te ayudo.'],
        ],
    ];

    public static function settings(): array
    {
        $stored = PlatformSetting::value('crm.settings');
        $stored = is_array($stored) ? array_intersect_key($stored, self::DEFAULTS) : [];
        $settings = array_merge(self::DEFAULTS, $stored);
        $settings['points'] = array_merge(self::DEFAULTS['points'], array_intersect_key((array) $settings['points'], self::DEFAULTS['points']));
        $settings['attention'] = self::attention($settings['attention']);

        return $settings;
    }

    public static function attention(mixed $stored): array
    {
        if (!is_array($stored)) {
            return self::DEFAULTS['attention'];
        }

        if (!array_is_list($stored)) {
            $stored = array_map(fn ($day) => ['day' => $day, 'from' => $stored['from'] ?? '09:00', 'to' => $stored['to'] ?? '18:00'], $stored['days'] ?? [1, 2, 3, 4, 5, 6]);
        }

        return collect($stored)->map(fn ($row) => ['day' => (int) $row['day'], 'from' => (string) $row['from'], 'to' => (string) $row['to']])->unique('day')->sortBy('day')->values()->all();
    }

    public static function hoursOn(Carbon $day, ?array $settings = null): ?array
    {
        if (array_key_exists($day->format('m-d'), Holidays::national($day->year))) {
            return null;
        }

        $row = collect(($settings ?? self::settings())['attention'])->firstWhere('day', $day->dayOfWeekIso);

        return $row ? [$day->copy()->setTimeFromTimeString($row['from']), $day->copy()->setTimeFromTimeString($row['to'])] : null;
    }

    public static function channelLabel(?string $channel): string
    {
        return self::CHANNELS[$channel] ?? WebLeads::SOURCES[$channel] ?? ($channel ? mb_convert_case(str_replace('-', ' ', $channel), MB_CASE_TITLE) : 'Sin canal');
    }

    public static function team(): Collection
    {
        return User::query()->whereNull('tenant_id')->where('status', 'active')->with('roles')->orderBy('first_name')->orderBy('last_name')->get();
    }

    public static function admins(): Collection
    {
        return self::team()->reject(fn (User $user) => $user->roles->contains('slug', 'saas_support'))->values();
    }

    public static function teamOptions(): array
    {
        return self::team()->map(fn (User $user) => [
            'value' => $user->id,
            'label' => Person::name($user) ?: (string) $user->email,
            'admin' => !$user->roles->contains('slug', 'saas_support'),
            'phone' => WhatsApp::phone($user->phone) !== '',
        ])->values()->all();
    }

    public static function planOptions(): array
    {
        return DB::table('saas_plans')->where('status', 'active')->where('is_public_catalog', true)->orderBy('presentation_order')
            ->get(['id', 'name', 'price_monthly', 'price_yearly', 'currency'])
            ->map(fn ($plan) => [
                'value'         => $plan->id,
                'label'         => $plan->name,
                'price_monthly' => (float) $plan->price_monthly,
                'price_yearly'  => (float) $plan->price_yearly,
                'symbol'        => Currency::present($plan->currency)['symbol'],
            ])->all();
    }

    public static function options(): array
    {
        $pairs = fn (array $list) => collect($list)->map(fn ($label, $value) => ['value' => (string) $value, 'label' => $label])->values()->all();

        return [
            'stages'         => $pairs(WebLeads::STAGES),
            'sources'        => $pairs(WebLeads::SOURCES),
            'heard_from'     => $pairs(WebLeads::HEARD_FROM),
            'business_types' => DB::table('business_types')->where('status', 'active')->orderBy('sort_order')->get(['slug', 'name'])->map(fn ($type) => ['value' => $type->slug, 'label' => $type->name])->all(),
            'channels'       => DB::table('web_leads as l')->selectRaw(self::CHANNEL_SQL . ' as channel')->distinct()->pluck('channel')->filter()
                ->map(fn ($channel) => ['value' => $channel, 'label' => self::channelLabel($channel)])->sortBy('label')->values()->all(),
            'owners'         => self::teamOptions(),
            'plans'          => self::planOptions(),
            'lost_reasons'   => array_values(self::settings()['lost_reasons']),
        ];
    }

    private static function signals(array $settings): array
    {
        $idle = now()->subDays((int) $settings['idle_days'])->utc()->format('Y-m-d H:i:s');
        $team = (int) $settings['team_min'];
        $plan = $settings['plan_min'] === null ? null : (float) $settings['plan_min'];
        $points = $settings['points'];

        $signals = [
            'demo'      => ["(l.demo_preferred_on is not null or l.demo_at is not null or l.source = 'demo')", 'Pidió una demostración'],
            'trial'     => ["l.stage = 'trial'", 'Está en prueba'],
            'responded' => ["exists (select 1 from web_lead_events e where e.lead_id = l.id and (e.meta->>'answered' = 'true' or e.meta->>'direction' = 'in'))", 'Ya respondió'],
            'team'      => ["coalesce(l.professionals, 0) >= {$team}", "Tiene {$team} o más personas atendiendo"],
            'plan'      => [$plan === null ? 'false' : sprintf('coalesce(l.monthly_value, 0) >= %.2F', $plan), 'Le interesa un plan de ' . self::symbol() . ' ' . rtrim(rtrim(number_format((float) $plan, 2, '.', ''), '0'), '.') . ' o más'],
            'idle'      => ["(l.stage <> 'trial' and l.updated_at < '{$idle}+00')", 'Más de ' . (int) $settings['idle_days'] . ' días sin moverse'],
        ];

        return collect($signals)->map(fn (array $signal, string $key) => ['sql' => $signal[0], 'label' => $signal[1], 'points' => (int) $points[$key]])->all();
    }

    private static function scoreSql(array $signals): string
    {
        return '(' . collect($signals)->map(fn (array $signal) => "case when {$signal['sql']} then {$signal['points']} else 0 end")->implode(' + ') . ')';
    }

    public static function query(): Builder
    {
        $signals = self::signals(self::settings());
        $query = DB::table('web_leads as l')
            ->leftJoin('tenants as t', 't.id', '=', 'l.tenant_id')
            ->leftJoin('users as o', 'o.id', '=', 'l.owner_id')
            ->leftJoin('saas_plans as p', 'p.id', '=', 'l.plan_id')
            ->select(['l.*', 't.name as tenant_name', 'o.first_name as owner_first', 'o.last_name as owner_last', 'p.name as plan_name', 'p.currency as plan_currency'])
            ->selectRaw(self::CHANNEL_SQL . ' as channel')
            ->selectRaw(self::scoreSql($signals) . ' as score')
            ->selectRaw("(select count(*) from web_lead_events n where n.lead_id = l.id and n.kind = 'note') as notes")
            ->selectRaw("(select json_build_object('id', k.id, 'title', k.title, 'due_at', k.due_at, 'owner_id', k.owner_id) from web_lead_tasks k where k.lead_id = l.id and k.done_at is null order by k.due_at, k.id limit 1) as next_task");

        foreach ($signals as $key => $signal) {
            $query->selectRaw("({$signal['sql']}) as signal_{$key}");
        }

        return $query;
    }

    public static function filter(Builder $query, array $filters): Builder
    {
        $term = trim((string) ($filters['q'] ?? ''));
        $owner = $filters['owner_id'] ?? null;
        $today = self::day();

        return $query
            ->when($term !== '', function (Builder $q) use ($term) {
                $like = '%' . addcslashes($term, '\\%_') . '%';
                $digits = preg_replace('/\D+/', '', $term) ?? '';
                $q->where(fn (Builder $w) => $w->where('l.name', 'ilike', $like)->orWhere('l.business', 'ilike', $like)->orWhere('l.email', 'ilike', $like)
                    ->when(strlen($digits) >= 3, fn (Builder $d) => $d->orWhereRaw("regexp_replace(coalesce(l.phone, ''), '\\D', '', 'g') like ?", ["%{$digits}%"])));
            })
            ->when($filters['business_type'] ?? null, fn (Builder $q, $type) => $q->where('l.business_type', $type))
            ->when($filters['channel'] ?? null, fn (Builder $q, $channel) => $q->whereRaw('(' . self::CHANNEL_SQL . ') = ?', [$channel]))
            ->when($owner === 'none', fn (Builder $q) => $q->whereNull('l.owner_id'))
            ->when($owner && $owner !== 'none', fn (Builder $q) => $q->where('l.owner_id', $owner))
            ->when($filters['stage'] ?? null, fn (Builder $q, $stage) => $q->where('l.stage', $stage))
            ->when($filters['coupon'] ?? null, fn (Builder $q) => $q->whereNotNull('l.coupon')->where('l.coupon', '<>', ''))
            ->when(($filters['due'] ?? null) === 'late', fn (Builder $q) => $q->whereExists(fn ($s) => $s->from('web_lead_tasks as d')->whereColumn('d.lead_id', 'l.id')->whereNull('d.done_at')->where('d.due_at', '<', $today['start'])))
            ->when(($filters['due'] ?? null) === 'today', fn (Builder $q) => $q->whereExists(fn ($s) => $s->from('web_lead_tasks as d')->whereColumn('d.lead_id', 'l.id')->whereNull('d.done_at')->whereBetween('d.due_at', [$today['start'], $today['end']])))
            ->when(($filters['due'] ?? null) === 'none', fn (Builder $q) => $q->whereIn('l.stage', self::OPEN)->whereNotExists(fn ($s) => $s->from('web_lead_tasks as d')->whereColumn('d.lead_id', 'l.id')->whereNull('d.done_at')));
    }

    public static function day(): array
    {
        $now = Carbon::now(self::ZONE);

        return ['start' => $now->copy()->startOfDay()->utc()->toIso8601String(), 'end' => $now->copy()->endOfDay()->utc()->toIso8601String()];
    }

    private static function types(): array
    {
        return DB::table('business_types')->pluck('name', 'slug')->all();
    }

    public static function iso(mixed $value): ?string
    {
        return $value ? Carbon::parse($value)->toIso8601String() : null;
    }

    public static function present(object $lead, ?array $types = null, ?array $settings = null): array
    {
        $settings ??= self::settings();
        $open = in_array($lead->stage, self::OPEN, true);
        $score = (int) $lead->score;
        $interest = $score >= (int) $settings['hot_from'] ? 'hot' : ($score >= (int) $settings['warm_from'] ? 'warm' : 'cold');
        $task = $lead->next_task ? json_decode($lead->next_task, true) : null;
        $reasons = [];

        foreach (self::signals($settings) as $key => $signal) {
            if ($lead->{"signal_{$key}"} && $signal['points'] !== 0) {
                $reasons[] = $signal['label'];
            }
        }

        return array_merge(WebLeads::present($lead, $types ?? self::types()), [
            'notes'               => (int) $lead->notes,
            'channel'             => $lead->channel,
            'channel_label'       => self::channelLabel($lead->channel),
            'owner_id'            => $lead->owner_id,
            'owner_name'          => $lead->owner_id ? (trim("{$lead->owner_first} {$lead->owner_last}") ?: null) : null,
            'plan_id'             => $lead->plan_id,
            'plan_name'           => $lead->plan_name,
            'monthly_value'       => $lead->monthly_value !== null ? (string) $lead->monthly_value : null,
            'currency_symbol'     => $lead->plan_currency ? Currency::present($lead->plan_currency)['symbol'] : self::symbol(),
            'demo_at'             => self::iso($lead->demo_at),
            'demo_preferred_on'   => $lead->demo_preferred_on,
            'demo_preferred_slot' => $lead->demo_preferred_slot,
            'demo_preferred_text' => $lead->demo_preferred_on ? DemoRequests::describe($lead->demo_preferred_on, $lead->demo_preferred_slot) : null,
            'stage_since'         => self::iso($lead->stage_since),
            'days_in_stage'       => (int) floor(Carbon::parse($lead->stage_since)->setTimezone(self::ZONE)->startOfDay()->diffInDays(Carbon::now(self::ZONE)->startOfDay(), true)),
            'score'               => $score,
            'interest'            => $open ? $interest : null,
            'interest_label'      => $open ? self::INTEREST[$interest] : null,
            'score_reasons'       => $open ? $reasons : [],
            'next_task'           => $task ? ['id' => $task['id'], 'title' => $task['title'], 'due_at' => self::iso($task['due_at']), 'owner_id' => $task['owner_id']] : null,
            'moves'               => WebLeads::moves($lead),
        ]);
    }

    public static function symbol(): string
    {
        $currency = DB::table('saas_plans')->where('status', 'active')->orderBy('presentation_order')->value('currency');

        return Currency::present($currency)['symbol'];
    }

    public static function find(string $id): ?object
    {
        return self::query()->where('l.id', $id)->first();
    }

    public static function cursor(?string $raw, int $parts): ?array
    {
        $values = $raw ? json_decode((string) base64_decode($raw, true), true) : null;

        if (!is_array($values) || count($values) !== $parts || !Str::isUuid(end($values)) || !strtotime((string) $values[$parts - 2])) {
            return null;
        }

        return $parts === 3 ? [(int) $values[0], $values[1], $values[2]] : array_values($values);
    }

    public static function column(string $stage, array $filters, ?string $cursor = null): array
    {
        $filters['stage'] = $stage;
        $query = self::filter(self::query(), $filters);
        $score = self::scoreSql(self::signals(self::settings()));

        if ($after = self::cursor($cursor, 3)) {
            $query->whereRaw("({$score}, l.created_at, l.id) < (?::int, ?::timestamptz, ?::uuid)", $after);
        }

        $rows = $query->orderByRaw("{$score} desc, l.created_at desc, l.id desc")->limit(self::COLUMN_SIZE + 1)->get();
        $page = $rows->take(self::COLUMN_SIZE);
        $types = self::types();
        $settings = self::settings();
        $last = $page->last();
        $totals = self::filter(DB::table('web_leads as l'), $filters)->selectRaw('count(*) as total, coalesce(sum(l.monthly_value), 0) as value')->first();

        return [
            'stage'       => $stage,
            'label'       => WebLeads::STAGES[$stage],
            'count'       => (int) $totals->total,
            'value'       => number_format((float) $totals->value, 2, '.', ''),
            'items'       => $page->map(fn ($lead) => self::present($lead, $types, $settings))->values()->all(),
            'next_cursor' => $rows->count() > self::COLUMN_SIZE ? base64_encode((string) json_encode([(int) $last->score, $last->created_at, $last->id])) : null,
        ];
    }

    public const SORTS = [
        'created'  => 'l.created_at',
        'name'     => 'lower(l.name)',
        'business' => 'lower(l.business)',
        'value'    => 'l.monthly_value',
        'since'    => 'l.stage_since',
        'task'     => '(select min(k.due_at) from web_lead_tasks k where k.lead_id = l.id and k.done_at is null)',
        'score'    => null,
    ];

    public static function sorted(array $filters): Builder
    {
        $sort = array_key_exists($filters['sort'] ?? '', self::SORTS) ? $filters['sort'] : 'created';
        $dir = ($filters['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
        $by = self::SORTS[$sort] ?? self::scoreSql(self::signals(self::settings()));

        return self::filter(self::query(), $filters)->orderByRaw("{$by} {$dir} nulls last, l.id desc");
    }

    public static function page(array $filters): array
    {
        $size = min(100, max(1, (int) ($filters['per_page'] ?? 25)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $total = self::filter(DB::table('web_leads as l'), $filters)->count();
        $types = self::types();
        $settings = self::settings();

        return [
            'data'         => self::sorted($filters)->offset(($page - 1) * $size)->limit($size)->get()->map(fn ($lead) => self::present($lead, $types, $settings))->values()->all(),
            'total'        => $total,
            'current_page' => $page,
            'per_page'     => $size,
            'last_page'    => max(1, (int) ceil($total / $size)),
        ];
    }

    public static function summary(): array
    {
        $open = DB::table('web_leads as l')->whereIn('l.stage', self::OPEN)->selectRaw('count(*) as total, coalesce(sum(l.monthly_value), 0) as value')->first();
        $steps = collect(WebLeads::funnel(...self::window(null, null))['steps'])->pluck('value', 'key');

        return [
            'open'            => (int) $open->total,
            'monthly_value'   => number_format((float) $open->value, 2, '.', ''),
            'currency_symbol' => self::symbol(),
            'late_tasks'      => LeadTasks::counts([])['overdue'],
            'without_task'    => self::filter(DB::table('web_leads as l'), ['due' => 'none'])->count(),
            'paid_rate'       => $steps['leads'] > 0 ? round($steps['paid'] * 100 / $steps['leads'], 1) : null,
            'paid_days'       => self::RESULT_DAYS,
        ];
    }

    private static function window(?string $from, ?string $to): array
    {
        $end = $to ?: Carbon::now(self::ZONE)->toDateString();

        return [$from ?: Carbon::parse($end, self::ZONE)->subDays(self::RESULT_DAYS - 1)->toDateString(), $end];
    }

    public static function results(?string $from, ?string $to): array
    {
        [$from, $to] = self::window($from, $to);
        [$start, $end] = WebLeads::range($from, $to);
        $inside = fn () => DB::table('web_leads as l')->whereBetween('l.created_at', [$start->copy()->utc(), $end->copy()->utc()]);
        $rate = fn (int $part, int $whole) => $whole > 0 ? round($part * 100 / $whole, 1) : null;

        $channels = $inside()->selectRaw(self::CHANNEL_SQL . ' as channel, count(*) as leads, count(l.trial_at) as trials, count(l.paid_at) as paid')->groupByRaw('1')->get()
            ->map(fn ($row) => ['key' => (string) $row->channel, 'label' => self::channelLabel($row->channel), 'leads' => (int) $row->leads, 'trials' => (int) $row->trials, 'paid' => (int) $row->paid, 'trial_rate' => $rate((int) $row->trials, (int) $row->leads), 'paid_rate' => $rate((int) $row->paid, (int) $row->leads)])
            ->sortBy([['paid_rate', 'desc'], ['leads', 'desc']])->values()->all();

        $lost = $inside()->where('l.stage', 'lost')->selectRaw("coalesce(nullif(l.lost_reason, ''), 'Sin motivo anotado') as reason, count(*) as total")->groupByRaw('1')->orderByDesc('total')->orderBy('reason')->get()
            ->map(fn ($row) => ['reason' => $row->reason, 'total' => (int) $row->total])->all();

        $leads = $inside()->get(['l.id', 'l.owner_id', 'l.created_at', 'l.trial_at', 'l.paid_at', 'l.demo_at']);
        $events = DB::table('web_lead_events as e')->joinSub($inside()->select('l.id'), 'i', 'i.id', '=', 'e.lead_id')
            ->whereIn('e.kind', ['stage', 'whatsapp', 'email', 'call'])->orderBy('e.created_at')
            ->get(['e.lead_id', 'e.kind', 'e.to_stage', 'e.user_id', 'e.created_at'])->groupBy('lead_id');

        return ['funnel' => WebLeads::funnel($from, $to)['steps'], 'from' => $from, 'to' => $to, 'channels' => $channels, 'lost_reasons' => $lost,
            'durations' => self::durations($leads, $events), 'owners' => self::byOwner($leads, $events)];
    }

    private static function durations(Collection $leads, Collection $events): array
    {
        $hours = ['answer' => [], 'demo' => [], 'trial' => [], 'paid' => []];

        foreach ($leads as $lead) {
            $own = $events[$lead->id] ?? collect();
            $answered = $own->first(fn ($e) => $e->user_id && ($e->kind !== 'stage' || in_array($e->to_stage, ['contacted', 'demo'], true)))?->created_at;
            $demo = $own->first(fn ($e) => $e->kind === 'stage' && $e->to_stage === 'demo')?->created_at;

            foreach ([['answer', $lead->created_at, $answered], ['demo', $lead->created_at, $demo], ['trial', $demo, $lead->trial_at], ['paid', $lead->trial_at, $lead->paid_at]] as [$key, $from, $to]) {
                if ($from && $to && ($seconds = Carbon::parse($from)->diffInSeconds(Carbon::parse($to), false)) >= 0) {
                    $hours[$key][] = $seconds / 3600;
                }
            }
        }

        $labels = ['answer' => 'Responder', 'demo' => 'Hasta la demostración', 'trial' => 'De demostración a prueba', 'paid' => 'De prueba a pago'];

        return collect($labels)->map(fn ($label, $key) => ['key' => $key, 'label' => $label, 'hours' => $hours[$key] ? round((float) collect($hours[$key])->median(), 1) : null, 'leads' => count($hours[$key])])->values()->all();
    }

    private static function byOwner(Collection $leads, Collection $events): array
    {
        $active = DB::table('web_leads')->whereIn('stage', self::OPEN)->selectRaw('owner_id, count(*) as total')->groupBy('owner_id')->get()->mapWithKeys(fn ($row) => [$row->owner_id ?? '' => (int) $row->total]);
        $grouped = $leads->groupBy(fn ($lead) => $lead->owner_id ?? '');
        $ids = $active->keys()->merge($grouped->keys())->unique()->values();
        $names = DB::table('users')->whereIn('id', $ids->filter()->all())->get(['id', 'first_name', 'last_name'])->keyBy('id');

        return $ids->map(function ($id) use ($active, $grouped, $names, $events) {
            $own = $grouped[$id] ?? collect();

            return [
                'owner_id' => $id ?: null,
                'name'     => $id ? (Person::name($names[$id] ?? null) ?: 'Sin nombre') : 'Sin responsable',
                'active'   => (int) ($active[$id] ?? 0),
                'demos'    => $own->filter(fn ($lead) => $lead->demo_at || ($events[$lead->id] ?? collect())->contains(fn ($e) => $e->kind === 'stage' && $e->to_stage === 'demo'))->count(),
                'sales'    => $own->whereNotNull('paid_at')->count(),
            ];
        })->sortBy([['sales', 'desc'], ['active', 'desc']])->values()->all();
    }

    public static function windowOpen(string $leadId): bool
    {
        return DB::table('web_lead_events')->where('lead_id', $leadId)->where('kind', 'whatsapp')->whereRaw("meta->>'direction' = 'in'")
            ->where('created_at', '>=', now()->subHours(WhatsApp::WINDOW_HOURS))->exists()
            || DB::table('platform_conversations')->where('lead_id', $leadId)->where('channel', 'whatsapp')->where('last_inbound_at', '>=', now()->subHours(WhatsApp::WINDOW_HOURS))->exists();
    }

    public static function exportRows(array $filters): array
    {
        $types = self::types();
        $settings = self::settings();
        $when = fn (?string $value) => $value ? Carbon::parse($value)->setTimezone(self::ZONE)->format('d/m/Y H:i') : '';

        return self::sorted($filters)->limit(20000)->get()->map(function ($lead) use ($types, $settings, $when) {
            $row = self::present($lead, $types, $settings);

            return [
                $row['name'], $row['business'], $row['phone'], $row['email'], $row['business_type_name'], $row['channel_label'], $row['stage_label'],
                $row['owner_name'], $row['plan_name'], $row['monthly_value'] !== null ? (float) $row['monthly_value'] : null, $row['interest_label'],
                $row['next_task']['title'] ?? null, $when($row['next_task']['due_at'] ?? null), $row['coupon'], $row['lost_reason'], $row['tenant_name'], $when($row['created_at']), $when($row['paid_at']),
            ];
        })->all();
    }

    public const EXPORT_HEADERS = ['Nombre', 'Negocio', 'Celular', 'Correo', 'Rubro', 'Canal', 'Etapa', 'Responsable', 'Plan de interés', 'Valor al mes', 'Interés', 'Próxima tarea', 'Para cuándo', 'Cupón', 'Motivo de pérdida', 'Empresa', 'Llegó', 'Pagó'];
}
