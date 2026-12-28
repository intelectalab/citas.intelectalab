<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SaasModule;
use App\Models\Tenant;
use App\Support\Audit;
use App\Support\Courtesies;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class PlatformCourtesyController extends Controller
{
    public function store(Request $request, string $tenant)
    {
        $tenant = Tenant::whereNull('deleted_at')->findOrFail($tenant);
        $max = Courtesies::config()['max_days'];
        $values = $request->validate([
            'module' => ['required', 'string', Rule::exists('saas_modules', 'key')],
            'days'   => "nullable|integer|min:1|max:{$max}",
            'note'   => 'nullable|string|max:200',
        ], [
            'module.exists' => 'Ese módulo no existe.',
            'days.min'      => 'Elige por lo menos 1 día.',
            'days.max'      => "Una cortesía dura como máximo {$max} días.",
            'days.integer'  => 'Escribe los días con un número entero.',
        ]);

        $module = SaasModule::where('key', $values['module'])->firstOrFail();
        $row = Courtesies::give($tenant, $module, (int) ($values['days'] ?? $max), $values['note'] ?? null, $request->user());

        Audit::log($request, 'tenant.courtesy_given', [
            'tenant' => $tenant->id, 'entity_type' => 'tenant', 'entity_id' => $tenant->id, 'entity_label' => $tenant->name,
            'after'  => ['module' => $module->name, 'ends_at' => $row->ends_at, 'note' => $row->note],
        ]);

        return response()->json(['module' => $module->key, 'ends_at' => Carbon::parse($row->ends_at)->toIso8601String()], 201);
    }

    public function destroy(Request $request, string $tenant, string $module)
    {
        $tenant = Tenant::findOrFail($tenant);
        $row = Courtesies::end($tenant, $module);
        abort_unless($row !== null, 404, 'Esa cortesía ya terminó.');
        $name = SaasModule::where('key', $module)->value('name') ?? $module;

        Audit::log($request, 'tenant.courtesy_ended', [
            'tenant' => $tenant->id, 'entity_type' => 'tenant', 'entity_id' => $tenant->id, 'entity_label' => $tenant->name,
            'before' => ['module' => $name, 'ends_at' => $row->ends_at],
        ]);

        return response()->json(['module' => $module]);
    }
}
