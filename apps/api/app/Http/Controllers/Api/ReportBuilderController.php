<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\ReportBuilder;
use App\Support\ReportSchedules;
use App\Support\SavedReports;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ReportBuilderController extends Controller
{
    public static function focused(Request $request, array $query): array
    {
        $id = $request->header('X-Branch-Id');

        if (!is_string($id) || !Str::isUuid($id) || (isset($query['filters']) && !is_array($query['filters']))) {
            return $query;
        }

        if (DB::table('branches')->where('tenant_id', $request->user()->tenant_id)->where('id', $id)->exists()) {
            $query['filters'] = ['branch_id' => $id] + ($query['filters'] ?? []);
        }

        return $query;
    }

    public function query(Request $request)
    {
        return response()->json(ReportBuilder::run($request->user(), self::focused($request, $request->json()->all())));
    }

    public function rows(Request $request)
    {
        $data = $request->validate([
            'query'  => 'required|array',
            'key'    => 'required|string|max:60',
            'cursor' => 'nullable|string|max:200',
        ]);

        return response()->json(ReportBuilder::rows($request->user(), self::focused($request, $data['query']), $data['key'], $data['cursor'] ?? null));
    }

    public function saved(Request $request)
    {
        return response()->json(['items' => SavedReports::listFor($request->user())]);
    }

    public function storeSaved(Request $request)
    {
        return response()->json(SavedReports::create($request->user(), $this->savedData($request, true)), 201);
    }

    public function updateSaved(Request $request, string $savedReport)
    {
        return response()->json(SavedReports::update($request->user(), $savedReport, $this->savedData($request, false)));
    }

    public function destroySaved(Request $request, string $savedReport)
    {
        SavedReports::delete($request->user(), $savedReport);

        return response()->noContent();
    }

    private function savedData(Request $request, bool $new): array
    {
        $rule = $new ? 'required' : 'sometimes';

        return $request->validate([
            'name'       => [$rule, 'string', 'max:80', 'regex:/\S/u'],
            'shared'     => 'sometimes|boolean',
            'definition' => [$rule, 'array'],
        ], ['name.required' => 'Ponle un nombre al reporte.', 'name.regex' => 'Ponle un nombre al reporte.', 'name.max' => 'El nombre puede tener hasta 80 letras.']);
    }

    public function schedules(Request $request)
    {
        return response()->json(['items' => ReportSchedules::listFor($request->user())]);
    }

    public function storeSchedule(Request $request)
    {
        return response()->json(ReportSchedules::save($request->user(), $this->scheduleData($request), null, $request), 201);
    }

    public function updateSchedule(Request $request, string $reportSchedule)
    {
        return response()->json(ReportSchedules::save($request->user(), $this->scheduleData($request), $reportSchedule, $request));
    }

    public function destroySchedule(Request $request, string $reportSchedule)
    {
        ReportSchedules::delete($request->user(), $reportSchedule);

        return response()->noContent();
    }

    private function scheduleData(Request $request): array
    {
        return $request->validate([
            'saved_report_id'  => 'required|uuid',
            'frequency'        => ['required', Rule::in(array_keys(ReportSchedules::FREQUENCIES))],
            'format'           => 'required|in:xlsx,pdf',
            'recipients'       => 'required|array|min:1|max:' . ReportSchedules::MAX_RECIPIENTS,
            'recipients.*'     => 'required|string|email|max:250',
            'active'           => 'sometimes|boolean',
            'confirm_external' => 'sometimes|boolean',
        ], [
            'recipients.required' => 'Escribe al menos un correo.',
            'recipients.min'      => 'Escribe al menos un correo.',
            'recipients.max'      => 'Puedes enviar a ' . ReportSchedules::MAX_RECIPIENTS . ' correos como máximo.',
            'recipients.*.email'  => 'Revisa los correos: uno no está bien escrito.',
        ]);
    }
}
