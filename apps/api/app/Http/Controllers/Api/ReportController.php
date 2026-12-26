<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Access;
use App\Support\Currency;
use App\Support\Reports;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ReportController extends Controller
{
    private const MONEY = [
        'sales'     => ['income', 'ticket', 'discount', 'tips', 'refunds'],
        'customers' => [],
    ];

    public function show(Request $request)
    {
        abort_unless($request->user()->tenant !== null, 403);

        return response()->json($this->build($request->user(), $this->filters($request)));
    }

    public function export(Request $request)
    {
        abort_unless($request->user()->tenant !== null, 403);
        $filters = $request->has('query') && $request->isMethod('POST') ? $this->builtFilters($request) : $this->filters($request);
        $result = \App\Support\ReportExports::request($request->user(), $filters, $request);
        $days = \App\Support\DataExports::DAYS;

        return response()->json($result + [
            'message' => $result['queued']
                ? "Es un reporte grande: lo estamos preparando. Te avisaremos en la campana cuando esté listo y lo tendrás en «Tus descargas» por {$days} días."
                : ($result['export']['status'] === 'ready' ? 'Tu reporte está listo.' : 'No se pudo preparar el reporte. Inténtalo de nuevo.'),
            'items'   => \App\Support\ReportExports::listFor($request->user()),
        ], $result['queued'] ? 202 : 201);
    }

    public function exports(Request $request)
    {
        abort_unless($request->user()->tenant !== null, 403);

        return response()->json(['items' => \App\Support\ReportExports::listFor($request->user()), 'ready' => true]);
    }

    private function builtFilters(Request $request): array
    {
        $data = $request->validate([
            'query'  => 'required|array',
            'kind'   => ['sometimes', Rule::in(array_keys(\App\Support\ReportFiles::KINDS))],
            'format' => ['sometimes', Rule::in(array_keys(\App\Support\ReportFiles::FORMATS))],
        ]);

        return ['query' => ReportBuilderController::focused($request, $data['query'])] + $data;
    }

    public function filters(Request $request): array
    {
        return $request->validate([
            'tab'       => ['sometimes', Rule::in(array_keys(Reports::TABS))],
            'period'    => ['sometimes', Rule::in(array_keys(Reports::PERIODS))],
            'from'      => 'required_if:period,custom|nullable|date_format:Y-m-d',
            'to'        => 'required_if:period,custom|nullable|date_format:Y-m-d',
            'branch_id' => 'nullable|uuid',
        ], [
            'from.required_if' => 'Elige desde qué día.',
            'to.required_if'   => 'Elige hasta qué día.',
        ]);
    }

    public function build(\App\Models\User $user, array $validated): array
    {
        $tenant = $user->tenant;
        abort_unless($tenant instanceof \App\Models\Tenant, 403);

        $ownPro = \App\Models\Professional::where('tenant_id', $tenant->id)->where('user_id', $user->id)->value('id');
        $ownOnly = !$user->allows('reports.view') || Access::scopeOf($user) === 'own';
        \App\Support\Access::outOfScopeIf($ownOnly && !$ownPro, 'Tu cuenta no está ligada a un profesional: no hay números propios que mostrar.');
        abort_if($ownOnly && !$user->allows('reports.own') && !$user->allows('reports.view'), 403);

        $available = fn (string $key) => match ($key) {
            'cash'      => $tenant->hasModule('pos'),
            'inventory' => \App\Support\Inventory::enabled($tenant),
            default     => true,
        };
        $building = ($validated['tab'] ?? null) === 'build';
        $tab = $ownOnly && !$building ? 'mine' : ($validated['tab'] ?? 'sales');
        $tab = ($tab === 'mine' && !$ownPro) || !$available($tab) ? 'sales' : $tab;
        $period = $validated['period'] ?? '30';

        if ($period === 'custom') {
            if ($validated['to'] < $validated['from']) {
                throw ValidationException::withMessages(['to' => 'La fecha final no puede ser anterior a la inicial.']);
            }
            if (Carbon::parse($validated['from'])->diffInDays(Carbon::parse($validated['to'])) >= Reports::MAX_DAYS) {
                throw ValidationException::withMessages(['to' => 'Elige un periodo de hasta un año.']);
            }
        }

        $limit = $ownOnly ? null : Access::branchLimit($user);
        $branches = DB::table('branches')->where('tenant_id', $tenant->id)->where('status', 'active')
            ->when($limit, fn ($q, $id) => $q->where('id', $id))
            ->when($tab === 'mine', fn ($q) => $q->whereIn('id', DB::table('professional_schedules')->where('professional_id', $ownPro)->select('branch_id')))
            ->orderBy('name')->get(['id', 'name']);
        $branchId = $limit ?: (($validated['branch_id'] ?? null) && $branches->contains('id', $validated['branch_id']) ? $validated['branch_id'] : null);

        $advanced = $tenant->hasModule('reports_adv');
        $money = $tab === 'mine' ? ($user->allows('reports.own') || $user->allows('reports.money')) : $user->allows('reports.money');
        $range = Reports::range($tenant, $period, $validated['from'] ?? null, $validated['to'] ?? null);
        $locked = Reports::TABS[$tab]['advanced'] && !$advanced;

        $mineId = $tab === 'mine' ? $ownPro : null;
        $current = new Reports($tenant, $branchId, $range['from'], $range['to'], $mineId);
        $previous = new Reports($tenant, $branchId, $range['prev_from'], $range['prev_to'], $mineId);

        $data = $locked ? null : match ($tab) {
            'build' => ['builder' => \App\Support\ReportBuilder::options($user)],
            'sales' => [
                'summary'  => $this->hide($current->salesSummary(), $money),
                'previous' => $advanced ? $this->hide($previous->salesSummary(), $money) : null,
                'detail'   => $money ? $current->salesDetail() : null,
                'by_currency' => $money ? $current->byCurrency() : null,
            ],
            'appointments' => [
                'summary'  => $current->appointmentsSummary(),
                'previous' => $advanced ? $previous->appointmentsSummary() : null,
                'detail'   => $current->appointmentsDetail($advanced),
            ],
            'customers' => [
                'summary'  => $current->customersSummary(),
                'previous' => $previous->customersSummary(),
                'top'      => $money ? $current->topCustomers() : null,
            ],
            'pros' => [
                'rows' => collect($money && in_array($period, ['month', 'prev'], true) ? $current->withGoals($current->professionals()) : $current->professionals())
                    ->map(fn ($row) => $money ? $row : array_merge($row, ['income' => null, 'collected' => null, 'commissions' => null]))->all(),
            ],
            'catalog' => collect($current->catalog($tenant->hasModule('inventory')))
                ->map(fn ($rows) => $rows === null ? null : array_map(fn ($row) => $money ? $row : array_merge($row, ['income' => null, 'collected' => null]), $rows))->all(),
            'cash'      => $current->cash($money) + ['previous' => $advanced ? $previous->cash($money)['summary'] : null],
            'inventory' => $current->inventory($money) + ['previous' => $advanced ? $previous->inventory($money)['summary'] : null],
            'mine' => [
                'summary'   => $money ? $current->mine() : array_merge($current->mine(), ['income' => null, 'commissions' => null]),
                'previous'  => $money ? $previous->mine() : array_merge($previous->mine(), ['income' => null, 'commissions' => null]),
                'by_day'    => $current->appointmentsDetail(false)['occupancy_by_day'],
                'services'  => array_map(fn ($row) => $money ? $row : array_merge($row, ['income' => null, 'collected' => null]), $current->catalog(false)['services']),
                'customers' => array_map(fn ($row) => $money ? $row : array_merge($row, ['income' => null, 'collected' => null]), $current->myCustomers()),
            ],
        };

        return [
            'tab'      => $tab,
            'tabs'     => collect(Reports::TABS)
                ->filter(fn ($t, $key) => $ownOnly ? in_array($key, ['build', 'mine'], true) : (($key !== 'mine' || $ownPro) && $available($key)))
                ->map(fn ($t, $key) => ['key' => $key, 'label' => $t['label'], 'locked' => $t['advanced'] && !$advanced])->values(),
            'own_only' => $ownOnly,
            'periods'  => collect(Reports::PERIODS)->map(fn ($label, $key) => ['value' => (string) $key, 'label' => $label])->values(),
            'branches' => $branches,
            'branch_id' => $branchId,
            'branch_locked' => (bool) $limit,
            'range'    => [
                'period'    => $period,
                'from'      => $range['from']->toDateString(),
                'to'        => $range['to']->copy()->subDay()->toDateString(),
                'prev_from' => $range['prev_from']->toDateString(),
                'prev_to'   => $range['prev_to']->copy()->subDay()->toDateString(),
                'days'      => $range['days'],
            ],
            'advanced' => $advanced,
            'money'    => $money,
            'currency' => Currency::of($tenant),
            'locked'   => $locked,
            'data'     => $data,
        ];
    }

    private function hide(array $summary, bool $money): array
    {
        return $money ? $summary : array_merge($summary, array_fill_keys(self::MONEY['sales'], null));
    }
}
