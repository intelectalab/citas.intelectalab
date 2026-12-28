<?php

namespace App\Support;

use App\Models\Tenant;
use App\Models\User;
use App\Support\PlatformInbox\Conversations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PlatformHome
{
    public const CACHE_SECONDS = 60;

    public const QUEUE = 3;

    public const TENANTS = 24;

    public const FUNNEL_DAYS = 30;

    public const FILTERS = ['all', 'risk', 'owes', 'trial'];

    private const DEMO_STAGES = ['new', 'contacted', 'demo'];

    public static function present(bool $admin): array
    {
        $data = Cache::remember('platform:home', self::CACHE_SECONDS, fn () => Rls::bypass(fn () => self::build()));

        return $admin ? $data : self::withoutMoney($data);
    }

    public static function forget(): void
    {
        Cache::forget('platform:home');
    }

    private static function withoutMoney(array $data): array
    {
        $data['revenue'] = null;
        $data['counts']['due_amount'] = null;
        $data['counts']['closing_amount'] = null;
        $data['counts']['email_margin'] = null;
        $data['reviews'] = null;
        $data['tenants']['items'] = array_map(fn ($items) => array_map(fn ($row) => ['monthly' => null] + $row, $items), $data['tenants']['items']);

        return $data;
    }

    private static function build(): array
    {
        $reports = new PlatformReports(now()->subDays(30), now(), now()->subDays(60), now()->subDays(30));
        $metrics = $reports->metrics();
        $summary = $reports->summary();
        $overdue = Dunning::overdueList();
        $standing = TenantStanding::all($reports, $overdue);
        $tenants = $reports->tenants()->keyBy('id');
        $crm = LeadCrm::summary();
        $photos = SiteImages::publicMap();
        $types = DB::table('tenants as t')->join('business_types as b', 'b.id', '=', 't.business_type_id')->whereNull('t.deleted_at')->get(['t.id', 'b.slug', 'b.name', 'b.short_name'])->keyBy('id');
        $photo = fn (?string $slug) => $slug ? ($photos[SiteImages::RUBRO . $slug] ?? null) : null;
        $tenantPhoto = fn (?string $id) => $photo($types->get((string) $id)->slug ?? null);
        $now = now(PlatformReports::ZONE);

        $reply = self::reply($photo, $tenantPhoto);
        $sell = self::sell($standing, $tenants, $photo, $tenantPhoto);
        $recover = self::recover($overdue, $standing, $tenants, $tenantPhoto);
        $margin = PlatformMargin::totals($now->copy()->startOfMonth(), $now->copy()->startOfDay()->addDay());

        return [
            'now'      => $now->toIso8601String(),
            'currency' => $summary['currency'],
            'headline' => self::headline($reply['total'], $sell['total'], $recover['total']),
            'revenue'  => [
                'monthly' => self::money($summary['mrr']['amount']),
                'yearly'  => self::money($summary['yearly']['amount']),
                'others'  => $summary['mrr']['others'],
                'paying'  => $metrics['summary']['paying'],
                'months'  => self::months($metrics['mrr_by_month']),
            ],
            'counts'   => [
                'trial'          => $summary['trial'],
                'due'            => count($overdue),
                'due_amount'     => self::money((float) collect($overdue)->sum('amount')),
                'closing'        => $crm['open'],
                'closing_amount' => $crm['monthly_value'],
                'email_margin'   => $margin['margin_net'],
            ],
            'reviews'  => $summary['review']['count'],
            'reply'    => $reply,
            'sell'     => $sell,
            'recover'  => $recover,
            'funnel'   => self::funnel($now),
            'tenants'  => self::tenants($standing, $tenants, $types, $tenantPhoto),
        ];
    }

    private static function money(float $value): string
    {
        return number_format($value, 2, '.', '');
    }

    private static function months(array $rows): array
    {
        $months = collect($rows)->values();
        $first = $months->search(fn ($month) => (float) $month['value'] > 0);

        return $first === false ? [] : $months->slice($first)->map(fn ($month) => ['month' => substr($month['day'], 0, 7), 'value' => self::money((float) $month['value'])])->values()->all();
    }

    private static function headline(int $reply, int $sell, int $recover): string
    {
        $parts = array_values(array_filter([
            $reply ? ($reply === 1 ? '1 persona espera respuesta' : "{$reply} personas esperan respuesta") : null,
            $sell ? ($sell === 1 ? '1 venta por mover' : "{$sell} ventas por mover") : null,
            $recover ? ($recover === 1 ? '1 negocio por cobrar o recuperar' : "{$recover} negocios por cobrar o recuperar") : null,
        ]));

        if (!$parts) {
            return 'Hoy no tienes nada pendiente.';
        }

        $last = array_pop($parts);

        return 'Hoy: ' . ($parts ? implode(', ', $parts) . ' y ' : '') . $last . '.';
    }

    private static function reply(callable $photo, callable $tenantPhoto): array
    {
        $waiting = Conversations::waiting(self::QUEUE);
        $ids = array_column($waiting['items'], 'id');
        $rows = DB::table('platform_conversations as c')->leftJoin('web_leads as l', 'l.id', '=', 'c.lead_id')->whereIn('c.id', $ids)->get(['c.id', 'c.tenant_ref', 'l.business_type'])->keyBy('id');
        $last = DB::table('platform_messages')->whereIn('conversation_id', $ids)->where('direction', 'in')->orderBy('created_at')->orderBy('id')->get(['conversation_id', 'body'])->keyBy('conversation_id');

        return [
            'total' => $waiting['total'],
            'items' => array_map(fn ($item) => [
                'id'     => $item['id'],
                'kind'   => 'conversation',
                'title'  => (string) $item['name'],
                'detail' => $item['channel_label'] . ': ' . mb_strimwidth(trim((string) preg_replace('/\s+/u', ' ', (string) ($last[$item['id']]->body ?? ''))), 0, 90, '…'),
                'photo'  => $tenantPhoto($rows[$item['id']]->tenant_ref ?? null) ?? $photo($rows[$item['id']]->business_type ?? null),
                'href'   => '/admin/inbox/' . $item['id'],
                'since'  => $item['waiting_since'],
            ], $waiting['items']),
        ];
    }

    private static function sell(Collection $standing, Collection $tenants, callable $photo, callable $tenantPhoto): array
    {
        $day = LeadCrm::day();
        $demos = DB::table('web_leads as l')->whereIn('l.stage', self::DEMO_STAGES)
            ->where(fn ($q) => $q->where('l.stage', 'demo')->orWhereNotNull('l.demo_at')->orWhereNotNull('l.demo_preferred_on')->orWhere('l.source', 'demo'))
            ->orderByRaw('coalesce(l.demo_at, l.demo_preferred_on::timestamptz) asc nulls last')->orderBy('l.created_at')->orderBy('l.id')
            ->get(['l.id', 'l.name', 'l.business', 'l.business_type', 'l.demo_at', 'l.demo_preferred_on', 'l.demo_preferred_slot']);
        $tasks = DB::table('web_lead_tasks as k')->join('web_leads as l', 'l.id', '=', 'k.lead_id')->whereNull('k.done_at')->where('k.due_at', '<=', $day['end'])
            ->orderBy('k.due_at')->orderBy('k.id')->get(['l.id', 'l.name', 'l.business', 'l.business_type', 'k.title', 'k.due_at']);

        $items = $demos->map(fn ($lead) => [
            'id'     => $lead->id,
            'kind'   => 'demo',
            'title'  => $lead->business ?: $lead->name,
            'detail' => match (true) {
                $lead->demo_at !== null           => 'Demostración el ' . LeadTasks::when(Carbon::parse($lead->demo_at)),
                $lead->demo_preferred_on !== null => 'Pidió demostración: ' . DemoRequests::describe($lead->demo_preferred_on, $lead->demo_preferred_slot),
                default                           => 'Pidió una demostración: falta fijar la fecha',
            },
            'photo'  => $photo($lead->business_type),
            'href'   => "/admin/funnel/{$lead->id}",
        ])->concat($tasks->map(fn ($task) => [
            'id'     => $task->id,
            'kind'   => 'task',
            'title'  => $task->business ?: $task->name,
            'detail' => $task->title . (Carbon::parse($task->due_at)->lt(Carbon::parse($day['start'])) ? ' (vencida)' : ' (para hoy)'),
            'photo'  => $photo($task->business_type),
            'href'   => "/admin/funnel/{$task->id}",
        ]))->unique('id')->values();

        $trials = $standing->filter(fn ($row) => in_array('trial_soon', array_column($row['signals'], 'key'), true))->map(fn ($row) => [
            'id'     => $row['id'],
            'kind'   => 'trial',
            'title'  => $tenants[$row['id']]->name,
            'detail' => $row['reason'],
            'photo'  => $tenantPhoto($row['id']),
            'href'   => "/admin/tenants/{$row['id']}",
        ])->values();

        return ['total' => $items->count() + $trials->count(), 'items' => $items->concat($trials)->take(self::QUEUE)->values()->all()];
    }

    private static function recover(array $overdue, Collection $standing, Collection $tenants, callable $tenantPhoto): array
    {
        $late = collect($overdue)->sortByDesc('day')->map(fn ($row) => [
            'id'     => $row['tenant']['id'],
            'kind'   => 'collect',
            'title'  => (string) $row['tenant']['name'],
            'detail' => 'Plan ' . $row['plan'] . ' vencido ' . ((int) $row['day'] === 0 ? 'hoy' : 'hace ' . $row['day'] . ((int) $row['day'] === 1 ? ' día' : ' días')),
            'photo'  => $tenantPhoto($row['tenant']['id']),
            'href'   => "/admin/tenants/{$row['tenant']['id']}",
        ])->values();
        $risk = $standing->filter(fn ($row) => $row['risk'] && !$row['owes'])->sort(TenantStanding::order(...))->map(fn ($row) => [
            'id'     => $row['id'],
            'kind'   => 'write',
            'title'  => $tenants[$row['id']]->name,
            'detail' => $row['reason'],
            'photo'  => $tenantPhoto($row['id']),
            'href'   => "/admin/tenants/{$row['id']}",
        ])->values();

        return ['total' => $late->count() + $risk->count(), 'items' => $late->concat($risk)->take(self::QUEUE)->values()->all()];
    }

    private static function funnel(Carbon $now): array
    {
        $labels = ['visits' => 'Visitaron la web', 'leads' => 'Dejaron sus datos', 'trials' => 'Empezaron la prueba', 'paid' => 'Pagaron'];
        $steps = WebLeads::funnel($now->copy()->subDays(self::FUNNEL_DAYS - 1)->toDateString(), $now->toDateString())['steps'];

        return array_map(fn ($step) => ['step' => $step['key'], 'label' => $labels[$step['key']], 'count' => $step['value'], 'percent' => $step['rate'] === null ? null : (int) round($step['rate'])], $steps);
    }

    private static function tenants(Collection $standing, Collection $tenants, Collection $types, callable $tenantPhoto): array
    {
        $sorted = $standing->sort(fn ($a, $b) => TenantStanding::order($a, $b) ?: strcasecmp($tenants[$a['id']]->name, $tenants[$b['id']]->name));
        $groups = ['all' => $sorted] + collect(array_slice(self::FILTERS, 1))->mapWithKeys(fn ($key) => [$key => $sorted->where($key, true)])->all();

        return [
            'limit'  => self::TENANTS,
            'totals' => array_map(fn (Collection $rows) => $rows->count(), $groups),
            'items'  => array_map(fn (Collection $rows) => $rows->take(self::TENANTS)->map(fn ($row) => [
                'id'            => $row['id'],
                'name'          => $tenants[$row['id']]->name,
                'business_type' => $types->get($row['id'])->short_name ?? $types->get($row['id'])->name ?? null,
                'plan'          => $tenants[$row['id']]->plan,
                'monthly'       => self::money((float) $tenants[$row['id']]->monthly),
                'currency'      => $tenants[$row['id']]->currency,
                'reason'        => $row['reason'],
                'tone'          => $row['tone'],
                'photo'         => $tenantPhoto($row['id']),
            ])->values()->all(), $groups),
        ];
    }

    public static function menu(User $user): array
    {
        return Rls::bypass(function () use ($user) {
            $tasks = LeadTasks::counts([]);

            return [
                'transfers' => $user->isSaasAdmin() ? PlanTransfers::pendingCount() : 0,
                'leads'     => $tasks['overdue'] + $tasks['today'],
                'inbox'     => Conversations::waiting(1)['total'],
            ];
        });
    }

    public static function contact(Tenant $tenant, bool $admin): array
    {
        return Rls::bypass(function () use ($tenant, $admin) {
            $owner = User::where('tenant_id', $tenant->id)->where('is_owner', true)->first();
            $phone = $owner?->phone ?: DB::table('tenant_contacts')->where('tenant_id', $tenant->id)->whereNotNull('phone')->orderBy('created_at')->value('phone');
            $debt = collect(Dunning::overdueList())->first(fn ($row) => ($row['tenant']['id'] ?? null) === $tenant->id);
            $standing = TenantStanding::all(null, $debt ? [$debt] : [])->get($tenant->id);
            $hello = 'Hola' . ($owner?->first_name ? ", {$owner->first_name}" : '') . '. Te escribo de ' . PlatformMail::productName() . '.';
            $link = $debt ? rtrim((string) config('app.frontend_url'), '/') . '/companies?tab=plan' : null;
            $text = $debt
                ? "{$hello} El plan {$debt['plan']} de {$tenant->name} venció el " . TenantStanding::since($debt['ended_at']) . ($admin ? ' y falta pagar ' . Currency::format((float) $debt['amount'], $debt['currency']) : '') . ". Puedes pagarlo aquí: {$link}"
                : "{$hello} Queremos saber cómo te va con {$tenant->name} y si necesitas ayuda con algo.";

            return [
                'id'     => $tenant->id,
                'name'   => $tenant->name,
                'kind'   => $debt ? 'collect' : 'write',
                'owner'  => $owner ? trim("{$owner->first_name} {$owner->last_name}") : null,
                'email'  => $owner?->email,
                'phone'  => $phone,
                'dial'   => WhatsApp::phone($phone) ?: null,
                'reason' => $standing['reason'] ?? null,
                'link'   => $link,
                'text'   => $text,
            ];
        });
    }
}
