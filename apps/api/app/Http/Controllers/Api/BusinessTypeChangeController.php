<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BusinessType;
use App\Models\Tenant;
use App\Support\BusinessTemplateVersions;
use App\Support\BusinessTypeChange;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BusinessTypeChangeController extends Controller
{
    public function preview(Request $request, string $tenant)
    {
        $tenant = Tenant::findOrFail($tenant);
        $validated = $request->validate([
            'business_type_id' => ['required', 'uuid', Rule::exists('business_types', 'id')],
            'install_template' => 'sometimes|boolean',
        ]);

        return response()->json(BusinessTypeChange::preview($tenant, BusinessType::findOrFail($validated['business_type_id']), $request->boolean('install_template')));
    }

    public function versions(string $businessType)
    {
        $type = BusinessType::findOrFail($businessType);

        return response()->json(['ready' => BusinessTemplateVersions::ready(), 'versions' => BusinessTemplateVersions::list($type)]);
    }

    public function version(string $businessType, string $version)
    {
        $type = BusinessType::findOrFail($businessType);

        return response()->json(BusinessTemplateVersions::show($type, $version));
    }

    public function restore(Request $request, string $businessType, string $version)
    {
        $type = BusinessType::findOrFail($businessType);
        $type = BusinessTemplateVersions::restore($request, $type, $version);

        return response()->json($type->makeVisible('template')->toArray() + ['message' => 'Listo: el rubro volvió a esa versión. Las empresas que ya existen no cambian hasta que les apliques los cambios.']);
    }
}
