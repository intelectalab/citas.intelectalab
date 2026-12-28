<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PlatformReportQuery
{
    public const GROUPS = [
        'month'         => ['label' => 'Por mes', 'title' => 'Mes', 'time' => true],
        'plan'          => ['label' => 'Por plan', 'title' => 'Plan', 'time' => false],
        'business_type' => ['label' => 'Por rubro', 'title' => 'Rubro', 'time' => false],
        'channel'       => ['label' => 'Por canal', 'title' => 'Canal', 'time' => false],
        'tenant'        => ['label' => 'Por empresa', 'title' => 'Empresa', 'time' => false],
        'payment'       => ['label' => 'Por medio de pago', 'title' => 'Medio de pago', 'time' => false],
    ];

    public const METRICS = [
        'revenue'     => ['label' => 'Ingresos', 'type' => 'money', 'better' => 'up', 'hint' => 'Lo que las empresas pagaron en el periodo'],
        'payments'    => ['label' => 'Pagos', 'type' => 'count', 'better' => 'up', 'hint' => 'Cuántos pagos se confirmaron'],
        'tenants'     => ['label' => 'Empresas', 'type' => 'count', 'better' => 'up', 'hint' => 'Empresas distintas que pagaron'],
        'new_tenants' => ['label' => 'Altas', 'type' => 'count', 'better' => 'up', 'hint' => 'Empresas creadas en el periodo'],
        'average'     => ['label' => 'Pago promedio', 'type' => 'money', 'better' => 'up', 'hint' => 'Ingresos entre pagos'],
        'unpaid'      => ['label' => 'Por cobrar hoy', 'type' => 'money', 'better' => 'down', 'hint' => 'Planes vencidos que faltan pagar hoy, sin importar el periodo'],
    ];

    public const FILTERS = ['plan', 'business_type', 'channel', 'payment'];

    public const PRESETS = [
        'by_month'   => ['label' => 'Ingresos por mes', 'group' => 'month', 'metrics' => ['revenue', 'payments', 'tenants', 'new_tenants']],
        'by_plan'    => ['label' => 'Ingresos por plan', 'group' => 'plan', 'metrics' => ['revenue', 'payments', 'tenants', 'average']],
        'by_type'    => ['label' => 'Rubros que más pagan', 'group' => 'business_type', 'metrics' => ['revenue', 'payments', 'tenants', 'new_tenants']],
        'by_channel' => ['label' => 'Canales que traen clientes', 'group' => 'channel', 'metrics' => ['new_tenants', 'tenants', 'revenue', 'payments']],
        'by_tenant'  => ['label' => 'Detalle por empresa', 'group' => 'tenant', 'metrics' => ['revenue', 'payments', 'average', 'unpaid']],
    ];

    public const PRESET_PERIOD = '365';

    public const PAGE = 50;

    public const NONE = 'none';

    private PlatformReports $reports;

    private array $range;

    private ?array $facts = null;

    private function __construct(private array $query)
    {
        $this->range = self::range($query);
        $this->reports = new PlatformReports($this->range['from'], $this->range['to'], $this->range['prev_from'], $this->range['prev_to']);
    }

    public static function from(array $input): self
    {
        $filters = $input['filters'] ?? [];

        if (!is_array($filters) || array_diff(array_keys($filters), self::FILTERS)) {
            ReportQuery::fail('filters', 'Uno de los filtros no está en la lista.');
        }

        $clean = ReportQuery::normalize(['filters' => []] + $input, ['groups' => array_keys(self::GROUPS), 'metrics' => self::METRICS, 'filters' => []]);
        $query = new self($clean);
        $options = $query->filterOptions();

        foreach (self::FILTERS as $key) {
            $value = $filters[$key] ?? null;

            if ($value === null || $value === '') {
                continue;
            }

            if (!is_string($value) || !in_array($value, array_column($options[$key], 'value'), true)) {
                ReportQuery::fail("filters.{$key}", 'Elige un valor de la lista.');
            }

            $query->query['filters'][$key] = $value;
        }

        return $query;
    }

    private static function range(array $query): array
    {
        $zone = PlatformReports::ZONE;

        if ($query['period'] !== '365') {
            return ReportQuery::range($zone, $query['period'], $query['from'], $query['to']);
        }

        $from = now($zone)->startOfMonth()->subMonths(11);

        return ['from' => $from, 'to' => now($zone)->startOfDay()->addDay(), 'prev_from' => $from->copy()->subYear(), 'prev_to' => now($zone)->startOfDay()->addDay()->subYear()];
    }

    public static function options(): array
    {
        $query = self::from(['group' => 'month', 'metrics' => ['revenue'], 'period' => '365']);
        $list = fn (array $items, string $key) => collect($items)->map(fn ($item, $id) => [$key => (string) $id] + $item)->values()->all();

        return [
            'groups'    => $list(self::GROUPS, 'value'),
            'metrics'   => $list(self::METRICS, 'key'),
            'periods'   => collect(ReportQuery::PERIODS)->map(fn ($label, $key) => ['value' => (string) $key, 'label' => $label])->values()->all(),
            'presets'   => array_map(fn ($preset) => $preset + ['period' => self::PRESET_PERIOD], $list(self::PRESETS, 'key')),
            'filters'   => $query->filterOptions(),
            'currency'  => $query->reports->currency(),
        ];
    }

    public function definition(): array
    {
        return ['filters' => (object) $this->query['filters']] + $this->query;
    }

    public function stored(): array
    {
        return array_diff_key($this->query, ['page' => 1]);
    }

    public function currency(): string
    {
        return $this->reports->currency();
    }

    public function dates(): array
    {
        return [
            'from'      => $this->range['from']->toDateString(),
            'to'        => $this->range['to']->copy()->subDay()->toDateString(),
            'prev_from' => $this->range['prev_from']->toDateString(),
            'prev_to'   => $this->range['prev_to']->copy()->subDay()->toDateString(),
        ];
    }

    private function facts(): array
    {
        if ($this->facts !== null) {
            return $this->facts;
        }

        $types = DB::table('tenants as t')->join('business_types as b', 'b.id', '=', 't.business_type_id')->whereNull('t.deleted_at')->get(['t.id', 't.business_type_id', 'b.name'])->keyBy('id');
        $channels = DB::table('web_leads as l')->whereNotNull('l.tenant_id')->orderByDesc('l.created_at')->selectRaw('l.tenant_id, ' . LeadCrm::CHANNEL_SQL . ' as channel')->pluck('channel', 'tenant_id');
        $tenants = $this->reports->tenants()->map(fn ($tenant) => (object) [
            'id'            => $tenant->id,
            'name'          => $tenant->name,
            'plan'          => $tenant->plan_id ?? self::NONE,
            'business_type' => $types->get($tenant->id)->business_type_id ?? self::NONE,
            'channel'       => $channels[$tenant->id] ?? self::NONE,
            'created_at'    => $tenant->created_at,
        ])->keyBy('id');

        return $this->facts = [
            'tenants'  => $tenants,
            'plans'    => DB::table('saas_plans')->pluck('name', 'id')->all(),
            'types'    => $types->pluck('name', 'business_type_id')->all(),
            'payments' => DB::table('plan_payments')->whereIn('kind', ['transfer'])->whereNotNull('method_label')->distinct()->pluck('method_label')->all(),
        ];
    }

    private function filterOptions(): array
    {
        $facts = $this->facts();
        $pairs = fn (array $items) => collect($items)->map(fn ($label, $value) => ['value' => (string) $value, 'label' => (string) $label])->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
        $methods = $this->paid($this->range['from'], $this->range['to'], false)->concat($this->paid($this->range['prev_from'], $this->range['prev_to'], false))->pluck('payment')->unique()->values();
        $known = $methods->concat(['Registrado a mano', 'Tarjeta (cobro automático)', 'Pago en línea', 'Transferencia', ...$facts['payments']])->unique()->values()->all();
        $channels = $facts['tenants']->pluck('channel')->unique()->reject(fn ($channel) => $channel === self::NONE)->values()->all();

        return [
            'plan'          => $pairs($facts['plans'] + [WalletTopups::INTENT => WalletTopups::NAME]),
            'business_type' => $pairs($facts['types']),
            'channel'       => [...$pairs(array_combine($channels, array_map(fn ($channel) => LeadCrm::channelLabel($channel), $channels))), ['value' => self::NONE, 'label' => 'Sin canal anotado']],
            'payment'       => $pairs(array_combine($known, $known)),
        ];
    }

    private function paid(Carbon $from, Carbon $to, bool $filtered = true): Collection
    {
        $tenants = $this->facts()['tenants'];
        $rows = $this->reports->paidRows($from, $to)->map(fn ($row) => (object) [
            'id'            => $row->id,
            'tenant'        => $row->tenant_id,
            'name'          => $row->tenant_name,
            'amount'        => (string) $row->amount,
            'paid_at'       => Carbon::parse($row->paid_at),
            'month'         => Carbon::parse($row->paid_at)->setTimezone(PlatformReports::ZONE)->format('Y-m'),
            'plan'          => $row->billing_reason === WalletTopups::INTENT ? WalletTopups::INTENT : ($row->pp_plan ?? $row->sub_plan ?? self::NONE),
            'business_type' => $tenants[$row->tenant_id]->business_type ?? self::NONE,
            'channel'       => $tenants[$row->tenant_id]->channel ?? self::NONE,
            'payment'       => PlatformReports::methodLabel($row),
        ]);

        return $filtered ? $rows->filter(fn ($row) => $this->matches($row, self::FILTERS))->values() : $rows;
    }

    private function matches(object $row, array $keys): bool
    {
        foreach (array_intersect_key($this->query['filters'], array_flip($keys)) as $key => $value) {
            if ((string) $row->{$key} !== $value) {
                return false;
            }
        }

        return true;
    }

    private function created(Carbon $from, Carbon $to): Collection
    {
        return $this->facts()['tenants']->filter(fn ($tenant) => $tenant->created_at && $tenant->created_at->gte($from) && $tenant->created_at->lt($to) && $this->matches($tenant, ['plan', 'business_type', 'channel']))
            ->map(fn ($tenant) => (object) ((array) $tenant + ['tenant' => $tenant->id, 'month' => $tenant->created_at->copy()->setTimezone(PlatformReports::ZONE)->format('Y-m')]))->values();
    }

    private function owed(): Collection
    {
        $tenants = $this->facts()['tenants'];

        return $this->reports->owing()->where('currency', $this->reports->currency())->map(fn ($row) => (object) ((array) $tenants[$row->id] + ['tenant' => $row->id, 'amount' => (string) $row->price]))
            ->filter(fn ($row) => $this->matches($row, ['plan', 'business_type', 'channel']))->values();
    }

    private function missing(): array
    {
        $group = $this->query['group'];
        $byPayment = $group === 'payment' || isset($this->query['filters']['payment']);
        $texts = [];

        if ($byPayment) {
            $texts['new_tenants'] = 'Una empresa nueva todavía no tiene medio de pago.';
        }

        if ($byPayment || $group === 'month') {
            $texts['unpaid'] = $group === 'month' && !$byPayment ? 'Lo que falta cobrar es de hoy: no se reparte por meses.' : 'Lo que falta cobrar todavía no tiene medio de pago.';
        }

        return array_intersect_key($texts, array_flip($this->query['metrics']));
    }

    private function values(Collection $paid, Collection $created, Collection $owed): array
    {
        $sum = fn (Collection $rows) => $rows->reduce(fn (string $total, $row) => bcadd($total, $row->amount, 2), '0.00');
        $revenue = $sum($paid);
        $all = [
            'revenue'     => $revenue,
            'payments'    => (string) $paid->count(),
            'tenants'     => (string) $paid->pluck('tenant')->unique()->count(),
            'new_tenants' => (string) $created->count(),
            'average'     => $paid->count() ? number_format((float) $revenue / $paid->count(), 2, '.', '') : null,
            'unpaid'      => $sum($owed),
        ];
        $missing = $this->missing();

        return collect($this->query['metrics'])->mapWithKeys(fn ($metric) => [$metric => isset($missing[$metric]) ? null : $all[$metric]])->all();
    }

    private function label(string $key, Collection $names): string
    {
        $facts = $this->facts();

        return match ($this->query['group']) {
            'month'         => mb_convert_case(Carbon::parse("{$key}-01")->locale('es')->isoFormat('MMMM YYYY'), MB_CASE_TITLE),
            'plan'          => $key === WalletTopups::INTENT ? WalletTopups::NAME : ($facts['plans'][$key] ?? ($key === self::NONE ? 'Sin plan' : 'Plan borrado')),
            'business_type' => $facts['types'][$key] ?? 'Sin rubro',
            'channel'       => $key === self::NONE ? 'Sin canal anotado' : LeadCrm::channelLabel($key),
            'tenant'        => $names[$key] ?? 'Empresa borrada',
            default         => $key,
        };
    }

    public function rows(): Collection
    {
        $group = $this->query['group'];
        $paid = $this->paid($this->range['from'], $this->range['to']);
        $created = $group === 'payment' ? collect() : $this->created($this->range['from'], $this->range['to']);
        $owed = in_array($group, ['payment', 'month'], true) ? collect() : $this->owed();
        $wanted = $this->query['metrics'];
        $keys = $group === 'month' ? $this->months() : $paid->pluck($group)
            ->concat(in_array('new_tenants', $wanted, true) ? $created->pluck($group) : [])
            ->concat(in_array('unpaid', $wanted, true) ? $owed->pluck($group) : [])->unique()->values()->all();
        $names = $this->facts()['tenants']->pluck('name', 'id')->union($paid->pluck('name', 'tenant'));
        [$paid, $created, $owed] = array_map(fn (Collection $rows) => $rows->groupBy($group), [$paid, $created, $owed]);
        $rows = collect($keys)->map(fn ($key) => [
            'key'    => (string) $key,
            'label'  => $this->label((string) $key, $names),
            'values' => $this->values($paid[$key] ?? collect(), $created[$key] ?? collect(), $owed[$key] ?? collect()),
        ]);
        $sort = $this->query['sort'] ?? ($group === 'month' ? null : $this->query['metric']);

        if ($sort === null) {
            return $rows->values();
        }

        $down = $this->query['sort'] === null || $this->query['desc'];
        $compare = $sort === 'label'
            ? ($group === 'month' ? fn ($a, $b) => $a['key'] <=> $b['key'] : fn ($a, $b) => strcoll(mb_strtolower($a['label']), mb_strtolower($b['label'])))
            : fn ($a, $b) => (float) ($a['values'][$sort] ?? -1) <=> (float) ($b['values'][$sort] ?? -1);

        return $rows->sort(fn ($a, $b) => ($down ? $compare($b, $a) : $compare($a, $b)) ?: strcmp($a['label'], $b['label']))->values();
    }

    private function months(): array
    {
        $months = [];

        for ($month = $this->range['from']->copy()->startOfMonth(); $month->lt($this->range['to']); $month->addMonth()) {
            $months[] = $month->format('Y-m');
        }

        return $months;
    }

    public function totals(bool $before = false): array
    {
        [$from, $to] = $before ? [$this->range['prev_from'], $this->range['prev_to']] : [$this->range['from'], $this->range['to']];
        $values = $this->values($this->paid($from, $to), $this->created($from, $to), $before ? collect() : $this->owed());

        return $before && array_key_exists('unpaid', $values) ? ['unpaid' => null] + $values : $values;
    }

    public function run(): array
    {
        $rows = $this->rows();
        $metric = $this->query['metric'];
        $chart = $this->query['group'] === 'month' ? $rows->sortBy('key') : $rows->sortByDesc(fn ($row) => (float) ($row['values'][$metric] ?? 0))->take(ReportQuery::CHART_BARS);

        return [
            'query'    => $this->definition(),
            'rows'     => $rows->forPage($this->query['page'], self::PAGE)->values()->all(),
            'totals'   => $this->totals(),
            'previous' => $this->query['compare'] ? $this->totals(true) : null,
            'count'    => $rows->count(),
            'page'     => $this->query['page'],
            'per_page' => self::PAGE,
            'chart'    => $chart->map(fn ($row) => ['key' => $row['key'], 'label' => $row['label'], 'value' => $row['values'][$metric]])->values()->all(),
            'missing'  => (object) $this->missing(),
            'range'    => $this->dates(),
            'currency' => $this->currency(),
        ];
    }

    private function payments(?string $key = null): Collection
    {
        $facts = $this->facts();

        return $this->paid($this->range['from'], $this->range['to'])->when($key !== null, fn ($rows) => $rows->filter(fn ($row) => (string) $row->{$this->query['group']} === $key))
            ->sort(fn ($a, $b) => $b->paid_at <=> $a->paid_at ?: strcmp($a->id, $b->id))->values()
            ->map(fn ($row) => [
                'id'        => $row->id,
                'tenant_id' => $row->tenant,
                'tenant'    => $row->name,
                'concept'   => $row->plan === WalletTopups::INTENT ? WalletTopups::NAME : 'Plan ' . ($facts['plans'][$row->plan] ?? 'borrado'),
                'method'    => $row->payment,
                'amount'    => bcadd($row->amount, '0', 2),
                'paid_at'   => $row->paid_at->toIso8601String(),
            ]);
    }

    public function detail(string $key, int $page = 1): array
    {
        $rows = $this->payments($key);

        return [
            'count' => $rows->count(),
            'total' => $rows->reduce(fn (string $total, $row) => bcadd($total, $row['amount'], 2), '0.00'),
            'page'  => $page,
            'more'  => $rows->count() > $page * self::PAGE,
            'items' => $rows->forPage($page, self::PAGE)->values()->all(),
        ];
    }

    public function texts(): array
    {
        $options = $this->filterOptions();
        $names = ['plan' => 'Plan', 'business_type' => 'Rubro', 'channel' => 'Canal', 'payment' => 'Medio de pago'];
        $dates = $this->dates();
        $day = fn (string $date) => Carbon::parse($date)->format('d/m/Y');

        return [
            "Del {$day($dates['from'])} al {$day($dates['to'])}",
            ...collect($this->query['filters'])->map(fn ($value, $key) => $names[$key] . ': ' . collect($options[$key])->firstWhere('value', $value)['label'])->values()->all(),
        ];
    }

    public function title(): string
    {
        return collect(self::PRESETS)->first(fn ($preset) => $preset['group'] === $this->query['group'])['label'] ?? self::METRICS[$this->query['metric']]['label'] . ' ' . mb_strtolower(self::GROUPS[$this->query['group']]['label']);
    }

    public function table(): array
    {
        $metrics = $this->query['metrics'];
        $missing = $this->missing();
        $cell = fn (array $values, string $metric) => match (true) {
            isset($missing[$metric])   => 'No aplica',
            $values[$metric] === null  => 'Sin datos',
            default                    => self::METRICS[$metric]['type'] === 'money' ? (float) $values[$metric] : (int) $values[$metric],
        };

        return [
            'headers' => [self::GROUPS[$this->query['group']]['title'], ...array_map(fn ($metric) => self::METRICS[$metric]['label'], $metrics)],
            'rows'    => $this->rows()->map(fn ($row) => [$row['label'], ...array_map(fn ($metric) => $cell($row['values'], $metric), $metrics)])->all(),
            'totals'  => ['Total', ...array_map(fn ($metric) => $cell($this->totals(), $metric), $metrics)],
        ];
    }

    public function sheets(string $title): array
    {
        $table = $this->table();
        $columns = fn (array $headers) => array_map(fn ($header) => ['header' => $header], $headers);

        return [
            ['sheet' => 'Resumen', 'columns' => $columns($table['headers']), 'rows' => [...$table['rows'], $table['totals']]],
            ['sheet' => 'Pagos', 'columns' => $columns(['Fecha', 'Empresa', 'Concepto', 'Medio de pago', "Monto ({$this->currency()})"]),
                'rows' => $this->payments()->map(fn ($row) => [Carbon::parse($row['paid_at'])->setTimezone(PlatformReports::ZONE)->format('d/m/Y H:i'), $row['tenant'], $row['concept'], $row['method'], (float) $row['amount']])->all()],
            ['sheet' => 'Filtros', 'columns' => $columns(['Dato', 'Valor']),
                'rows' => [['Reporte', $title], ...array_map(fn ($text) => ['Aplicado', $text], $this->texts()), ['Moneda', $this->currency()], ['Preparado el', now(PlatformReports::ZONE)->format('d/m/Y H:i')]]],
        ];
    }
}
