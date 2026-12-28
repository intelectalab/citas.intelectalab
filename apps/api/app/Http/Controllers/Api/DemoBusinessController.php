<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Audit;
use App\Support\Captcha;
use App\Support\DemoBusinesses;
use App\Support\Person;
use Illuminate\Http\Request;

class DemoBusinessController extends Controller
{
    public function open(Request $request)
    {
        abort_unless(DemoBusinesses::settings()['page'] && DemoBusinesses::panelOn(), 404, 'El panel de ejemplo no está disponible por ahora.');
        $slug = $request->validate(['rubro' => 'required|string|max:60'], ['rubro.required' => 'Elige un rubro.'])['rubro'];
        $type = DemoBusinesses::types()->firstWhere('slug', $slug);
        abort_unless($type !== null, 404, 'No encontramos ese rubro.');
        Captcha::assert($request, 'signup');

        return response()->json(DemoBusinesses::open($type), 201)->header('Cache-Control', 'no-store');
    }

    public function show()
    {
        $settings = DemoBusinesses::settings();

        return response()->json([
            'page'        => (bool) $settings['page'],
            'panel'       => DemoBusinesses::panelOn(),
            'minutes'     => (int) $settings['minutes'],
            'max_open'    => (int) $settings['max_open'],
            'per_hour'    => (int) $settings['per_hour'],
            'max_changes' => (int) $settings['max_changes'],
            'reviewed_at' => $settings['reviewed_at'],
            'reviewed_by' => $settings['reviewed_by'],
            'businesses'  => DemoBusinesses::listed(),
            'open_now'    => DemoBusinesses::query()->where('demo_expires_at', '>', now())->count(),
        ]);
    }

    public function save(Request $request)
    {
        $values = $request->validate([
            'page'        => 'required|boolean',
            'panel'       => 'required|boolean',
            'minutes'     => 'required|integer|min:5|max:60',
            'max_open'    => 'required|integer|min:1|max:100',
            'per_hour'    => 'required|integer|min:1|max:20',
            'max_changes' => 'required|integer|min:10|max:300',
            'accept_review' => 'nullable|boolean',
        ], [
            'minutes.*'     => 'La prueba dura entre 5 y 60 minutos.',
            'max_open.*'    => 'Pon entre 1 y 100 paneles abiertos a la vez.',
            'per_hour.*'    => 'Pon entre 1 y 20 paneles por conexión cada hora.',
            'max_changes.*' => 'Pon entre 10 y 300 cambios por prueba.',
        ]);
        $before = DemoBusinesses::settings();
        $reviewed = $before['reviewed_at'] !== null;

        if ($values['panel'] && !$values['page']) {
            return response()->json(['message' => 'Para mostrar el panel, primero enciende los negocios de ejemplo.', 'errors' => ['panel' => ['Para mostrar el panel, primero enciende los negocios de ejemplo.']]], 422);
        }

        if ($values['panel'] && !Captcha::on('signup')) {
            $message = 'Para encender el panel, primero configura el captcha en Integraciones y actívalo en Registro de empresas.';

            return response()->json(['message' => $message, 'errors' => ['panel' => [$message]]], 422);
        }

        if ($values['panel'] && !$reviewed && empty($values['accept_review'])) {
            return response()->json(['message' => 'Antes de encender el panel, confirma que leíste la revisión de seguridad.', 'errors' => ['accept_review' => ['Confirma que leíste la revisión de seguridad.']]], 422);
        }

        if ($values['panel'] && !$reviewed) {
            $values += ['reviewed_at' => now()->toIso8601String(), 'reviewed_by' => Person::name($request->user())];
        }

        unset($values['accept_review']);
        DemoBusinesses::save($values);

        if ($values['page'] && DemoBusinesses::missing()) {
            set_time_limit(300);
            DemoBusinesses::rebuild();
        }

        if (!DemoBusinesses::panelOn()) {
            DemoBusinesses::cleanup(true);
        }

        $label = fn (array $row) => ['pagina' => $row['page'] ? 'Encendida' : 'Apagada', 'panel' => $row['panel'] ? 'Encendido' : 'Apagado', 'minutos' => (int) $row['minutes'], 'abiertos_a_la_vez' => (int) $row['max_open'], 'por_conexion' => (int) $row['per_hour'], 'cambios' => (int) $row['max_changes']];
        [$b, $a] = Audit::changed($label($before), $label(DemoBusinesses::settings()));
        Audit::log($request, 'web.demo_businesses_changed', ['before' => $b ?: null, 'after' => $a ?: null]);

        return $this->show();
    }
}
