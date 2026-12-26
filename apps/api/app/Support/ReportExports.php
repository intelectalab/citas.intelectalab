<?php

namespace App\Support;

use App\Http\Controllers\Api\DataExportController;
use App\Http\Controllers\Api\ReportController;
use App\Models\AuditEvent;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ReportExports
{
    public const KIND = 'report';

    public const QUEUE_AFTER = 2000;

    private const WEEKDAYS = [1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'];

    public static function queueAfter(): int
    {
        return (int) config('reports.queue_after', self::QUEUE_AFTER);
    }

    public static function request(User $user, array $filters, ?Request $request = null): array
    {
        $tenant = $user->tenant;
        abort_unless($tenant instanceof Tenant, 403);

        if (isset($filters['query'])) {
            return self::requestBuilt($user, $tenant, $filters, $request);
        }

        $ownOnly = !$user->allows('reports.view') || Access::scopeOf($user) === 'own';
        $tab = $ownOnly ? 'mine' : ($filters['tab'] ?? 'sales');
        abort_if($tab === 'build', 422, 'Elige qué reporte quieres descargar.');
        abort_if(Reports::TABS[$tab]['advanced'] && !$tenant->hasModule('reports_adv'), 403, 'Esta pestaña viene con el módulo Analítica avanzada.');

        $limit = $ownOnly ? null : Access::ownBranchLimit($user);
        $branchId = $limit ?: ($filters['branch_id'] ?? null);
        $period = $filters['period'] ?? '30';

        if ($period === 'custom') {
            if (($filters['to'] ?? '') < ($filters['from'] ?? '')) {
                throw ValidationException::withMessages(['to' => 'La fecha final no puede ser anterior a la inicial.']);
            }
            if (Carbon::parse($filters['from'])->diffInDays(Carbon::parse($filters['to'])) >= Reports::MAX_DAYS) {
                throw ValidationException::withMessages(['to' => 'Elige un periodo de hasta un año.']);
            }
        }

        self::assertFree($user);

        $params = ['tab' => $tab, 'period' => $period, 'from' => $filters['from'] ?? null, 'to' => $filters['to'] ?? null, 'branch_id' => $branchId];
        $range = Reports::range($tenant, $period, $params['from'], $params['to']);
        $size = self::size($tenant, $branchId, $range['from'], $range['to']);
        $queued = $size > self::queueAfter();
        $title = 'Reporte de ' . mb_strtolower(self::tabLabel($tenant, $tab)) . ' · ' . self::rangeText($range['from'], $range['to']);

        $texts = [self::rangeText($range['from'], $range['to']), $branchId ? 'Sede: ' . DB::table('branches')->where('id', $branchId)->value('name') : 'Todas las sedes'];

        return self::launch($user, $params, $title, 'xlsx', $size, $queued, $texts, $request);
    }

    private static function assertFree(User $user): void
    {
        $busy = DB::table('data_exports')->where('tenant_id', $user->tenant_id)->where('kind', self::KIND)->where('requested_by', $user->id)
            ->whereIn('status', ['queued', 'running'])->where('created_at', '>', now()->subHour())->exists();

        if ($busy) {
            throw ValidationException::withMessages(['export' => 'Ya estamos preparando otro reporte tuyo. Te avisaremos en la campana cuando esté listo.']);
        }
    }

    private static function store(User $user, array $params, string $title): string
    {
        $id = (string) Str::uuid();
        DB::table('data_exports')->insert([
            'id'           => $id,
            'tenant_id'    => $user->tenant_id,
            'requested_by' => $user->id,
            'status'       => 'queued',
            'kind'         => self::KIND,
            'title'        => mb_substr($title, 0, 150),
            'params'       => json_encode($params),
            'created_at'   => now(),
            'updated_at'   => now(),
        ]);

        return $id;
    }

    private static function audit(User $user, string $id, string $title, string $format, int $rows, array $texts, ?Request $request): void
    {
        AuditEvent::create([
            'tenant_id'     => $user->tenant_id,
            'actor_user_id' => $user->id,
            'action'        => DataExportController::ACTION,
            'entity_type'   => 'reports',
            'ip_address'    => $request?->ip(),
            'user_agent'    => mb_substr((string) $request?->userAgent(), 0, 500),
            'after_data'    => [
                'title'     => $title,
                'format'    => $format,
                'scope'     => 'filtered',
                'rows'      => $rows,
                'filters'   => $texts,
                'export_id' => $id,
            ],
        ]);
    }

    private static function launch(User $user, array $params, string $title, string $format, int $size, bool $queued, array $texts, ?Request $request): array
    {
        $id = self::store($user, $params, $title);
        self::audit($user, $id, $title, $format, $size, $queued ? [...$texts, 'Preparado en cola'] : $texts, $request);

        if (!$queued || config('queue.default') === 'sync' || app()->runningInConsole()) {
            DataExports::run($id);
        } else {
            Queues::run(new \App\Jobs\RunDataExportJob($id, $user->tenant_id), fn () => DataExports::run($id), $user->tenant_id);
        }

        return ['queued' => $queued, 'export' => self::present(DB::table('data_exports')->where('id', $id)->first())];
    }

    private static function requestBuilt(User $user, Tenant $tenant, array $filters, ?Request $request): array
    {
        $kind = $filters['kind'] ?? 'summary';
        $format = $filters['format'] ?? 'xlsx';
        $query = ReportBuilder::query($user, $filters['query'], true);
        $definition = $query->definition();

        if ($kind === 'detail' && $format === 'pdf') {
            throw ValidationException::withMessages(['format' => 'El detalle se descarga en Excel o CSV. El PDF es para imprimir el resumen.']);
        }

        self::assertFree($user);
        $size = self::builtSize($query, $kind, $format);
        $title = ReportBuilder::title($tenant, $definition) . ' · ' . mb_strtolower(ReportFiles::periodText($query->period()));
        $params = ['query' => $definition, 'kind' => $kind, 'format' => $format];

        return self::launch($user, $params, $title, $format, $size, $size > self::queueAfter(), [ReportFiles::periodText($query->period()), ...ReportBuilder::filterTexts($tenant, $definition), ReportFiles::KINDS[$kind]], $request);
    }

    private static function builtSize(ReportQuery $query, string $kind, string $format): int
    {
        $size = $kind === 'detail'
            ? ReportQuery::limited(fn () => array_sum(array_map(fn (string $type) => $query->detailSummary($type)['count'], $query->detailKinds())))
            : $query->run()['count'];

        if ($format === 'pdf' && $size > DataExportController::PDF_MAX_ROWS) {
            throw ValidationException::withMessages(['format' => 'El PDF admite hasta ' . number_format(DataExportController::PDF_MAX_ROWS) . ' filas. Descárgalo en Excel o agrega un filtro.']);
        }

        if ($size > ReportFiles::maxRows()) {
            throw ValidationException::withMessages(['query' => 'Son demasiadas filas para un archivo. Elige un periodo más corto o agrega un filtro.']);
        }

        return $size;
    }

    public static function scheduled(User $user, array $definition, string $format, string $name): object
    {
        $query = ReportBuilder::query($user, $definition, true);
        $size = self::builtSize($query, 'summary', $format);
        $title = $name . ' · ' . mb_strtolower(ReportFiles::periodText($query->period()));
        $id = self::store($user, ['query' => $query->definition(), 'kind' => 'summary', 'format' => $format, 'scheduled' => true], $title);
        self::audit($user, $id, $title, $format, $size, [ReportFiles::periodText($query->period()), 'Envío programado por correo'], null);
        DataExports::run($id);

        return DB::table('data_exports')->where('id', $id)->first();
    }

    public static function size(Tenant $tenant, ?string $branchId, Carbon $from, Carbon $to): int
    {
        $start = $from->copy()->utc()->toIso8601String();
        $end = $to->copy()->utc()->toIso8601String();

        $appointments = DB::table('appointments')->where('tenant_id', $tenant->id)
            ->when($branchId, fn ($q, $id) => $q->where('branch_id', $id))
            ->where('starts_at', '>=', $start)->where('starts_at', '<', $end)->count();
        $sales = DB::table('sales')->where('tenant_id', $tenant->id)
            ->when($branchId, fn ($q, $id) => $q->where('branch_id', $id))
            ->where('created_at', '>=', $start)->where('created_at', '<', $end)->count();

        return $appointments + $sales;
    }

    public static function run(object $row): void
    {
        Rls::asTenant($row->tenant_id, function () use ($row) {
            DB::table('data_exports')->where('id', $row->id)->update(['status' => 'running', 'started_at' => now(), 'updated_at' => now()]);

            try {
                $tenant = Tenant::findOrFail($row->tenant_id);
                $user = User::where('tenant_id', $tenant->id)->findOrFail($row->requested_by);
                $params = json_decode((string) $row->params, true) ?: [];
                $built = is_array($params['query'] ?? null);
                $format = $built ? $params['format'] : 'xlsx';

                if ($built) {
                    abort_unless($user->status === 'active' && $user->allows('data.export'), 403);
                    $name = explode(' · ', (string) $row->title)[0];
                    [$content, $rows] = ReportFiles::content($user, ReportBuilder::query($user, $params['query'], true), $params['kind'], $format, $name);
                } else {
                    $payload = (new ReportController())->build($user, array_filter($params, fn ($value) => $value !== null));
                    $sheets = self::sheets($tenant, $user, $payload);
                    $content = DataExports::xlsx($sheets);
                    $rows = array_sum(array_map(fn ($sheet) => count($sheet['rows']), $sheets));
                }

                $path = "exports/{$tenant->id}/{$row->id}.{$format}";
                \App\Support\Files::disk()->put($path, $content);

                DB::table('data_exports')->where('id', $row->id)->update([
                    'status'      => 'ready',
                    'file_path'   => $path,
                    'file_size'   => \App\Support\Files::disk()->size($path),
                    'rows'        => $rows,
                    'finished_at' => now(),
                    'expires_at'  => now()->addDays(DataExports::DAYS),
                    'updated_at'  => now(),
                ]);

                if (!empty($params['scheduled'])) {
                    return;
                }

                Notifier::send($tenant->id, $user->id, 'report.export_ready', 'Tu reporte está listo', ($row->title ?: 'El reporte') . '. Descárgalo en Reportes → Tus descargas. El enlace sirve por ' . DataExports::DAYS . ' días.', '/reports#descargas', 'data_export', $row->id, "export:{$row->id}");
            } catch (\Throwable $e) {
                report($e);
                DB::table('data_exports')->where('id', $row->id)->update(['status' => 'failed', 'error' => 'No se pudo preparar el reporte. Inténtalo de nuevo.', 'finished_at' => now(), 'updated_at' => now()]);
            }
        });
    }

    public static function present(object $row): array
    {
        return DataExports::present($row) + ['title' => $row->title ?? null, 'format' => json_decode((string) ($row->params ?? ''), true)['format'] ?? 'xlsx'];
    }

    public static function listFor(User $user): array
    {
        return DB::table('data_exports')->where('tenant_id', $user->tenant_id)->where('kind', self::KIND)->where('requested_by', $user->id)
            ->orderByDesc('created_at')->limit(6)->get()->map(fn ($row) => self::present($row))->values()->all();
    }

    public static function fileName(object $row): string
    {
        $company = DB::table('tenants')->where('id', $row->tenant_id)->value('name') ?? 'empresa';
        $params = json_decode((string) ($row->params ?? ''), true) ?: [];

        if (isset($params['query'])) {
            return 'Reporte ' . Str::slug(explode(' · ', (string) $row->title)[0]) . ' ' . Str::slug($company) . ' ' . Carbon::parse($row->finished_at)->format('Y-m-d') . '.' . ($params['format'] ?? 'xlsx');
        }

        return 'Reporte ' . Str::slug(Reports::TABS[$params['tab'] ?? 'sales']['label'] ?? 'reporte') . ' ' . Str::slug($company) . ' ' . Carbon::parse($row->finished_at)->format('Y-m-d') . '.xlsx';
    }

    private static function tabLabel(Tenant $tenant, string $tab): string
    {
        $vocab = $tenant->vocabulary();

        return match ($tab) {
            'customers' => $vocab['clients'] ?? 'Clientes',
            'pros'      => $vocab['pros'] ?? 'Profesionales',
            default     => Reports::TABS[$tab]['label'] ?? 'Ventas',
        };
    }

    private static function rangeText(Carbon $from, Carbon $to): string
    {
        return 'del ' . $from->format('d/m/Y') . ' al ' . $to->copy()->subDay()->format('d/m/Y');
    }

    private static function sheet(string $name, array $columns, iterable $rows, bool $money): array
    {
        $columns = array_values(array_filter($columns, fn ($column) => $money || empty($column[2])));

        return [
            'sheet'   => $name,
            'columns' => array_map(fn ($column) => ['header' => $column[0]], $columns),
            'rows'    => collect($rows)->map(fn ($row) => array_map(function ($column) use ($row) {
                $value = $column[1] instanceof \Closure ? ($column[1])($row) : ($row[$column[1]] ?? null);

                return is_bool($value) ? ($value ? 'Sí' : 'No') : $value;
            }, $columns))->values()->all(),
        ];
    }

    private static function summary(array $labels, ?array $current, ?array $previous): array
    {
        $rows = [];

        foreach ($labels as $key => $label) {
            if (!$current || !array_key_exists($key, $current) || $current[$key] === null) {
                continue;
            }
            $rows[] = [$label, $current[$key], $previous[$key] ?? null];
        }

        return $rows;
    }

    public static function sheets(Tenant $tenant, User $user, array $payload): array
    {
        $vocab = $tenant->vocabulary();
        $tab = $payload['tab'];
        $money = (bool) $payload['money'];
        $data = $payload['data'] ?? [];
        $branch = $payload['branch_id'] ? collect($payload['branches'])->firstWhere('id', $payload['branch_id']) : null;
        $branchName = is_array($branch) ? ($branch['name'] ?? null) : ($branch->name ?? null);
        $from = Carbon::parse($payload['range']['from'])->format('d/m/Y');
        $to = Carbon::parse($payload['range']['to'])->format('d/m/Y');

        $meta = [
            ['Empresa', $tenant->name, null],
            ['Reporte', self::tabLabel($tenant, $tab), null],
            ['Periodo', "Del {$from} al {$to}", null],
            ['Sede', $branchName ?? 'Todas las sedes', null],
            ['Moneda', $payload['currency'], null],
            ['Preparado para', Person::name($user), null],
            ['Preparado el', now($tenant->zone())->format('d/m/Y H:i'), null],
        ];

        if ($payload['locked'] || !$data) {
            return [['sheet' => 'Resumen', 'columns' => [['header' => 'Dato'], ['header' => 'Valor'], ['header' => 'Periodo anterior']], 'rows' => array_merge($meta, [['Aviso', 'Esta pestaña viene con el módulo Analítica avanzada.', null]])]];
        }

        $labels = match ($tab) {
            'sales'        => ['income' => 'Ingresos', 'sales' => 'Ventas', 'ticket' => 'Ticket promedio', 'discount' => 'Descuentos', 'tips' => 'Propinas', 'refunds' => 'Devoluciones'],
            'appointments' => ['appointments' => 'Citas (sin canceladas)', 'completed' => 'Atendidas', 'occupancy' => 'Ocupación (%)', 'cancelled' => 'Cancelaciones (%)', 'no_show' => 'No asistieron (%)', 'online' => 'Reservas por el portal'],
            'customers'    => ['attended' => ($vocab['clients'] ?? 'Clientes') . ' atendidos', 'new' => 'Nuevos registrados', 'returning' => 'Volvieron', 'rebooked' => 'Volvieron a reservar (%)'],
            'cash'         => ['sessions' => 'Turnos de caja', 'closed' => 'Turnos cerrados', 'with_difference' => 'Cierres con diferencia', 'sales' => 'Cobrado en caja', 'income' => 'Otros ingresos', 'expense' => 'Gastos', 'withdrawal' => 'Retiros', 'refund' => 'Devoluciones', 'short' => 'Faltantes', 'over' => 'Sobrantes'],
            'inventory'    => ['products' => 'Productos con stock', 'value' => 'Valor del stock', 'low' => 'Bajo el mínimo', 'empty' => 'Sin stock', 'in_value' => 'Entró (a costo)', 'out_value' => 'Salió (a costo)', 'adjust' => 'Ajustes'],
            'mine'         => ['completed' => 'Atendidas', 'income' => 'Producción', 'occupancy' => 'Ocupación (%)', 'customers' => ($vocab['clients'] ?? 'Clientes') . ' atendidos', 'no_show' => 'No asistieron', 'commissions' => 'Comisiones', 'minutes' => 'Tiempo promedio (minutos)'],
            default        => [],
        };

        $sheets = [[
            'sheet'   => 'Resumen',
            'columns' => [['header' => 'Dato'], ['header' => 'Valor'], ['header' => 'Periodo anterior']],
            'rows'    => array_merge($meta, [['', null, null]], self::summary($labels, $data['summary'] ?? null, $data['previous'] ?? null)),
        ]];

        $day = fn ($row) => Carbon::parse($row['day'])->format('d/m/Y');
        $series = fn (string $name, string $header, array $rows, bool $isMoney = false, bool $count = false) => self::sheet($name, array_values(array_filter([
            [$header, 'label'],
            $count ? ['Cobros', 'count'] : null,
            [$isMoney ? 'Monto' : 'Cantidad', 'value', $isMoney],
        ])), $rows, $money);
        $clients = $vocab['client'] ?? 'Cliente';
        $pro = $vocab['pro'] ?? 'Profesional';

        $detail = $data['detail'] ?? null;

        $more = match ($tab) {
            'sales' => $detail ? [
                self::sheet('Ingresos por día', [['Día', $day], ['Monto', 'value', true]], $detail['by_day'] ?? [], $money),
                $series('Por medio de pago', 'Medio', $detail['by_method'] ?? [], true, true),
                $series('Por tipo de venta', 'Tipo', $detail['by_type'] ?? [], true),
                $series('Gravado, exonerado e inafecto', 'Concepto', $detail['by_tax'] ?? [], true),
                $series('Por sede', 'Sede', $detail['by_branch'] ?? [], true),
            ] : [],
            'appointments' => $detail ? array_filter([
                self::sheet('Ocupación por día', [['Día', $day], ['Ocupación (%)', 'value']], $detail['occupancy_by_day'] ?? [], $money),
                $series('Cómo se reservaron', 'Origen', $detail['by_source'] ?? []),
                isset($detail['by_channel']) ? $series('Reservas por canal', 'Canal', $detail['by_channel'] ?? []) : null,
                isset($detail['heatmap']) ? self::sheet('Días y horas', [['Día', fn ($row) => self::WEEKDAYS[$row['weekday']] ?? $row['weekday']], ['Hora', fn ($row) => sprintf('%02d:00', $row['hour'])], ['Citas', 'value']], $detail['heatmap'] ?? [], $money) : null,
            ]) : [],
            'customers' => isset($data['top']) ? [
                self::sheet('Los que más gastaron', [[$clients, 'name'], ['Atenciones', 'visits'], ['Ventas', 'sales'], ['Gastó', 'spent', true]], $data['top'] ?? [], $money),
            ] : [],
            'pros' => [
                self::sheet('Por ' . mb_strtolower($pro), [[$pro, 'name'], ['Atendidas', 'completed'], ['Producción', 'income', true], ['Cobrado', 'collected', true], ['Comisiones', 'commissions', true], ['Ocupación (%)', 'occupancy'], ['No asistieron', 'no_show'], ['Minutos promedio', 'minutes']], $data['rows'] ?? [], $money),
            ],
            'catalog' => array_filter([
                self::sheet('Servicios', [['Servicio', 'name'], ['Cantidad', 'quantity'], ['Producción', 'income', true], ['Cobrado', 'collected', true]], $data['services'] ?? [], $money),
                isset($data['products']) ? self::sheet('Productos', [['Producto', 'name'], ['Cantidad', 'quantity'], ['Ingresos', 'income', true]], $data['products'] ?? [], $money) : null,
            ]),
            'cash' => $money ? [
                self::sheet('Movimiento por día', [['Día', $day], ['Neto', 'value', true]], $data['by_day'] ?? [], $money),
                self::sheet('Por caja', [['Caja', 'name'], ['Sede', 'branch'], ['Turnos', 'sessions'], ['Cobrado', 'sales', true], ['Neto', 'net', true], ['Diferencia', 'difference', true]], $data['registers'] ?? [], $money),
                self::sheet('Cierres con diferencia', [['Caja', 'register'], ['Cerrada', fn ($row) => $row['closed_at'] ? Carbon::parse($row['closed_at'])->setTimezone($tenant->zone())->format('d/m/Y H:i') : null], ['Cerró', 'closed_by'], ['Diferencia', 'difference', true], ['Nota', 'notes']], $data['differences'] ?? [], $money),
            ] : [],
            'inventory' => [
                $series('Movimientos', 'Motivo', $data['by_type'] ?? []),
                self::sheet('Productos que más salen', [['Producto', 'name'], ['Código', 'sku'], ['Vendidos', 'sold'], ['Usados en atenciones', 'used'], ['Costo', 'value', true]], $data['moved'] ?? [], $money),
                self::sheet('Por reponer', [['Producto', 'name'], ['Código', 'sku'], ['Stock', 'quantity'], ['Mínimo', 'min_stock']], $data['low'] ?? [], $money),
            ],
            'mine' => [
                self::sheet('Ocupación por día', [['Día', $day], ['Ocupación (%)', 'value']], $data['by_day'] ?? [], $money),
                self::sheet('Tus servicios', [['Servicio', 'name'], ['Cantidad', 'quantity'], ['Producción', 'income', true], ['Cobrado', 'collected', true]], $data['services'] ?? [], $money),
                self::sheet('Tus ' . mb_strtolower($vocab['clients'] ?? 'clientes'), [[$clients, 'name'], ['Atenciones', 'visits'], ['Producción', 'income', true], ['Última', fn ($row) => $row['last_at'] ? Carbon::parse($row['last_at'])->setTimezone($tenant->zone())->format('d/m/Y') : null]], $data['customers'] ?? [], $money),
            ],
            default => [],
        };

        return array_merge($sheets, array_values($more));
    }
}
