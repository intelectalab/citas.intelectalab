<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Audit;
use App\Support\DataExports;
use App\Support\PlatformMargin;
use App\Support\PlatformReports;
use App\Support\Reports;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class PlatformMarginController extends Controller
{
    private function range(Request $request): array
    {
        $values = $request->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from'], [
            'to.after_or_equal' => 'La fecha final no puede ser anterior a la inicial.',
        ]);
        $zone = PlatformReports::ZONE;
        $from = isset($values['from']) ? Carbon::parse($values['from'], $zone)->startOfDay() : now($zone)->startOfMonth();
        $to = isset($values['to']) ? Carbon::parse($values['to'], $zone)->startOfDay()->addDay() : now($zone)->startOfDay()->addDay();
        abort_if($to->lte($from), 422, 'La fecha final no puede ser anterior a la inicial.');
        abort_if($from->diffInDays($to) > Reports::MAX_DAYS, 422, 'Elige un periodo de hasta un año.');

        return [$from, $to];
    }

    public function show(Request $request)
    {
        return response()->json(PlatformMargin::report(...$this->range($request)));
    }

    public function export(Request $request)
    {
        $report = PlatformMargin::report(...$this->range($request));
        $title = 'Mensajería y ganancia';
        Audit::log($request, DataExportController::ACTION, [
            'entity_type'  => 'platform.message_margin',
            'entity_label' => $title,
            'after'        => ['title' => $title, 'format' => 'xlsx', 'scope' => 'filtered', 'rows' => count($report['by_tenant']), 'from' => $report['from'], 'to' => $report['to']],
        ]);

        return response(DataExports::xlsx(PlatformMargin::sheets($report)), 200, [
            'Content-Type'        => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="mensajeria-y-ganancia.xlsx"',
        ]);
    }
}
