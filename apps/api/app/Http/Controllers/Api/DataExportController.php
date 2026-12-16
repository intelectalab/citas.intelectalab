<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditEvent;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class DataExportController extends Controller
{
    public const ACTION = 'data.export';

    public const PDF_MAX_ROWS = 2000;

    public function store(Request $request)
    {
        $user = $request->user();
        abort_unless($user->tenant_id, 403);

        $validated = $this->validated($request);
        $this->record($request, $validated);

        return response()->json(['ok' => true], 201);
    }

    public function pdf(Request $request)
    {
        $user = $request->user();
        $tenant = $user->tenant;
        abort_unless($tenant instanceof \App\Models\Tenant, 403);

        $validated = $this->validated($request, true);
        $this->record($request, $validated);
        $look = \App\Support\Documents::forPdf($tenant);

        return $this->pdfResponse($request, $validated, $tenant->name, $look['color'], $look['on_color'], $look['logo']);
    }

    public function platformPdf(Request $request)
    {
        $validated = $this->validated($request, true);
        $this->platformRecord($request, $validated);
        $color = \App\Support\Branding::DEFAULTS['primary'];

        return $this->pdfResponse($request, $validated, (string) config('app.name'), $color, \App\Support\Contrast::on($color), null);
    }

    public const PDF_COLUMNS = 8;

    public static function columnBlocks(int $count): array
    {
        if ($count <= self::PDF_COLUMNS) {
            return [range(0, max(0, $count - 1))];
        }

        return array_map(fn (array $chunk) => [0, ...$chunk], array_chunk(range(1, $count - 1), self::PDF_COLUMNS - 1));
    }

    public static function fontSize(int $count): int
    {
        return $count > 5 ? 9 : 10;
    }

    private function pdfResponse(Request $request, array $validated, string $company, string $color, string $onColor, ?string $logo)
    {
        $user = $request->user();
        $table = $validated['table'];
        $headers = array_values($table['headers']);
        $zone = $user->tenant instanceof \App\Models\Tenant ? $user->tenant->zone() : config('app.timezone');

        $html = view('exports.list', [
            'title'    => $validated['title'],
            'company'  => $company,
            'color'    => $color,
            'onColor'  => $onColor,
            'logo'     => $logo,
            'at'       => now($zone)->format('d/m/Y H:i'),
            'by'       => trim("{$user->first_name} {$user->last_name}") ?: $user->email,
            'scope'    => $validated['scope_text'] ?? ($validated['scope'] === 'selected' ? 'Solo las filas seleccionadas' : 'Todo lo que muestra la lista con sus filtros'),
            'filters'  => array_values($validated['filters'] ?? []),
            'notice'   => null,
            'headers'  => $headers,
            'align'    => array_values($table['align'] ?? []),
            'rows'     => array_map(fn ($row) => array_map(fn ($cell) => mb_substr((string) $cell, 0, 500), array_values((array) $row)), $table['rows']),
            'totals'   => isset($table['totals']) ? array_values($table['totals']) : null,
            'blocks'   => self::columnBlocks(count($headers)),
            'fontSize' => self::fontSize(count($headers)),
        ])->render();

        $options = new \Dompdf\Options();
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);
        $pdf = new \Dompdf\Dompdf($options);
        $pdf->loadHtml($html, 'UTF-8');
        $landscape = count($headers) > 5;
        $pdf->setPaper('A4', $landscape ? 'landscape' : 'portrait');
        $pdf->render();
        $pdf->getCanvas()->page_text($landscape ? 760 : 515, $landscape ? 570 : 815, 'Página {PAGE_NUM} de {PAGE_COUNT}', '', 7, [0.39, 0.45, 0.55]);

        $name = trim(preg_replace('/[^\pL\pN \-]+/u', '', $validated['title'])) ?: 'Lista';

        return response($pdf->output(), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . \Illuminate\Support\Str::ascii($name) . '.pdf"',
        ]);
    }

    private function record(Request $request, array $validated): void
    {
        $user = $request->user();
        $customers = in_array($validated['screen'], self::CUSTOMER_SCREENS, true);

        abort_if($customers && !$user->allows('customers.export'), 403, 'Tu cuenta no tiene permiso para descargar la lista de clientes. Pídelo a quien administra la empresa.');

        if ($customers) {
            $this->warnOwners($user, $validated);
        }

        AuditEvent::create([
            'tenant_id'     => $user->tenant_id,
            'actor_user_id' => $user->id,
            'action'        => self::ACTION,
            'entity_type'   => mb_substr($validated['screen'], 0, 100),
            'ip_address'    => $request->ip(),
            'user_agent'    => mb_substr((string) $request->userAgent(), 0, 500),
            'after_data'    => [
                'title'   => $validated['title'],
                'format'  => $validated['format'],
                'scope'   => $validated['scope'],
                'rows'    => (int) $validated['rows'],
                'limit'   => $validated['limit'] ?? null,
                'columns' => array_values($validated['columns'] ?? []),
                'filters' => array_values($validated['filters'] ?? []),
                'branch'  => $user->branch_id ? DB::table('branches')->where('id', $user->branch_id)->value('name') : null,
            ],
        ]);
    }

    public const CUSTOMER_SCREENS = ['customers'];

    private function warnOwners($user, array $validated): void
    {
        $who = trim("{$user->first_name} {$user->last_name}") ?: $user->email;
        $rows = (int) $validated['rows'];
        $body = "{$who} descargó {$rows} " . ($rows === 1 ? 'cliente' : 'clientes') . ' en ' . strtoupper($validated['format']) . '.';

        foreach (array_diff(\App\Support\Notifier::adminIds($user->tenant_id), [$user->id]) as $ownerId) {
            \App\Support\Notifier::send($user->tenant_id, $ownerId, 'customers.exported', 'Descargaron la lista de clientes', $body, '/settings#descargas', 'customer_export', null);
        }
    }

    public function platform(Request $request)
    {
        $this->platformRecord($request, $this->validated($request));

        return response()->json(['ok' => true], 201);
    }

    private function platformRecord(Request $request, array $validated): void
    {
        Audit::log($request, self::ACTION, [
            'entity_type'  => mb_substr($validated['screen'], 0, 100),
            'entity_label' => $validated['title'],
            'after'        => [
                'title'   => $validated['title'],
                'format'  => $validated['format'],
                'scope'   => $validated['scope'],
                'rows'    => (int) $validated['rows'],
                'limit'   => $validated['limit'] ?? null,
                'columns' => array_values($validated['columns'] ?? []),
                'filters' => array_values($validated['filters'] ?? []),
            ],
        ]);
    }

    private function validated(Request $request, bool $pdf = false): array
    {
        $table = $pdf ? [
            'scope_text'     => 'nullable|string|max:300',
            'table'          => 'required|array',
            'table.headers'  => 'required|array|min:1|max:80',
            'table.headers.*' => 'string|max:150',
            'table.align'    => 'nullable|array|max:80',
            'table.align.*'  => 'in:left,right',
            'table.rows'     => 'required|array|min:1|max:' . self::PDF_MAX_ROWS,
            'table.rows.*'   => 'array|max:80',
            'table.totals'   => 'nullable|array|max:80',
        ] : [];

        return $request->validate($table + [
            'screen'    => 'required|string|max:100',
            'title'     => 'required|string|max:150',
            'format'    => $pdf ? 'required|in:pdf' : 'required|in:xlsx,csv',
            'scope'     => 'required|in:filtered,selected',
            'rows'      => 'required|integer|min:0|max:1000000',
            'limit'     => 'nullable|integer|min:1|max:1000000',
            'columns'   => 'nullable|array|max:80',
            'columns.*' => 'string|max:150',
            'filters'   => 'nullable|array|max:30',
            'filters.*' => 'string|max:300',
        ]);
    }

    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless($user->tenant_id, 403);
        abort_unless($user->allows('users.view'), 403, 'Tu cuenta no tiene permiso para ver las descargas de datos.');

        $rows = DB::table('audit_events as e')
            ->leftJoin('users as u', 'u.id', '=', 'e.actor_user_id')
            ->where('e.tenant_id', $user->tenant_id)
            ->where('e.action', self::ACTION)
            ->orderByDesc('e.created_at')
            ->limit(100)
            ->get(['e.id', 'e.created_at', 'e.after_data', 'u.first_name', 'u.last_name', 'u.email']);

        return response()->json([
            'exports' => $rows->map(function ($row) {
                $data = json_decode((string) $row->after_data, true) ?: [];

                return [
                    'id'      => $row->id,
                    'at'      => Carbon::parse($row->created_at)->toIso8601String(),
                    'by'      => trim("{$row->first_name} {$row->last_name}") ?: ($row->email ?? '—'),
                    'title'   => $data['title'] ?? '—',
                    'format'  => $data['format'] ?? '',
                    'scope'   => $data['scope'] ?? 'filtered',
                    'rows'    => (int) ($data['rows'] ?? 0),
                    'limit'   => $data['limit'] ?? null,
                    'columns' => $data['columns'] ?? [],
                    'filters' => $data['filters'] ?? [],
                ];
            })->values(),
        ]);
    }
}
