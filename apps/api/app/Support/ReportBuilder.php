<?php

namespace App\Support;

use App\Enums\AppointmentStatus;
use App\Models\Professional;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ReportBuilder
{
    public const MODULE = 'reports_adv';

    public const CACHE_SECONDS = 300;

    public const LOCKED = 'Armar tus propios reportes viene con el módulo Analítica avanzada. Puedes usar los reportes listos de ventas y citas.';

    public const PRESETS = [
        'sales_day'     => ['label' => 'Ventas por día', 'group' => 'day', 'metrics' => ['sales', 'completed', 'ticket', 'no_show'], 'free' => true],
        'services'      => ['label' => 'Servicios que más venden', 'group' => 'service', 'metrics' => ['sales', 'completed', 'ticket', 'customers'], 'free' => false],
        'team'          => ['label' => 'Equipo y comisiones', 'group' => 'professional', 'metrics' => ['sales', 'completed', 'no_show', 'commission'], 'free' => false],
        'no_show_hour'  => ['label' => 'Faltas por hora', 'group' => 'hour', 'metrics' => ['no_show', 'no_show_rate', 'completed', 'customers'], 'free' => true],
        'channels'      => ['label' => 'De dónde llegan', 'group' => 'channel', 'metrics' => ['customers', 'new_customers', 'completed', 'sales'], 'free' => false],
        'customers'     => ['label' => 'Mejores {clients}', 'group' => 'customer', 'metrics' => ['sales', 'completed', 'ticket', 'no_show'], 'free' => false],
        'new_customers' => ['label' => '{Clients}: primera vez por mes', 'group' => 'month', 'metrics' => ['new_customers', 'customers', 'completed', 'sales'], 'period' => '365', 'free' => false],
        'payments'      => ['label' => 'Medios de pago', 'group' => 'payment', 'metrics' => ['sales', 'ticket', 'completed', 'customers'], 'free' => true],
        'busy_days'     => ['label' => 'Días más llenos', 'group' => 'weekday', 'metrics' => ['completed', 'customers', 'no_show', 'sales'], 'free' => true],
    ];

    public static function tenantOf(User $user): Tenant
    {
        $tenant = $user->tenant;
        abort_unless($tenant instanceof Tenant, 403);

        return $tenant;
    }

    public static function scope(User $user): array
    {
        abort_unless($user->allows('reports.view') || $user->allows('reports.own'), 403, 'Tu cuenta no tiene permiso para ver reportes.');

        $own = !$user->allows('reports.view') || Access::scopeOf($user) === 'own';
        $professional = $own ? Professional::where('tenant_id', $user->tenant_id)->where('user_id', $user->id)->value('id') : null;
        Access::outOfScopeIf($own && !$professional, 'Tu cuenta no está ligada a un profesional: no hay números propios que mostrar.');

        return [
            'own'             => $own,
            'professional_id' => $professional,
            'branch_id'       => $own ? null : Access::ownBranchLimit($user),
            'money'           => $user->allows('reports.money') || ($own && $user->allows('reports.own')),
            'names'           => $own || $user->allows('customers.view'),
        ];
    }

    public static function metrics(User $user, array $scope): array
    {
        $tenant = self::tenantOf($user);

        return array_filter(ReportQuery::METRICS, fn (array $metric, string $key) => (!in_array($key, ReportQuery::MONEY, true) || $scope['money'])
            && ($key !== 'commission' || Commissions::enabled($tenant)), ARRAY_FILTER_USE_BOTH);
    }

    public static function resolve(User $user, array $input): array
    {
        $query = ReportQuery::normalize($input);
        $scope = self::scope($user);

        if (!self::tenantOf($user)->hasModule(self::MODULE)) {
            abort_unless(self::isFree($query), 403, self::LOCKED);
            $query['compare'] = false;
        }

        $allowed = self::metrics($user, $scope);
        $query['metrics'] = array_values(array_filter($query['metrics'], fn (string $metric) => isset($allowed[$metric])));
        abort_unless($query['metrics'] !== [], 403, 'Tu cuenta no tiene permiso para ver los montos de este reporte.');
        $query['metric'] = in_array($query['metric'], $query['metrics'], true) ? $query['metric'] : $query['metrics'][0];
        $query['sort'] = $query['sort'] === 'label' || in_array($query['sort'], $query['metrics'], true) ? $query['sort'] : null;

        if ($scope['own']) {
            $query['filters']['professional_id'] = $scope['professional_id'];
        }

        if ($scope['branch_id']) {
            $asked = $query['filters']['branch_id'] ?? null;
            $query['filters']['branch_id'] = Access::worksInBranch($user, $asked) ? $asked : $scope['branch_id'];
        }

        ksort($query['filters']);

        return $query;
    }

    private static function isFree(array $query): bool
    {
        if (array_diff(array_keys($query['filters']), ['branch_id'])) {
            return false;
        }

        foreach (self::PRESETS as $preset) {
            if ($preset['free'] && $preset['group'] === $query['group'] && !array_diff($query['metrics'], $preset['metrics'])) {
                return true;
            }
        }

        return false;
    }

    public static function query(User $user, array $input, bool $export = false): ReportQuery
    {
        $query = self::resolve($user, $input);
        $names = self::scope($user)['names'] && (!$export || $user->allows('customers.export'));

        return new ReportQuery(self::tenantOf($user), $query, $names);
    }

    public static function run(User $user, array $input): array
    {
        $query = self::query($user, $input);
        $names = self::scope($user)['names'];
        $key = TenantKeys::for((string) self::tenantOf($user)->id, 'report-query', $user->id, hash('sha256', (string) json_encode([$query->definition(), $query->period(), $names])));

        return Cache::remember($key, self::CACHE_SECONDS, fn () => $query->run()) + ['query' => $query->definition()];
    }

    public static function rows(User $user, array $input, string $key, ?string $cursor): array
    {
        $definition = self::resolve($user, $input);
        $metric = $definition['metric'];
        $query = self::query($user, array_merge($definition, ['metrics' => [$metric], 'sort' => null]));
        $kind = ReportQuery::detailKind($metric);
        $after = self::cursor($cursor);

        return ReportQuery::limited(function () use ($query, $kind, $key, $after) {
            $items = $query->detail($kind, $key, $after, ReportQuery::PAGE + 1);
            $more = count($items) > ReportQuery::PAGE;
            $items = array_slice($items, 0, ReportQuery::PAGE);
            $last = end($items);

            return [
                'kind'        => $kind,
                'items'       => $items,
                'next_cursor' => $more && $last ? rtrim(strtr(base64_encode($last['at'] . '|' . $last['id']), '+/', '-_'), '=') : null,
                'summary'     => $after ? null : $query->detailSummary($kind, $key),
            ];
        });
    }

    private static function cursor(?string $cursor): ?array
    {
        if ($cursor === null || $cursor === '') {
            return null;
        }

        $parts = explode('|', (string) base64_decode(strtr($cursor, '-_', '+/'), true));

        if (count($parts) !== 2 || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/', $parts[0]) || !Str::isUuid($parts[1])) {
            ReportQuery::fail('cursor', 'Vuelve a abrir la fila para seguir viendo.');
        }

        return $parts;
    }

    public static function groupLabel(Tenant $tenant, string $group): string
    {
        $vocab = $tenant->vocabulary();

        return match ($group) {
            'day'          => 'Día',
            'week'         => 'Semana',
            'month'        => 'Mes',
            'hour'         => 'Hora',
            'weekday'      => 'Día de la semana',
            'service'      => 'Servicio',
            'professional' => Str::ucfirst($vocab['pro'] ?? 'Profesional'),
            'payment'      => 'Medio de pago',
            'channel'      => 'Canal',
            default        => Str::ucfirst($vocab['client'] ?? 'Cliente'),
        };
    }

    public static function metricLabel(Tenant $tenant, string $metric): string
    {
        return $metric === 'customers' ? Str::ucfirst($tenant->vocabulary()['clients'] ?? 'Clientes') : ReportQuery::METRICS[$metric]['label'];
    }

    private static function hint(string $metric): string
    {
        return match ($metric) {
            'sales'         => 'Lo cobrado menos lo devuelto, por fecha de cobro.',
            'completed'     => 'Citas atendidas, por fecha de la cita.',
            'ticket'        => 'El total vendido entre el número de ventas cobradas.',
            'no_show'       => 'Citas a las que no asistieron.',
            'no_show_rate'  => 'Faltas entre todas las citas del periodo.',
            'customers'     => 'Personas distintas atendidas. El total no es la suma de las filas: quien vino varias veces cuenta una.',
            'new_customers' => 'Su primera cita atendida cae en el periodo.',
            default         => 'Comisiones ganadas en el periodo, menos las devueltas.',
        };
    }

    public static function presets(User $user): array
    {
        $tenant = self::tenantOf($user);
        $vocab = $tenant->vocabulary();
        $words = ['{clients}' => Str::lower($vocab['clients'] ?? 'clientes'), '{Clients}' => Str::ucfirst($vocab['clients'] ?? 'Clientes')];
        $metrics = self::metrics($user, self::scope($user));
        $advanced = $tenant->hasModule(self::MODULE);

        return collect(self::PRESETS)->map(fn (array $preset, string $key) => [
            'key'     => $key,
            'label'   => strtr($preset['label'], $words),
            'group'   => $preset['group'],
            'metrics' => array_values(array_filter($preset['metrics'], fn (string $metric) => isset($metrics[$metric]))),
            'period'  => $preset['period'] ?? '30',
            'locked'  => !$preset['free'] && !$advanced,
        ])->filter(fn (array $preset) => $preset['metrics'] && ($preset['metrics'][0] === self::PRESETS[$preset['key']]['metrics'][0]))->values()->all();
    }

    public static function options(User $user): array
    {
        $tenant = self::tenantOf($user);
        $scope = self::scope($user);
        $list = fn (string $table, string $label) => DB::table($table)->where('tenant_id', $tenant->id)->orderBy($label)->get(['id', "{$label} as label"])
            ->map(fn (object $row) => ['value' => $row->id, 'label' => $row->label])->all();
        $map = fn (array $labels) => array_map(fn (string $value, string $label) => ['value' => $value, 'label' => $label], array_keys($labels), $labels);
        $pros = $list('professionals', 'display_name');

        return [
            'unlocked'      => $tenant->hasModule(self::MODULE),
            'groups'        => array_map(fn (string $group) => ['value' => $group, 'label' => 'Por ' . Str::lower(self::groupLabel($tenant, $group)), 'title' => self::groupLabel($tenant, $group), 'time' => in_array($group, ReportQuery::TIME_GROUPS, true)], ReportQuery::GROUPS),
            'metrics'       => collect(self::metrics($user, $scope))->map(fn (array $metric, string $key) => ['key' => $key, 'label' => self::metricLabel($tenant, $key), 'type' => $metric['type'], 'better' => $metric['better'], 'hint' => self::hint($key)])->values()->all(),
            'periods'       => $map(array_combine(array_map('strval', array_keys(ReportQuery::PERIODS)), ReportQuery::PERIODS)),
            'presets'       => self::presets($user),
            'professionals' => $scope['own'] ? array_values(array_filter($pros, fn (array $pro) => $pro['value'] === $scope['professional_id'])) : $pros,
            'services'      => $list('services', 'name'),
            'categories'    => $list('service_categories', 'name'),
            'channels'      => $map(ReportQuery::channels()),
            'payments'      => $map(ReportQuery::payments()),
            'statuses'      => array_map(fn (AppointmentStatus $status) => ['value' => $status->value, 'label' => $status->label()], AppointmentStatus::cases()),
            'can_export'    => $user->allows('data.export'),
            'can_schedule'  => $user->allows('data.export') && $user->allows('reports.view') && !$scope['own'] && $tenant->hasModule(self::MODULE),
        ];
    }

    public static function filterTexts(Tenant $tenant, array $query): array
    {
        $filters = $query['filters'];
        $name = fn (string $table, string $column, string $id) => DB::table($table)->where('tenant_id', $tenant->id)->where('id', $id)->value($column) ?? 'ya no existe';
        $texts = [];

        foreach ($filters as $key => $value) {
            $texts[] = match ($key) {
                'branch_id'       => 'Sede: ' . $name('branches', 'name', $value),
                'professional_id' => self::groupLabel($tenant, 'professional') . ': ' . $name('professionals', 'display_name', $value),
                'service_id'      => 'Servicio: ' . $name('services', 'name', $value),
                'category_id'     => 'Categoría: ' . $name('service_categories', 'name', $value),
                'channel'         => 'Canal: ' . (ReportQuery::channels()[$value] ?? $value),
                'payment'         => 'Medio de pago: ' . (ReportQuery::payments()[$value] ?? $value),
                default           => 'Estado: ' . (AppointmentStatus::tryFrom($value)?->label() ?? $value),
            };
        }

        return $texts;
    }

    public static function title(Tenant $tenant, array $query): string
    {
        return self::metricLabel($tenant, $query['metric']) . ' por ' . Str::lower(self::groupLabel($tenant, $query['group']));
    }
}
