<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Audit;
use App\Support\DataExports;
use App\Support\PlatformReportQuery;
use App\Support\PlatformSavedReports;
use App\Support\ReportSchedules;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class PlatformReportBuilderController extends Controller
{
    public function options()
    {
        return response()->json(PlatformReportQuery::options());
    }

    public function query(Request $request)
    {
        return response()->json(PlatformReportQuery::from($request->json()->all())->run());
    }

    public function rows(Request $request)
    {
        $data = $request->validate(['query' => 'required|array', 'key' => 'required|string|max:120', 'page' => 'sometimes|integer|min:1|max:10000']);

        return response()->json(PlatformReportQuery::from($data['query'])->detail($data['key'], (int) ($data['page'] ?? 1)));
    }

    public function export(Request $request)
    {
        $data = $request->validate(['query' => 'required|array', 'name' => 'nullable|string|max:80']);
        $query = PlatformReportQuery::from($data['query']);
        $title = trim((string) ($data['name'] ?? '')) ?: $query->title();
        $sheets = $query->sheets($title);
        Audit::log($request, DataExportController::ACTION, [
            'entity_type'  => 'platform.reports',
            'entity_label' => $title,
            'after'        => ['title' => $title, 'format' => 'xlsx', 'scope' => 'filtered', 'rows' => count($sheets[0]['rows']) - 1, 'filters' => $query->texts()],
        ]);

        return response(DataExports::xlsx($sheets), 200, [
            'Content-Type'        => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="' . (Str::slug($title) ?: 'reporte') . '.xlsx"',
        ]);
    }

    public function saved(Request $request)
    {
        return response()->json(['items' => PlatformSavedReports::listFor($request->user())]);
    }

    private function data(Request $request, string $rule): array
    {
        return $request->validate([
            'name'       => [$rule, 'string', 'max:80', 'regex:/\S/u'],
            'shared'     => 'sometimes|boolean',
            'definition' => [$rule, 'array'],
        ], ['name.required' => 'Ponle un nombre al reporte.', 'name.regex' => 'Ponle un nombre al reporte.']);
    }

    public function store(Request $request)
    {
        return response()->json(PlatformSavedReports::create($request->user(), $this->data($request, 'required')), 201);
    }

    public function update(Request $request, string $report)
    {
        return response()->json(PlatformSavedReports::update($request->user(), $report, $this->data($request, 'sometimes')));
    }

    public function destroy(Request $request, string $report)
    {
        PlatformSavedReports::delete($request->user(), $report);

        return response()->noContent();
    }

    public function schedule(Request $request, string $report)
    {
        $data = $request->validate([
            'frequency'        => ['required', Rule::in(array_keys(ReportSchedules::FREQUENCIES))],
            'recipients'       => 'required|array|min:1|max:' . ReportSchedules::MAX_RECIPIENTS,
            'recipients.*'     => 'required|string|email|max:250',
            'confirm_external' => 'sometimes|boolean',
        ], ['recipients.required' => 'Escribe al menos un correo.', 'recipients.max' => 'Puedes enviar a ' . ReportSchedules::MAX_RECIPIENTS . ' correos como máximo.', 'recipients.*.email' => 'Revisa los correos: uno no está bien escrito.']);
        $saved = PlatformSavedReports::schedule($request->user(), $report, $data);
        Audit::log($request, ReportSchedules::AUDIT, [
            'entity_type'  => 'platform.reports',
            'entity_label' => $saved['name'],
            'after'        => ['title' => $saved['name'], 'frequency' => ReportSchedules::FREQUENCIES[$data['frequency']], 'recipients' => $saved['schedule']['recipients']],
        ]);

        return response()->json($saved);
    }

    public function unschedule(Request $request, string $report)
    {
        return response()->json(PlatformSavedReports::unschedule($request->user(), $report));
    }
}
