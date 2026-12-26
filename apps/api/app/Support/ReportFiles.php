<?php

namespace App\Support;

use App\Http\Controllers\Api\DataExportController;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;

class ReportFiles
{
    public const FORMATS = ['xlsx' => 'Excel', 'csv' => 'CSV', 'pdf' => 'PDF'];

    public const KINDS = ['summary' => 'Resumen', 'detail' => 'Detalle'];

    private const CHUNK = 2000;

    public static function maxRows(): int
    {
        return (int) config('reports.max_rows', 50000);
    }

    public static function table(User $user, ReportQuery $query, string $kind): array
    {
        return $kind === 'detail' ? self::detail($user, $query) : self::summary($user, $query);
    }

    private static function summary(User $user, ReportQuery $query): array
    {
        $tenant = ReportBuilder::tenantOf($user);
        $definition = $query->definition();
        $types = array_map(fn (string $metric) => ReportQuery::METRICS[$metric]['type'], $definition['metrics']);
        $cells = fn (array $values) => array_map(fn (string $metric, string $type) => $values[$metric] === null ? 'Sin datos' : ($type === 'money' ? (float) $values[$metric] : (int) $values[$metric]), $definition['metrics'], $types);

        return [
            'headers' => [ReportBuilder::groupLabel($tenant, $definition['group']), ...array_map(fn (string $metric) => ReportBuilder::metricLabel($tenant, $metric) . ($metric === 'no_show_rate' ? ' (%)' : ''), $definition['metrics'])],
            'types'   => ['text', ...$types],
            'rows'    => array_map(fn (array $row) => [$row['label'], ...$cells($row['values'])], $query->allRows()),
            'totals'  => ['Total', ...$cells($query->totals())],
        ];
    }

    private static function detail(User $user, ReportQuery $query): array
    {
        $tenant = ReportBuilder::tenantOf($user);
        $zone = $tenant->zone();
        $kinds = $query->detailKinds();
        $names = ['appointment' => 'Cita', 'payment' => 'Cobro', 'commission' => 'Comisión'];
        $amounts = array_values(array_intersect($kinds, ['payment', 'commission']));
        $rows = [];
        $counts = [];
        $sums = array_fill_keys($amounts, 0);

        foreach ($kinds as $kind) {
            $counts[$kind] = 0;
            $after = null;

            do {
                $items = ReportQuery::limited(fn () => $query->detail($kind, null, $after, self::CHUNK), 60);

                foreach ($items as $item) {
                    $rows[] = [
                        $kind === 'payment' && (float) $item['amount'] < 0 ? 'Devolución' : $names[$kind],
                        Carbon::parse($item['at'])->setTimezone($zone)->format('d/m/Y H:i'),
                        $item['code'], $item['customer'], $item['concept'], $item['professional'], $item['branch'], $item['channel'], $item['method'], $item['status_label'],
                        ...array_map(fn (string $amount) => $amount === $kind ? (float) $item['amount'] : null, $amounts),
                    ];
                    $counts[$kind]++;

                    if (isset($sums[$kind])) {
                        $sums[$kind] += (int) round((float) $item['amount'] * 100);
                    }
                }

                $last = end($items);
                $after = $last ? [$last['at'], $last['id']] : null;
            } while (count($items) === self::CHUNK);
        }

        $count = implode(', ', array_map(fn (string $kind) => $counts[$kind] . ' ' . match ($kind) {
            'appointment' => $counts[$kind] === 1 ? 'cita' : 'citas',
            'payment'     => $counts[$kind] === 1 ? 'cobro o devolución' : 'cobros y devoluciones',
            default       => $counts[$kind] === 1 ? 'comisión' : 'comisiones',
        }, $kinds));

        return [
            'headers' => ['Tipo', 'Fecha', 'Código', ReportBuilder::groupLabel($tenant, 'customer'), 'Servicio o concepto', ReportBuilder::groupLabel($tenant, 'professional'), 'Sede', 'Canal', 'Medio de pago', 'Estado', ...array_map(fn (string $kind) => $kind === 'payment' ? 'Ventas' : 'Comisión', $amounts)],
            'types'   => [...array_fill(0, 10, 'text'), ...array_fill(0, count($amounts), 'money')],
            'rows'    => $rows,
            'totals'  => ["Total: {$count}", ...array_fill(0, 9, null), ...array_map(fn (string $kind) => $sums[$kind] / 100, $amounts)],
        ];
    }

