<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Audit;
use App\Support\Queues;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

class QueueMonitorController extends Controller
{
    public function index()
    {
        abort_unless(Queues::ready(), 503, 'Falta actualizar la base de datos para ver los trabajos en segundo plano: ejecuta php artisan migrate.');

        return response()->json(Queues::overview());
    }

    public function retry(Request $request, string $job)
    {
        abort_unless(Queues::ready() && DB::table('failed_jobs')->where('uuid', $job)->exists(), 404, 'Ese trabajo ya no está en la lista de fallidos.');
        Artisan::call('queue:retry', ['id' => [$job]]);
        Audit::log($request, 'platform.job_retried', ['after' => ['trabajo' => $job]]);

        return response()->json(['message' => 'Listo: el trabajo volvió a la cola y se intentará de nuevo.'] + Queues::overview());
    }

    public function retryAll(Request $request)
    {
        abort_unless(Queues::ready(), 503);
        $count = DB::table('failed_jobs')->count();

        if ($count > 0) {
            Artisan::call('queue:retry', ['id' => ['all']]);
            Audit::log($request, 'platform.job_retried', ['after' => ['trabajos' => $count]]);
        }

        return response()->json(['message' => $count ? "Listo: {$count} trabajos volvieron a la cola." : 'No hay trabajos fallidos.'] + Queues::overview());
    }

    public function destroy(Request $request, string $job)
    {
        abort_unless(Queues::ready(), 503);
        $deleted = DB::table('failed_jobs')->where('uuid', $job)->delete();
        abort_unless($deleted > 0, 404, 'Ese trabajo ya no está en la lista de fallidos.');
        Audit::log($request, 'platform.job_discarded', ['after' => ['trabajo' => $job]]);

        return response()->json(['message' => 'Se quitó el trabajo de la lista.'] + Queues::overview());
    }
}
