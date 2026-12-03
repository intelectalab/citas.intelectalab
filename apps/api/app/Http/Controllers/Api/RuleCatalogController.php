<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Support\RuleCatalog;
use Illuminate\Http\Request;

class RuleCatalogController extends Controller
{
    private function tenant(Request $request): Tenant
    {
        $user = $request->user();

        abort_unless($user->tenant_id && $user->allows('settings.view'), 403, 'Tu cuenta no tiene permiso para ver la configuración de la empresa.');

        return $user->tenant->load(['businessType', 'settings']);
    }

    public function index(Request $request)
    {
        $tenant = $this->tenant($request);

        return response()->json([
            'groups' => RuleCatalog::GROUPS,
            'rules'  => RuleCatalog::all($tenant),
        ]);
    }

    public function update(Request $request, string $key)
    {
        $tenant = $this->tenant($request);
        abort_unless(isset(RuleCatalog::RULES[$key]), 404, 'Esa regla no existe.');
        $request->validate(['value' => 'present']);

        RuleCatalog::save($request, $tenant, $key, $request->input('value'));

        return response()->json(['rule' => collect(RuleCatalog::all($tenant->fresh(['businessType', 'settings'])))->firstWhere('key', $key)]);
    }

    public function reset(Request $request, string $key)
    {
        $tenant = $this->tenant($request);
        abort_unless(isset(RuleCatalog::RULES[$key]), 404, 'Esa regla no existe.');

        RuleCatalog::reset($request, $tenant, $key);

        return response()->json(['rule' => collect(RuleCatalog::all($tenant->fresh(['businessType', 'settings'])))->firstWhere('key', $key)]);
    }
}