    public static function meta(User $user, ReportQuery $query, string $title): array
    {
        $tenant = ReportBuilder::tenantOf($user);
        $period = $query->period();
        $filters = ReportBuilder::filterTexts($tenant, $query->definition());

        return [
            ['Empresa', $tenant->name],
            ['Reporte', $title],
            ['Periodo', self::periodText($period)],
            ['Filtros', $filters ? implode(' · ', $filters) : 'Sin filtros'],
            ['Moneda', Currency::of($tenant)],
            ['Preparado para', Person::name($user)],
            ['Preparado el', now($tenant->zone())->format('d/m/Y H:i')],
        ];
    }

    public static function periodText(array $period): string
    {
        return 'Del ' . Carbon::parse($period['from'])->format('d/m/Y') . ' al ' . Carbon::parse($period['to'])->format('d/m/Y');
    }

    public static function content(User $user, ReportQuery $query, string $kind, string $format, string $title): array
    {
        $table = self::table($user, $query, $kind);
        $meta = self::meta($user, $query, $title);
        $content = match ($format) {
            'csv'   => self::csv($meta, $table),
            'pdf'   => self::pdf($user, $meta, $table, $title),
            default => self::xlsx($meta, $table, self::KINDS[$kind]),
        };

        return [$content, count($table['rows'])];
    }

    private static function xlsx(array $meta, array $table, string $sheet): string
    {
        [$first, $rest] = [$meta[0], array_slice($meta, 1)];

        return DataExports::xlsx([[
            'sheet'   => $sheet,
            'columns' => array_map(fn ($value) => ['header' => $value], $first),
            'rows'    => [...$rest, [null], $table['headers'], ...$table['rows'], $table['totals']],
        ]]);
    }

    public static function safeText(string $value): string
    {
        return preg_match('/^[\s\x00]*[=+\-@\t\r＝＋－＠]/u', $value) ? "'" . $value : $value;
    }

    private static function csvCell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            return number_format($value, 2, '.', '');
        }

        $text = self::safeText((string) $value);

        return preg_match('/[;"\r\n]/', $text) ? '"' . str_replace('"', '""', $text) . '"' : $text;
    }

    public static function csv(array $meta, array $table): string
    {
        $lines = [...$meta, [], $table['headers'], ...$table['rows'], $table['totals']];

        return "\u{FEFF}" . implode('', array_map(fn (array $line) => implode(';', array_map(self::csvCell(...), $line)) . "\r\n", $lines));
    }

    private static function pdf(User $user, array $meta, array $table, string $title): string
    {
        $tenant = ReportBuilder::tenantOf($user);
        $currency = Currency::of($tenant);
        $look = Documents::forPdf($tenant);
        $meta = array_column($meta, 1, 0);
        $text = fn (array $row) => array_map(fn (mixed $value, string $type) => match (true) {
            $value === null                            => '',
            $type === 'money' && is_float($value)      => Currency::format($value, $currency),
            $type === 'percent' && is_int($value)      => "{$value} %",
            default                                    => (string) $value,
        }, $row, $table['types']);
        $columns = count($table['headers']);

        $html = view('exports.list', [
            'kicker'   => 'Reporte',
            'title'    => $title,
            'company'  => $tenant->name,
            'color'    => $look['color'],
            'onColor'  => $look['on_color'],
            'logo'     => $look['logo'],
            'at'       => $meta['Preparado el'],
            'by'       => $meta['Preparado para'],
            'scope'    => $meta['Periodo'],
            'filters'  => [$meta['Filtros']],
            'notice'   => $table['rows'] ? null : 'No hay datos en este periodo con estos filtros.',
            'headers'  => $table['headers'],
            'align'    => array_map(fn (string $type) => $type === 'text' ? 'left' : 'right', $table['types']),
            'rows'     => array_map($text, $table['rows']),
            'totals'   => $text($table['totals']),
            'blocks'   => DataExportController::columnBlocks($columns),
            'fontSize' => DataExportController::fontSize($columns),
        ])->render();

        $options = new \Dompdf\Options();
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);
        $pdf = new \Dompdf\Dompdf($options);
        $pdf->loadHtml($html, 'UTF-8');
        $landscape = $columns > 5;
        $pdf->setPaper('A4', $landscape ? 'landscape' : 'portrait');
        $pdf->render();
        $pdf->getCanvas()->page_text($landscape ? 760 : 515, $landscape ? 570 : 815, 'Página {PAGE_NUM} de {PAGE_COUNT}', '', 7, [0.39, 0.45, 0.55]);

        return (string) $pdf->output();
    }
}
