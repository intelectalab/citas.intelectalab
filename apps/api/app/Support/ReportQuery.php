<?php

namespace App\Support;

use App\Enums\AppointmentStatus;
use App\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ReportQuery
{
    public const GROUPS = ['day', 'week', 'month', 'hour', 'weekday', 'service', 'professional', 'payment', 'channel', 'customer'];

    public const TIME_GROUPS = ['day', 'week', 'month', 'hour', 'weekday'];

    public const METRICS = [
        'sales'         => ['label' => 'Ventas', 'type' => 'money', 'better' => 'up'],
        'completed'     => ['label' => 'Atendidas', 'type' => 'count', 'better' => 'up'],
        'ticket'        => ['label' => 'Ticket promedio', 'type' => 'money', 'better' => 'up'],
        'no_show'       => ['label' => 'Faltas', 'type' => 'count', 'better' => 'down'],
        'no_show_rate'  => ['label' => 'Por ciento de faltas', 'type' => 'percent', 'better' => 'down'],
        'customers'     => ['label' => 'Clientes', 'type' => 'count', 'better' => 'up'],
        'new_customers' => ['label' => 'Nuevos', 'type' => 'count', 'better' => 'up'],
        'commission'    => ['label' => 'Comisión', 'type' => 'money', 'better' => 'up'],
    ];

    public const MONEY = ['sales', 'ticket', 'commission'];

    public const FILTERS = ['branch_id', 'professional_id', 'service_id', 'category_id', 'channel', 'payment', 'status'];

    public const PERIODS = [
        'today'  => 'Hoy',
        '7'      => 'Últimos 7 días',
        '30'     => 'Últimos 30 días',
        '90'     => 'Últimos 90 días',
        'month'  => 'Este mes',
        'prev'   => 'Mes pasado',
        '365'    => 'Últimos 12 meses',
        'custom' => 'Elegir fechas',
    ];

    public const CATALOG = [
        'groups'  => self::GROUPS,
        'metrics' => self::METRICS,
        'filters' => self::FILTERS,
    ];

    public const PAGE = 50;

    public const MAX_METRICS = 8;

    public const TIMEOUT = 10;

    public const CHART_BARS = 10;

    public const WEEKDAYS = [1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'];

    public const DETAIL_KINDS = ['appointment', 'payment', 'commission'];

    private const APPOINTMENT_METRICS = ['completed', 'no_show', 'no_show_rate', 'customers', 'new_customers'];

    private string $zone;

    private string $currency;

    private Carbon $from;

    private Carbon $to;

    private array $range;

    public function __construct(private Tenant $tenant, private array $query, private bool $names = true)
    {
        $this->zone = (string) preg_replace('/[^A-Za-z0-9_\/+\-]/', '', $tenant->zone());
        $this->currency = Currency::of($tenant);
        $this->range = self::range($tenant, $query['period'], $query['from'] ?? null, $query['to'] ?? null);
        $this->from = $this->range['from'];
        $this->to = $this->range['to'];
    }

    public static function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    public static function normalize(array $input, array $catalog = self::CATALOG): array
    {
        $unknown = array_diff(array_keys($input), ['group', 'metrics', 'metric', 'period', 'from', 'to', 'compare', 'filters', 'sort', 'desc', 'page']);

        if ($unknown) {
            self::fail('query', 'Ese dato no se puede usar en un reporte.');
        }

        $group = $input['group'] ?? null;

        if (!is_string($group) || !in_array($group, $catalog['groups'], true)) {
            self::fail('group', 'Elige una forma de agrupar de la lista.');
        }

        $metrics = $input['metrics'] ?? null;

        if (!is_array($metrics) || !$metrics || count($metrics) > self::MAX_METRICS) {
            self::fail('metrics', 'Elige entre 1 y ' . self::MAX_METRICS . ' columnas.');
        }

        foreach ($metrics as $metric) {
            if (!is_string($metric) || !isset($catalog['metrics'][$metric])) {
                self::fail('metrics', 'Una de las columnas no está en la lista.');
            }
        }

        $metrics = array_values(array_unique($metrics));
        $metric = $input['metric'] ?? null;

        if ($metric !== null && !in_array($metric, $metrics, true)) {
            self::fail('metric', 'La cifra del gráfico debe ser una de las columnas.');
        }

        $period = isset($input['period']) && is_scalar($input['period']) ? (string) $input['period'] : '';

        if (!isset(self::PERIODS[$period])) {
            self::fail('period', 'Elige un periodo de la lista.');
        }

        [$from, $to] = $period === 'custom' ? self::dates($input['from'] ?? null, $input['to'] ?? null) : [null, null];
        $filters = self::filters($input['filters'] ?? [], $catalog['filters']);
        $sort = $input['sort'] ?? null;

        if ($sort !== null && $sort !== 'label' && !in_array($sort, $metrics, true)) {
            self::fail('sort', 'Solo se puede ordenar por una columna del reporte.');
        }

        $page = $input['page'] ?? 1;

        if (filter_var($page, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]) === false) {
            self::fail('page', 'Esa página no existe.');
        }

        return [
            'group'   => $group,
            'metrics' => $metrics,
            'metric'  => $metric ?? $metrics[0],
            'period'  => $period,
            'from'    => $from,
            'to'      => $to,
            'compare' => filter_var($input['compare'] ?? false, FILTER_VALIDATE_BOOL),
            'filters' => $filters,
            'sort'    => $sort,
            'desc'    => filter_var($input['desc'] ?? false, FILTER_VALIDATE_BOOL),
            'page'    => (int) $page,
        ];
    }

    private static function dates(mixed $from, mixed $to): array
    {
        foreach (['from' => $from, 'to' => $to] as $field => $value) {
            $valid = is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);

            if (!$valid) {
                self::fail($field, $field === 'from' ? 'Elige desde qué día.' : 'Elige hasta qué día.');
            }
        }

        if ($to < $from) {
            self::fail('to', 'La fecha final no puede ser anterior a la inicial.');
        }

        if (Carbon::parse($from)->diffInDays(Carbon::parse($to)) >= Reports::MAX_DAYS) {
            self::fail('to', 'Elige un periodo de hasta un año.');
        }

        return [$from, $to];
    }

    private static function filters(mixed $input, array $allowed): array
    {
        if (!is_array($input) || array_diff(array_keys($input), $allowed)) {
            self::fail('filters', 'Uno de los filtros no está en la lista.');
        }

        $filters = [];

        foreach ($allowed as $key) {
            $value = $input[$key] ?? null;

            if ($value === null || $value === '') {
                continue;
            }

            $valid = is_string($value) && match ($key) {
                'channel' => isset(self::channels()[$value]),
                'payment' => isset(self::payments()[$value]),
                'status'  => in_array($value, AppointmentStatus::values(), true),
                default   => Str::isUuid($value),
            };

            if (!$valid) {
                self::fail("filters.{$key}", 'Elige un valor de la lista.');
            }

            $filters[$key] = $value;
        }

        return $filters;
    }

    public static function channels(): array
    {
        return Channels::CHANNELS + Channels::SOURCES;
    }

    public static function payments(): array
    {
        return Sales::METHODS + Sales::OTHER_METHODS;
    }

    public static function range(Tenant|string $tenant, string $period, ?string $from = null, ?string $to = null): array
    {
        if ($period === 'today' || $period === '365') {
            $today = now($tenant instanceof Tenant ? $tenant->zone() : $tenant)->startOfDay();
            $to = $today->toDateString();
            $from = $period === 'today' ? $to : $today->copy()->subDays(364)->toDateString();
            $period = 'custom';
        }

        return Reports::range($tenant, $period, $from, $to);
    }

    public function definition(): array
    {
        return $this->query;
    }

    public function period(): array
    {
        return [
            'from'      => $this->range['from']->toDateString(),
            'to'        => $this->range['to']->copy()->subDay()->toDateString(),
            'prev_from' => $this->range['prev_from']->toDateString(),
            'prev_to'   => $this->range['prev_to']->copy()->subDay()->toDateString(),
        ];
    }

    public function run(): array
    {
        return self::limited(function () {
            [$rows, $count, $series] = $this->query['group'] === 'customer' ? $this->customerRows() : $this->groupRows();

            return [
                'rows'     => $this->labelled($rows),
                'totals'   => $this->totals(),
                'previous' => $this->query['compare'] ? $this->previous() : null,
                'count'    => $count,
                'page'     => $this->query['page'],
                'per_page' => self::PAGE,
                'chart'    => $series,
                'range'    => $this->period(),
                'missing'  => $this->missing(),
            ];
        });
    }

    public function allRows(): array
    {
        return self::limited(function () {
            $rows = $this->query['group'] === 'customer' ? $this->fetch($this->order()) : $this->sorted($this->fetch());

            return $this->labelled($rows);
        }, 60);
    }

    public function totals(): array
    {
        return self::limited(function () {
            $row = $this->fetch(null, null, 0, true)[0] ?? [];

            return $this->values((array) $row, true);
        });
    }

    public function previous(): array
    {
        $before = clone $this;
        $before->from = $this->range['prev_from'];
        $before->to = $this->range['prev_to'];

        return $before->totals();
    }

    public static function limited(callable $work, int $seconds = self::TIMEOUT): mixed
    {
        try {
            return DB::transaction(function () use ($work, $seconds) {
                $before = DB::selectOne("select current_setting('statement_timeout') as value")->value;
                DB::statement("select set_config('statement_timeout', ?, true), set_config('jit', 'off', true), set_config('work_mem', '32MB', true)", [($seconds * 1000) . 'ms']);
                $result = $work();
                DB::statement("select set_config('statement_timeout', ?, true)", [$before]);

                return $result;
            });
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '57014') {
                self::fail('period', 'Este reporte tarda demasiado. Elige un periodo más corto o agrega un filtro.');
            }

            throw $e;
        }
    }

    private function missing(): array
    {
        $byPayment = $this->query['group'] === 'payment' || isset($this->query['filters']['payment']);

        return $byPayment && in_array('commission', $this->query['metrics'], true)
            ? ['commission' => 'La comisión no se reparte por medio de pago.']
            : [];
    }

    private function groupRows(): array
    {
        $rows = $this->fetch();
        $sorted = $this->sorted($rows);

        return [array_slice($sorted, ($this->query['page'] - 1) * self::PAGE, self::PAGE), count($rows), $this->chart($rows)];
    }

    private function customerRows(): array
    {
        $rows = $this->fetch($this->order(), self::PAGE, ($this->query['page'] - 1) * self::PAGE);
        $count = $rows ? (int) $rows[0]->rows_count : 0;
        $top = $this->fetch($this->order($this->query['metric'], true), self::CHART_BARS);

        return [$rows, $count, $this->chart($top)];
    }

    private function number(object $row, string $metric): float
    {
        $value = $this->values((array) $row)[$metric] ?? null;

        return $value === null ? -INF : (float) $value;
    }

    private function sorted(array $rows): array
    {
        $timed = in_array($this->query['group'], self::TIME_GROUPS, true);
        $sort = $this->query['sort'] ?? ($timed ? 'label' : $this->query['metric']);
        $desc = $this->query['sort'] ? $this->query['desc'] : !$timed;
        $labels = $sort === 'label' && !$timed ? $this->labels(array_column($rows, 'k')) : [];

        usort($rows, function (object $a, object $b) use ($sort, $desc, $timed, $labels) {
            $order = match (true) {
                $sort !== 'label' => $this->number($a, $sort) <=> $this->number($b, $sort),
                $timed            => strcmp($a->k, $b->k),
                default           => strcasecmp(Str::ascii($labels[$a->k] ?? ''), Str::ascii($labels[$b->k] ?? '')),
            };

            return ($desc ? -$order : $order) ?: strcmp($a->k, $b->k);
        });

        return $rows;
    }

    private function order(?string $sort = null, ?bool $desc = null): string
    {
        $sort ??= $this->query['sort'] ?? $this->query['metric'];
        $desc ??= $this->query['sort'] ? $this->query['desc'] : true;
        $direction = $desc ? 'DESC NULLS LAST' : 'ASC NULLS FIRST';

        return match ($sort) {
            'label'        => "lower(c.first_name) {$direction}, lower(c.last_name) {$direction}, g.k",
            'sales'        => "g.sales {$direction}, g.k",
            'completed'    => "g.completed {$direction}, g.k",
            'ticket'       => "g.sold / nullif(g.tickets, 0) {$direction}, g.k",
            'no_show'      => "g.no_show {$direction}, g.k",
            'no_show_rate' => "g.no_show::numeric / nullif(g.total, 0) {$direction}, g.k",
            'customers'    => "g.customers {$direction}, g.k",
            'new_customers' => "g.new_customers {$direction}, g.k",
            'commission'   => "g.commission {$direction}, g.k",
            default        => 'g.k',
        };
    }

    private function values(array $row, bool $total = false): array
    {
        $sold = (float) ($row['sold'] ?? 0);
        $tickets = (int) ($row['tickets'] ?? 0);
        $appointments = (int) ($row['total'] ?? 0);
        $absent = array_keys($this->missing());
        $values = [];

        foreach ($this->query['metrics'] as $metric) {
            $values[$metric] = in_array($metric, $absent, true) ? null : match ($metric) {
                'sales', 'commission' => number_format((float) ($row[$metric] ?? 0), 2, '.', ''),
                'ticket'              => $tickets > 0 ? number_format($sold / $tickets, 2, '.', '') : null,
                'no_show_rate'        => $appointments > 0 ? (string) (int) round((int) ($row['no_show'] ?? 0) * 100 / $appointments) : ($total ? '0' : null),
                default               => (string) (int) ($row[$metric] ?? 0),
            };
        }

        return $values;
    }

    private function labelled(array $rows): array
    {
        $labels = $this->labels(array_column($rows, 'k'));

        return array_map(fn (object $row) => [
            'key'    => $row->k,
            'label'  => $labels[$row->k] ?? 'Sin dato',
            'values' => $this->values((array) $row),
        ], $rows);
    }

    private function chart(array $rows): array
    {
        $metric = $this->query['metric'];

        if (in_array($this->query['group'], self::TIME_GROUPS, true)) {
            $byKey = collect($rows)->keyBy('k');
            $keys = $this->timeKeys(array_column($rows, 'k'));
            $labels = $this->labels($keys);

            return array_map(fn (string $key) => [
                'key'   => $key,
                'label' => $labels[$key],
                'value' => $this->values((array) ($byKey[$key] ?? new \stdClass()))[$metric],
            ], $keys);
        }

        usort($rows, fn (object $a, object $b) => ($this->number($b, $metric) <=> $this->number($a, $metric)) ?: strcmp($a->k, $b->k));
        $top = array_slice($rows, 0, self::CHART_BARS);
        $labels = $this->labels(array_column($top, 'k'));

        return array_map(fn (object $row) => ['key' => $row->k, 'label' => $labels[$row->k] ?? 'Sin dato', 'value' => $this->values((array) $row)[$metric]], $top);
    }

    private function timeKeys(array $present): array
    {
        $group = $this->query['group'];

        if ($group === 'weekday') {
            return ['1', '2', '3', '4', '5', '6', '7'];
        }

        if ($group === 'hour') {
            return $present ? array_map(fn (int $hour) => sprintf('%02d', $hour), range((int) min($present), (int) max($present))) : [];
        }

        $keys = [];

        for ($day = $this->from->copy(); $day->lt($this->to); $day->addDay()) {
            $keys[] = match ($group) {
                'week'  => $day->copy()->startOfWeek(Carbon::MONDAY)->toDateString(),
                'month' => $day->format('Y-m'),
                default => $day->toDateString(),
            };
        }

        return array_values(array_unique($keys));
    }

    public function labels(array $keys): array
    {
        $keys = array_values(array_unique(array_map('strval', $keys)));
        $ids = array_values(array_filter($keys, fn (string $key) => Str::isUuid($key)));
        $vocab = $this->tenant->vocabulary();
        $years = $this->from->year !== $this->to->copy()->subSecond()->year;
        $date = fn (string $key, bool $year) => Carbon::parse($key)->locale('es')->isoFormat($year ? 'D [de] MMMM [de] YYYY' : 'D [de] MMMM');

        $found = match ($this->query['group']) {
            'day'     => fn (string $key) => $date($key, $years),
            'week'    => fn (string $key) => 'Semana del ' . $date($key, $years),
            'month'   => fn (string $key) => Str::ucfirst(Carbon::parse("{$key}-01")->locale('es')->isoFormat('MMMM [de] YYYY')),
            'hour'    => fn (string $key) => "{$key}:00",
            'weekday' => fn (string $key) => self::WEEKDAYS[(int) $key] ?? $key,
            'payment' => fn (string $key) => $key === 'none' ? 'Sin cobro registrado' : (self::payments()[$key] ?? Str::ucfirst($key)),
            'channel' => fn (string $key) => $key === 'none' ? 'Venta sin cita' : (self::channels()[$key] ?? Str::ucfirst($key)),
            default   => null,
        };

        if ($found) {
            return array_combine($keys, array_map($found, $keys));
        }

        [$names, $none] = match ($this->query['group']) {
            'service'      => [fn (array $chunk) => DB::table('services')->where('tenant_id', $this->tenant->id)->whereIn('id', $chunk)->pluck('name', 'id')->all(), 'Productos, paquetes y otros'],
            'professional' => [fn (array $chunk) => DB::table('professionals')->where('tenant_id', $this->tenant->id)->whereIn('id', $chunk)->pluck('display_name', 'id')->all(), 'Sin ' . Str::lower($vocab['pro'] ?? 'profesional') . ' (productos y otros)'],
            default        => [fn (array $chunk) => DB::table('customers')->where('tenant_id', $this->tenant->id)->whereIn('id', $chunk)->get(['id', 'code', 'first_name', 'last_name'])
                ->mapWithKeys(fn (object $row) => [$row->id => $this->names ? Person::name($row) : $row->code])->all(), 'Venta sin ' . Str::lower($vocab['client'] ?? 'cliente')],
        };
        $labels = ['none' => $none];

        foreach (array_chunk($ids, 1000) as $chunk) {
            $labels += $names($chunk);
        }

        return $labels;
    }

    private function needs(string ...$metrics): bool
    {
        return (bool) array_intersect($metrics, $this->query['metrics']);
    }

    private function fetch(?string $order = null, ?int $limit = null, int $offset = 0, bool $whole = false): array
    {
        $columns = ['sales' => 'numeric', 'sold' => 'numeric', 'tickets' => 'bigint', 'total' => 'bigint', 'completed' => 'bigint', 'no_show' => 'bigint', 'customers' => 'bigint', 'new_customers' => 'bigint', 'commission' => 'numeric'];
        $parts = [];

        if ($this->needs('sales')) {
            $parts[] = [$this->paymentSource($whole), ['sales' => 'sum(%amount%)']];
        }

        if ($this->needs('ticket')) {
            $parts[] = [$this->saleSource($whole), ['sold' => 'sum(%amount%)', 'tickets' => 'count(DISTINCT s.id)']];
        }

        if ($this->needs(...self::APPOINTMENT_METRICS)) {
            $parts[] = [$this->appointmentSource($this->needs('new_customers')), array_filter([
                'total'         => 'count(DISTINCT a.id)',
                'completed'     => "count(DISTINCT a.id) FILTER (WHERE a.status = 'completed')",
                'no_show'       => "count(DISTINCT a.id) FILTER (WHERE a.status = 'no_show')",
                'customers'     => $this->needs('customers') ? "count(DISTINCT a.customer_id) FILTER (WHERE a.status = 'completed')" : null,
                'new_customers' => $this->needs('new_customers') ? 'count(DISTINCT a.customer_id) FILTER (WHERE f.id IS NOT NULL)' : null,
            ])];
        }

        if ($this->needs('commission') && !$this->missing()) {
            $parts[] = [$this->commissionSource(), ['commission' => 'sum(ce.amount)']];
        }

        if (!$parts) {
            return [];
        }

        $unions = [];
        $bindings = [];

        foreach ($parts as [$source, $aggregates]) {
            $key = $whole ? "'all'::text" : "coalesce({$source['group']}, 'none')";
            $select = array_map(function (string $column, string $type) use ($aggregates, $source) {
                $expression = isset($aggregates[$column]) ? str_replace('%amount%', $source['amount'], $aggregates[$column]) : '0';

                return "coalesce({$expression}, 0)::{$type} AS {$column}";
            }, array_keys($columns), $columns);
            $unions[] = "SELECT {$key} AS k, " . implode(', ', $select) . " FROM {$source['from']} WHERE {$source['where']}" . ($whole ? '' : ' GROUP BY 1');
            array_push($bindings, ...$source['bindings']);
        }

        $sums = implode(', ', array_map(fn (string $column) => "sum({$column}) AS {$column}", array_keys($columns)));
        $sql = "SELECT g.*, count(*) OVER () AS rows_count FROM (SELECT k, {$sums} FROM (" . implode(' UNION ALL ', $unions) . ') u GROUP BY k) g';

        if ($this->query['group'] === 'customer' && $order !== null) {
            $sql .= ' LEFT JOIN customers c ON c.id::text = g.k';
        }

        if (!$whole) {
            $sql .= ' WHERE ' . implode(' OR ', array_map(fn (string $column) => "g.{$column} <> 0", $this->visibleColumns()));
        }

        $sql .= $order !== null ? " ORDER BY {$order}" : '';
        $sql .= $limit !== null ? ' LIMIT ' . $limit . ' OFFSET ' . $offset : '';

        return DB::select($sql, $bindings);
    }

    private function visibleColumns(): array
    {
        return array_values(array_unique(array_merge(...array_map(fn (string $metric) => match ($metric) {
            'ticket'       => ['tickets'],
            'no_show_rate' => ['no_show'],
            default        => [$metric],
        }, $this->query['metrics']))));
    }

    private function iso(Carbon $date): string
    {
        return $date->copy()->utc()->toIso8601String();
    }

    private function timeKey(string $column): ?string
    {
        $local = "({$column} AT TIME ZONE '{$this->zone}')";

        return match ($this->query['group']) {
            'day'     => "to_char({$local}, 'YYYY-MM-DD')",
            'week'    => "to_char(date_trunc('week', {$local}), 'YYYY-MM-DD')",
            'month'   => "to_char({$local}, 'YYYY-MM')",
            'hour'    => "to_char({$local}, 'HH24')",
            'weekday' => "to_char({$local}, 'ID')",
            default   => null,
        };
    }

    private function groupKey(string $time, array $dimensions): string
    {
        return $this->timeKey($time) ?? $dimensions[$this->query['group']];
    }

    private function dimensionFilters(array $dimensions, array &$bindings, array $only): string
    {
        $where = '';
        $filters = $this->query['filters'];

        foreach (['professional_id' => 'professional', 'service_id' => 'service', 'channel' => 'channel', 'status' => 'status'] as $filter => $dimension) {
            if (isset($filters[$filter]) && in_array($filter, $only, true)) {
                $where .= " AND {$dimensions[$dimension]} = ?";
                $bindings[] = $filters[$filter];
            }
        }

        if (isset($filters['category_id'])) {
            $where .= " AND {$dimensions['service']} IN (SELECT sc.id::text FROM services sc WHERE sc.tenant_id = ? AND sc.category_id = ?)";
            array_push($bindings, $this->tenant->id, $filters['category_id']);
        }

        return $where;
    }

    private function appointmentSource(bool $first = false): array
    {
        $filters = $this->query['filters'];
        $dimensions = [
            'service'      => 'a.service_id::text',
            'professional' => 'a.professional_id::text',
            'channel'      => 'coalesce(a.channel, a.source)::text',
            'customer'     => 'a.customer_id::text',
            'payment'      => 'pm.method::text',
            'status'       => 'a.status::text',
        ];
        $from = 'appointments a';
        $bindings = [];

        if ($first) {
            $from .= " LEFT JOIN (SELECT DISTINCT ON (x.customer_id) x.id FROM appointments x WHERE x.tenant_id = ? AND x.status = 'completed' AND x.customer_id IS NOT NULL ORDER BY x.customer_id, x.starts_at, x.id) f ON f.id = a.id";
            $bindings[] = $this->tenant->id;
        }

        if ($this->query['group'] === 'payment' || isset($filters['payment'])) {
            $from .= " LEFT JOIN (SELECT DISTINCT coalesce(pi.appointment_id, ps.appointment_id, pp.appointment_id) AS appointment_id, pp.method FROM payments pp"
                . ' LEFT JOIN sales ps ON ps.id = pp.sale_id LEFT JOIN sale_items pi ON pi.sale_id = pp.sale_id AND pi.tenant_id = pp.tenant_id AND pi.appointment_id IS NOT NULL'
                . " WHERE pp.tenant_id = ? AND pp.status = 'confirmed' AND pp.amount > 0 AND pp.currency = ?) pm ON pm.appointment_id = a.id";
            array_push($bindings, $this->tenant->id, $this->currency);
        }

        $where = 'a.tenant_id = ? AND a.starts_at >= ? AND a.starts_at < ?';
        array_push($bindings, $this->tenant->id, $this->iso($this->from), $this->iso($this->to));

        if (isset($filters['branch_id'])) {
            $where .= ' AND a.branch_id = ?';
            $bindings[] = $filters['branch_id'];
        }

        foreach (['professional_id' => 'a.professional_id', 'service_id' => 'a.service_id'] as $filter => $column) {
            if (isset($filters[$filter])) {
                $where .= " AND {$column} = ?";
                $bindings[] = $filters[$filter];
            }
        }

        $where .= $this->dimensionFilters($dimensions, $bindings, ['channel', 'status']);

        if (isset($filters['payment'])) {
            $where .= ' AND pm.method = ?';
            $bindings[] = $filters['payment'];
        }

        return ['from' => $from, 'where' => $where, 'bindings' => $bindings, 'group' => $this->groupKey('a.starts_at', $dimensions), 'amount' => '0', 'id' => 'a.id'];
    }

    private function byItems(bool $whole = false): bool
    {
        return (!$whole && in_array($this->query['group'], ['service', 'professional', 'channel'], true))
            || array_intersect(['professional_id', 'service_id', 'category_id', 'channel', 'status'], array_keys($this->query['filters']));
    }

    private function moneyDimensions(string $customer, string $payment): array
    {
        return [
            'service'      => "(CASE WHEN it.item_type = 'service' THEN coalesce(ia.service_id, it.reference_id) END)::text",
            'professional' => "(CASE WHEN it.item_type = 'service' THEN coalesce(it.professional_id, ia.professional_id) END)::text",
            'channel'      => 'coalesce(a.channel, a.source)::text',
            'customer'     => $customer,
            'payment'      => $payment,
            'status'       => 'a.status::text',
        ];
    }

    private function itemJoin(string $saleId, string $appointment, string $sales, array $salesBindings, array &$bindings): string
    {
        array_push($bindings, $this->tenant->id, ...$salesBindings);

        return ' LEFT JOIN (SELECT i.id, i.sale_id, i.item_type, i.reference_id, i.professional_id, i.appointment_id, i.total,'
            . ' sum(i.total) OVER (PARTITION BY i.sale_id) AS lines, sum(i.total) OVER (PARTITION BY i.sale_id ORDER BY i.position, i.id) AS cum'
            . " FROM sale_items i WHERE i.tenant_id = ? AND i.total > 0 AND i.sale_id IN ({$sales})) it ON it.sale_id = {$saleId}"
            . ' LEFT JOIN appointments ia ON ia.id = it.appointment_id'
            . " LEFT JOIN appointments a ON a.id = {$appointment}";
    }

    private function paymentSource(bool $whole = false): array
    {
        $filters = $this->query['filters'];
        $date = 'coalesce(p.confirmed_at, p.created_at)';
        $window = [$this->tenant->id, $this->iso($this->from), $this->iso($this->to)];
        $dimensions = $this->moneyDimensions('coalesce(s.customer_id, p.customer_id)::text', 'p.method::text');
        $from = 'payments p LEFT JOIN sales s ON s.id = p.sale_id';
        $bindings = [];
        $amount = 'p.amount';

        if ($this->byItems($whole)) {
            $from .= $this->itemJoin('p.sale_id', 'coalesce(it.appointment_id, s.appointment_id, p.appointment_id)', 'SELECT q.sale_id FROM payments q WHERE q.tenant_id = ? AND coalesce(q.confirmed_at, q.created_at) >= ? AND coalesce(q.confirmed_at, q.created_at) < ?', $window, $bindings);
            $amount = '(CASE WHEN it.id IS NULL THEN p.amount ELSE round(p.amount * it.cum / it.lines, 2) - round(p.amount * (it.cum - it.total) / it.lines, 2) END)';
        }

        $where = "p.tenant_id = ? AND {$date} >= ? AND {$date} < ? AND p.status IN ('confirmed', 'refunded') AND p.currency = ?";
        array_push($bindings, ...$window, ...[$this->currency]);

        foreach (['branch_id' => 'p.branch_id', 'payment' => 'p.method'] as $filter => $column) {
            if (isset($filters[$filter])) {
                $where .= " AND {$column} = ?";
                $bindings[] = $filters[$filter];
            }
        }

        $where .= $this->dimensionFilters($dimensions, $bindings, ['professional_id', 'service_id', 'channel', 'status']);

        return ['from' => $from, 'where' => $where, 'bindings' => $bindings, 'group' => $whole ? 'NULL' : $this->groupKey($date, $dimensions), 'amount' => $amount, 'id' => 'p.id'];
    }

    private function saleSource(bool $whole): array
    {
        $filters = $this->query['filters'];
        $date = 'coalesce(s.paid_at, s.created_at)';
        $window = [$this->tenant->id, $this->iso($this->from), $this->iso($this->to)];
        $inside = 'SELECT q.id FROM sales q WHERE q.tenant_id = ? AND coalesce(q.paid_at, q.created_at) >= ? AND coalesce(q.paid_at, q.created_at) < ?';
        $dimensions = $this->moneyDimensions('s.customer_id::text', 'pm.method::text');
        $from = 'sales s';
        $bindings = [];
        $amount = 's.total';

        if (($this->query['group'] === 'payment' && !$whole) || isset($filters['payment'])) {
            $from .= " JOIN (SELECT pp.sale_id, pp.method, sum(pp.amount) AS amount FROM payments pp WHERE pp.tenant_id = ? AND pp.status IN ('confirmed', 'refunded') AND pp.sale_id IN ({$inside}) GROUP BY pp.sale_id, pp.method HAVING sum(pp.amount) > 0) pm ON pm.sale_id = s.id";
            array_push($bindings, $this->tenant->id, ...$window);
            $amount = 'pm.amount';
        }

        if ($this->byItems($whole)) {
            $from .= $this->itemJoin('s.id', 'coalesce(it.appointment_id, s.appointment_id)', $inside, $window, $bindings);
            $amount = "({$amount} * coalesce(it.total / it.lines, 1))";
        }

        $where = "s.tenant_id = ? AND {$date} >= ? AND {$date} < ? AND s.status IN ('" . implode("', '", Reports::PAID) . "') AND s.currency = ?";
        array_push($bindings, ...$window, ...[$this->currency]);

        foreach (['branch_id' => 's.branch_id', 'payment' => 'pm.method'] as $filter => $column) {
            if (isset($filters[$filter])) {
                $where .= " AND {$column} = ?";
                $bindings[] = $filters[$filter];
            }
        }

        $where .= $this->dimensionFilters($dimensions, $bindings, ['professional_id', 'service_id', 'channel', 'status']);

        return ['from' => $from, 'where' => $where, 'bindings' => $bindings, 'group' => $whole ? 'NULL' : $this->groupKey($date, $dimensions), 'amount' => $amount, 'id' => 's.id'];
    }

    private function commissionSource(): array
    {
        $filters = $this->query['filters'];
        $dimensions = [
            'service'      => "coalesce(pu.service_id, CASE WHEN it.item_type = 'service' THEN coalesce(ia.service_id, it.reference_id) END)::text",
            'professional' => 'ce.professional_id::text',
            'channel'      => 'coalesce(a.channel, a.source)::text',
            'customer'     => 'coalesce(s.customer_id, cp.customer_id)::text',
            'payment'      => 'NULL::text',
            'status'       => 'a.status::text',
        ];
        $from = 'commission_entries ce LEFT JOIN sales s ON s.id = ce.sale_id'
            . ' LEFT JOIN sale_items it ON it.id = ce.sale_item_id'
            . ' LEFT JOIN package_usages pu ON pu.id = ce.package_usage_id'
            . ' LEFT JOIN customer_packages cp ON cp.id = pu.customer_package_id'
            . ' LEFT JOIN appointments ia ON ia.id = it.appointment_id'
            . ' LEFT JOIN appointments a ON a.id = coalesce(it.appointment_id, s.appointment_id, pu.appointment_id)';
        $where = 'ce.tenant_id = ? AND ce.earned_at >= ? AND ce.earned_at < ?';
        $bindings = [$this->tenant->id, $this->iso($this->from), $this->iso($this->to)];

        foreach (['branch_id' => 'ce.branch_id', 'professional_id' => 'ce.professional_id'] as $filter => $column) {
            if (isset($filters[$filter])) {
                $where .= " AND {$column} = ?";
                $bindings[] = $filters[$filter];
            }
        }

        $where .= $this->dimensionFilters($dimensions, $bindings, ['service_id', 'channel', 'status']);

        return ['from' => $from, 'where' => $where, 'bindings' => $bindings, 'group' => $this->groupKey('ce.earned_at', $dimensions), 'amount' => 'ce.amount', 'id' => 'ce.id'];
    }

    public function checkKey(string $key): string
    {
        $valid = $key === 'none' || match ($this->query['group']) {
            'day', 'week'        => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $key),
            'month'              => (bool) preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $key),
            'hour'               => (bool) preg_match('/^([01]\d|2[0-3])$/', $key),
            'weekday'            => (bool) preg_match('/^[1-7]$/', $key),
            'payment', 'channel' => (bool) preg_match('/^[a-z0-9_-]{1,30}$/', $key),
            default              => Str::isUuid($key),
        };

        return $valid ? $key : self::fail('key', 'Esa fila no es de este reporte.');
    }

    public function detailKinds(): array
    {
        return array_values(array_filter([
            $this->needs(...self::APPOINTMENT_METRICS) ? 'appointment' : null,
            $this->needs('sales', 'ticket') ? 'payment' : null,
            $this->needs('commission') && !$this->missing() ? 'commission' : null,
        ]));
    }

    public static function detailKind(string $metric): string
    {
        return match ($metric) {
            'sales', 'ticket' => 'payment',
            'commission'      => 'commission',
            default           => 'appointment',
        };
    }

    private function detailSource(string $kind): array
    {
        if ($kind !== 'appointment') {
            $source = $kind === 'payment' ? $this->paymentSource() : $this->commissionSource();

            return $source + ['date' => $kind === 'payment' ? 'coalesce(p.confirmed_at, p.created_at)' : 'ce.earned_at'];
        }

        $first = $this->query['metrics'] === ['new_customers'];
        $source = $this->appointmentSource($first);

        if ($first) {
            $source['where'] .= ' AND f.id IS NOT NULL';
        } elseif (!$this->needs('no_show_rate')) {
            $statuses = array_filter([$this->needs('completed', 'customers', 'new_customers') ? "'completed'" : null, $this->needs('no_show') ? "'no_show'" : null]);
            $source['where'] .= ' AND a.status IN (' . implode(', ', $statuses) . ')';
        }

        return $source + ['date' => 'a.starts_at'];
    }

    public function detailSummary(string $kind, ?string $key = null): array
    {
        $source = $this->detailSource($kind);
        $where = $source['where'];
        $bindings = $source['bindings'];

        if ($key !== null) {
            $where .= " AND coalesce({$source['group']}, 'none') = ?";
            $bindings[] = $this->checkKey($key);
        }

        $row = DB::selectOne("SELECT count(DISTINCT {$source['id']}) AS total, coalesce(sum({$source['amount']}), 0) AS amount FROM {$source['from']} WHERE {$where}", $bindings);

        return ['count' => (int) $row->total, 'amount' => $kind === 'appointment' ? null : number_format((float) $row->amount, 2, '.', '')];
    }

    public function detail(string $kind, ?string $key = null, ?array $after = null, int $limit = self::PAGE): array
    {
        $source = $this->detailSource($kind);
        $where = $source['where'];
        $bindings = $source['bindings'];

        if ($key !== null) {
            $where .= " AND coalesce({$source['group']}, 'none') = ?";
            $bindings[] = $this->checkKey($key);
        }

        if ($after) {
            $where .= " AND ({$source['date']}, {$source['id']}) < (?::timestamptz, ?::uuid)";
            array_push($bindings, $after[0], $after[1]);
        }

        $page = "SELECT {$source['id']} AS id, {$source['date']} AS at, sum({$source['amount']}) AS amount FROM {$source['from']} WHERE {$where} GROUP BY 1, 2 ORDER BY 2 DESC, 1 DESC LIMIT {$limit}";
        $concept = "(SELECT string_agg(si.description, ', ' ORDER BY si.position, si.id) FROM sale_items si WHERE si.sale_id = s.id AND si.tenant_id = s.tenant_id)";
        $staff = "(SELECT string_agg(DISTINCT sp.display_name, ', ') FROM sale_items si LEFT JOIN appointments sa ON sa.id = si.appointment_id JOIN professionals sp ON sp.id = coalesce(si.professional_id, sa.professional_id) WHERE si.sale_id = s.id AND si.tenant_id = s.tenant_id)";
        $moment = "to_char(d.at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS at";
        $customer = 'c.code AS customer_code, c.first_name, c.last_name';

        $sql = match ($kind) {
            'appointment' => "SELECT d.id, {$moment}, NULL AS amount, a.code, a.id AS target_id, a.status, NULL AS method, coalesce(a.channel, a.source) AS channel, sv.name AS concept, pr.display_name AS professional, b.name AS branch, {$customer}
                FROM ({$page}) d JOIN appointments a ON a.id = d.id LEFT JOIN customers c ON c.id = a.customer_id LEFT JOIN services sv ON sv.id = a.service_id LEFT JOIN professionals pr ON pr.id = a.professional_id LEFT JOIN branches b ON b.id = a.branch_id",
            'payment' => "SELECT d.id, {$moment}, d.amount, s.code, s.id AS target_id, NULL AS status, p.method, coalesce(a.channel, a.source) AS channel, {$concept} AS concept, {$staff} AS professional, b.name AS branch, {$customer}
                FROM ({$page}) d JOIN payments p ON p.id = d.id LEFT JOIN sales s ON s.id = p.sale_id LEFT JOIN appointments a ON a.id = coalesce(s.appointment_id, p.appointment_id) LEFT JOIN customers c ON c.id = coalesce(s.customer_id, p.customer_id) LEFT JOIN branches b ON b.id = p.branch_id",
            default => "SELECT d.id, {$moment}, d.amount, s.code, s.id AS target_id, NULL AS status, NULL AS method, NULL AS channel, ce.description AS concept, pr.display_name AS professional, b.name AS branch, {$customer}
                FROM ({$page}) d JOIN commission_entries ce ON ce.id = d.id LEFT JOIN sales s ON s.id = ce.sale_id LEFT JOIN customers c ON c.id = s.customer_id LEFT JOIN professionals pr ON pr.id = ce.professional_id LEFT JOIN branches b ON b.id = ce.branch_id",
        };

        return array_map(fn (object $row) => [
            'type'         => $kind,
            'id'           => $row->id,
            'at'           => $row->at,
            'code'         => $row->code,
            'customer'     => $row->customer_code === null ? null : ($this->names ? Person::name($row) : $row->customer_code),
            'concept'      => $row->concept,
            'professional' => $row->professional,
            'branch'       => $row->branch,
            'channel'      => $row->channel === null ? null : (self::channels()[$row->channel] ?? Str::ucfirst($row->channel)),
            'method'       => $row->method === null ? null : (self::payments()[$row->method] ?? Str::ucfirst($row->method)),
            'status'       => $row->status,
            'status_label' => $row->status === null ? null : (AppointmentStatus::tryFrom($row->status)?->label() ?? $row->status),
            'amount'       => $row->amount === null ? null : number_format((float) $row->amount, 2, '.', ''),
            'href'         => $row->target_id === null ? null : ($kind === 'appointment' ? "/agenda?cita={$row->target_id}" : "/sales?venta={$row->target_id}"),
        ], DB::select("{$sql} ORDER BY d.at DESC, d.id DESC", $bindings));
    }
}
