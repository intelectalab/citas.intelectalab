<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Support\Audit;
use App\Support\Microsite;
use App\Support\Rls;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PlatformMicrositeController extends Controller
{
    private function payload(): array
    {
        $rollout = Microsite::rollout();

        return $rollout + ['businesses' => Rls::bypass(fn () => Tenant::with('settings')->where('status', 'active')->whereNotNull('slug')->orderBy('name')->get()
            ->map(fn (Tenant $t) => ['id' => $t->id, 'name' => $t->name, 'slug' => $t->slug, 'published' => Microsite::published($t), 'on' => in_array($t->id, $rollout['tenants'], true)])->values()->all())];
    }

    public function show()
    {
        return response()->json($this->payload());
    }

    public function save(Request $request)
    {
        $values = $request->validate([
            'mode'      => ['required', Rule::in(Microsite::MODES)],
            'tenants'   => 'present|array|max:5000',
            'tenants.*' => 'uuid|distinct|exists:tenants,id',
        ], ['tenants.*.exists' => 'Uno de los negocios ya no existe.']);
        $before = Microsite::rollout();
        $after = Microsite::saveRollout($values['mode'], $values['tenants']);
        $flat = fn (array $r) => ['modo' => ['off' => 'Apagado', 'some' => 'Solo algunos negocios', 'all' => 'Todos los negocios'][$r['mode']], 'negocios' => count($r['tenants'])];
        [$b, $a] = Audit::changed($flat($before), $flat($after));
        Audit::log($request, 'platform.microsite_changed', ['before' => $b ?: null, 'after' => $a ?: null]);

        return response()->json($this->payload() + ['message' => 'Cambio guardado.']);
    }
}
