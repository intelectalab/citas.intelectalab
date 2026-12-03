<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Audit;
use App\Support\CustomerImport;
use App\Support\DataMigration;
use Illuminate\Http\Request;

class DataMigrationController extends Controller
{
    private function kind(string $kind): string
    {
        abort_unless(isset(DataMigration::KINDS[$kind]), 404);
        abort_unless(DataMigration::ready(), 503, DataMigration::NOT_READY);

        return $kind;
    }

    public function index(Request $request)
    {
        $tenant = $request->user()->tenant;
        abort_unless($tenant instanceof \App\Models\Tenant, 403);

        return response()->json([
            'ready'   => DataMigration::ready(),
            'kinds'   => collect(DataMigration::KINDS)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'history' => DataMigration::history($tenant),
        ]);
    }

    public function template(string $kind)
    {
        return response()->json(DataMigration::template($this->kind($kind)));
    }

    private function analyze(Request $request, string $kind): array
    {
        $tenant = $request->user()->tenant;
        abort_unless($tenant instanceof \App\Models\Tenant, 403);

        $validated = $request->validate([
            'file' => 'required|file|max:5120|mimes:csv,txt,xlsx',
            'mode' => 'nullable|in:update,skip',
        ], [
            'file.required' => 'Elige el archivo.',
            'file.max'      => 'El archivo pesa más de 5 MB. Divídelo en partes más pequeñas.',
            'file.mimes'    => 'El archivo debe ser un Excel (.xlsx) o un CSV.',
        ]);

        \App\Support\Uploads::assertFile($validated['file'], 'file');

        try {
            $rows = CustomerImport::read($validated['file']);
        } catch (\RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        $analysis = DataMigration::analyze($tenant, $kind, $rows, $validated['mode'] ?? 'skip');
        abort_if(isset($analysis['error']), 422, $analysis['error'] ?? '');

        return $analysis;
    }

    public function preview(Request $request, string $kind)
    {
        $analysis = $this->analyze($request, $this->kind($kind));
        $analysis['rows'] = array_map(fn ($row) => array_diff_key($row, ['data' => true, 'match' => true]) + ['exists' => $row['match'] !== null], $analysis['rows']);

        return response()->json($analysis);
    }

    public function store(Request $request, string $kind)
    {
        $kind = $this->kind($kind);
        $analysis = $this->analyze($request, $kind);
        $tenant = $request->user()->tenant;

        if ($analysis['counts']['create'] + $analysis['counts']['update'] === 0) {
            return response()->json(['message' => 'No hay filas nuevas ni datos para actualizar en el archivo.'], 422);
        }

        abort_unless($tenant instanceof \App\Models\Tenant, 403);
        $result = DataMigration::apply($tenant, $kind, $analysis, $request->user());
        $file = $request->file('file')?->getClientOriginalName();
        DataMigration::log($tenant, $kind, $file, $result, $request->user());

        Audit::log($request, 'data.migrated', [
            'tenant'       => $tenant->id,
            'entity_type'  => 'data_import',
            'entity_label' => DataMigration::KINDS[$kind] . ($file ? " · {$file}" : ''),
            'after'        => [
                'Qué'          => DataMigration::KINDS[$kind],
                'Archivo'      => $file,
                'Registrados'  => $result['created'],
                'Actualizados' => $result['updated'],
                'Saltados'     => $result['skipped'],
                'Rechazados'   => count($result['rejected']),
            ],
        ]);

        $rejected = count($result['rejected']);

        return response()->json([
            'message' => 'Listo: ' . self::count($result['created'], 'registrado', 'registrados') . ', ' . self::count($result['updated'], 'actualizado', 'actualizados') . ' y ' . ((int) $result['skipped'] === 1 ? '1 ya estaba' : "{$result['skipped']} ya estaban") . '.' . ($rejected ? ((int) $rejected === 1 ? ' 1 fila no se migró: revisa el detalle.' : " {$rejected} filas no se migraron: revisa el detalle.") : ''),
            'result'  => $result,
        ]);
    }

    private static function count(int $n, string $one, string $many): string
    {
        return $n === 1 ? "1 {$one}" : "{$n} {$many}";
    }
}
