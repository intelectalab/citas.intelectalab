<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditEvent;
use App\Models\BusinessType;
use App\Models\SaasModule;
use App\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class BusinessTypeController extends Controller
{
    public function index(Request $request)
    {
        $query = BusinessType::withCount('tenants');

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                \App\Support\Search::contains($q, 'name', (string) $search);
                \App\Support\Search::orContains($q, 'slug', (string) $search);
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        $types = $query->orderBy('sort_order')->get()->makeVisible('template');
        $types->each(fn (BusinessType $type) => $type->setAttribute('outdated_tenants_count', count($this->outdatedTenants($type))));

        return response()->json($types);
    }

    public function show(string $id)
    {
        $type = BusinessType::withCount('tenants')->findOrFail($id)->makeVisible('template');
        $type->setAttribute('outdated_tenants_count', count($this->outdatedTenants($type)));
        $type->setAttribute('has_factory', (bool) \App\Support\BusinessTemplates::factoryOf($type));

        return response()->json($type);
    }

    public function tenants(string $id)
    {
        $type = BusinessType::findOrFail($id);
        $catalog = \App\Support\BusinessProfileChanges::catalog();

        $tenants = Tenant::with('settings')->where('business_type_id', $type->id)->orderBy('name')->get()->map(function (Tenant $tenant) use ($type, $catalog) {
            $changes = \App\Support\BusinessProfileChanges::of($tenant, $type, $catalog);
            $outdated = \App\Support\BusinessProfileChanges::real($changes);

            return [
                'id'        => $tenant->id,
                'name'      => $tenant->name,
                'status'    => $tenant->status,
                'synced_at' => $tenant->business_profile_synced_at,
                'outdated'  => $outdated,
                'changes'   => $outdated ? $changes : [],
            ];
        });

        return response()->json($tenants);
    }

    public function apply(Request $request, string $id)
    {
        $type = BusinessType::findOrFail($id);

        $validated = $request->validate([
            'tenant_ids'   => 'required|array|min:1',
            'tenant_ids.*' => ['uuid', Rule::exists('tenants', 'id')->where('business_type_id', $type->id)],
            'parts'        => 'sometimes|array|min:1',
            'parts.*'      => [Rule::in(Tenant::PROFILE_PARTS)],
        ], [
            'tenant_ids.*.exists' => 'Una de las empresas no pertenece a este rubro.',
        ]);

        $parts = $validated['parts'] ?? Tenant::PROFILE_PARTS;
        $catalog = \App\Support\BusinessProfileChanges::catalog();
        $applied = 0;

        foreach (Tenant::whereIn('id', $validated['tenant_ids'])->get() as $tenant) {
            $changed = array_values(array_intersect(\App\Support\BusinessProfileChanges::parts($tenant, $type, $catalog), $parts));

            if (empty($changed)) {
                continue;
            }

            $before = $tenant->business_profile;
            $tenant->fillBusinessProfile($parts)->save();
            $applied++;

            AuditEvent::record($request, 'tenant.business_profile_applied', $tenant, ['business_profile' => $before], [
                'business_profile' => $tenant->business_profile,
                'parts' => $changed,
            ]);

            self::notifyApplied($tenant, $type, $changed);
        }

        return response()->json([
            'message' => $applied === 1 ? 'Se actualizó 1 empresa.' : "Se actualizaron {$applied} empresas.",
            'applied' => $applied,
        ]);
    }

    private static function notifyApplied(Tenant $tenant, BusinessType $type, array $parts): void
    {
        $labels = ['vocabulary' => 'los nombres que usa el sistema (por ejemplo «Cliente» o «Paciente»)', 'default_rules' => 'las reglas de operación', 'dependents' => 'los dependientes (hijos, mascotas u otros a cargo)'];
        $list = array_values(array_intersect_key($labels, array_flip($parts)));
        $text = count($list) > 1 ? implode(', ', array_slice($list, 0, -1)) . ' y ' . end($list) : ($list[0] ?? '');

        try {
            foreach (\App\Support\Notifier::adminIds($tenant->id) as $userId) {
                \App\Support\Notifier::send($tenant->id, $userId, 'business_type.applied', 'Se actualizó la configuración de tu rubro', "El equipo de la plataforma actualizó {$text} según el rubro {$type->name}. Revisa que siga como la necesitas.", in_array('default_rules', $parts, true) ? '/settings/reglas' : '/settings', 'tenant', $tenant->id, 'business-type-applied:' . $tenant->id . ':' . now()->format('YmdHi'));
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function outdatedTenants(BusinessType $type): array
    {
        $catalog = \App\Support\BusinessProfileChanges::catalog();

        return Tenant::with('settings')->where('business_type_id', $type->id)->get()
            ->map(fn (Tenant $tenant) => ['id' => $tenant->id, 'parts' => \App\Support\BusinessProfileChanges::parts($tenant, $type, $catalog)])
            ->filter(fn ($row) => !empty($row['parts']))
            ->values()
            ->all();
    }

    public function store(Request $request)
    {
        $validated = $this->validated($request);

        if (empty($validated['slug'])) {
            $validated['slug'] = Str::slug($validated['name']);
        }

        $type = BusinessType::create($validated);
        \App\Support\Audit::log($request, 'business_type.created', ['entity_type' => 'business_type', 'entity_id' => $type->id, 'entity_label' => $type->name]);

        return response()->json($type->refresh()->makeVisible('template'), 201);
    }

    public function update(Request $request, string $id)
    {
        $type = BusinessType::findOrFail($id);
        $validated = $this->validated($request, $type);
        [$was, $now] = \App\Support\Audit::changed($type->only(array_keys($validated)), $validated);
        $type->update($validated);

        if ($now) {
            \App\Support\Audit::log($request, 'business_type.updated', ['entity_type' => 'business_type', 'entity_id' => $type->id, 'entity_label' => $type->name, 'before' => $was, 'after' => $now]);
        }

        $type->loadCount('tenants');
        $type->setAttribute('outdated_tenants_count', count($this->outdatedTenants($type)));
        $type->setAttribute('has_factory', (bool) \App\Support\BusinessTemplates::factoryOf($type));

        return response()->json($type->makeVisible('template'));
    }

    public function reset(Request $request, string $id)
    {
        $type = BusinessType::findOrFail($id);
        $before = $type->only(['template', 'default_rules', 'modules_off', 'vocabulary', 'dependents']);
        $type = \App\Support\BusinessTemplates::reset($type);

        \App\Support\Audit::log($request, 'business_type.reset', ['entity_type' => 'business_type', 'entity_id' => $type->id, 'entity_label' => $type->name, 'before' => ['plantilla' => count($before['template']['categories'] ?? []) . ' categorías'], 'after' => ['plantilla' => count($type->template['categories'] ?? []) . ' categorías']]);

        $type->loadCount('tenants');
        $type->setAttribute('outdated_tenants_count', count($this->outdatedTenants($type)));

        return response()->json($type->makeVisible('template')->toArray() + ['has_factory' => true, 'message' => 'Listo: el rubro volvió a su plantilla de fábrica. Las empresas que ya existen no cambian.']);
    }

    public function destroy(Request $request, string $id)
    {
        $type = BusinessType::findOrFail($id);

        if (Tenant::where('business_type_id', $type->id)->exists()) {
            return response()->json([
                'message' => 'No se puede eliminar el rubro porque hay empresas que lo usan. Puedes desactivarlo para que no aparezca en el registro.',
            ], 422);
        }

        $type->delete();
        \App\Support\Audit::log($request, 'business_type.deleted', ['entity_type' => 'business_type', 'entity_id' => $type->id, 'entity_label' => $type->name]);

        return response()->json(['message' => 'Rubro eliminado correctamente']);
    }

    public function roleCatalog()
    {
        return response()->json(\App\Support\Access::rubroRolesCatalog());
    }

    public function ruleCatalog()
    {
        return response()->json([
            'groups' => \App\Support\RuleCatalog::GROUPS,
            'rules'  => \App\Support\RuleCatalog::templateCatalog(),
        ]);
    }

    private function validated(Request $request, ?BusinessType $type = null): array
    {
        $optionalModules = SaasModule::where('is_core', false)->pluck('key')->all();
        $required = $type ? 'sometimes|required' : 'required';

        $validated = $request->validate([
            'name'        => "$required|string|max:150",
            'short_name'  => "$required|string|max:80",
            'slug'        => ['nullable', 'string', 'max:50', 'alpha_dash', Rule::unique('business_types', 'slug')->ignore($type?->id)],
            'description' => 'nullable|string|max:500',
            'icon'        => 'nullable|string|max:50',
            'color'       => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'sort_order'  => 'sometimes|integer|min:0',
            'status'      => ['sometimes', Rule::in(['active', 'inactive'])],
            'group'       => ['nullable', Rule::in(BusinessType::GROUPS)],

            'vocabulary'   => 'sometimes|array',
            'vocabulary.*' => 'nullable|string|max:40',

            'modules_off'   => 'sometimes|array',
            'modules_off.*' => ['string', 'distinct', Rule::in($optionalModules)],

            'default_rules'   => 'sometimes|array',
            'default_rules.*' => ['nullable', fn ($attribute, $value, $fail) => is_scalar($value) || $fail('Cada regla debe ser un número, un texto o verdadero/falso.')],

            'dependents'          => 'sometimes|array',
            'dependents.enabled'  => 'sometimes|boolean',
            'dependents.kind'     => 'nullable|string|max:50',
            'dependents.required' => 'sometimes|boolean',

            'template'                                              => 'sometimes|array',
            'template.categories'                                   => 'sometimes|array',
            'template.categories.*.name'                            => 'required|string|max:120|distinct',
            'template.categories.*.services'                        => 'sometimes|array',
            'template.categories.*.services.*.name'                 => 'required|string|max:150',
            'template.categories.*.services.*.code'                 => 'nullable|string|max:30',
            'template.categories.*.services.*.duration_minutes'     => 'required|integer|min:1',
            'template.categories.*.services.*.price'                => 'required|numeric|min:0',
            'template.categories.*.services.*.buffer_after_minutes' => 'sometimes|integer|min:0',
            'template.categories.*.services.*.uses_record'          => 'sometimes|boolean',
            'template.categories.*.services.*.requires_deposit'     => 'sometimes|boolean',
            'template.categories.*.services.*.online_booking'       => 'sometimes|boolean',
            'template.categories.*.services.*.is_virtual'           => 'sometimes|boolean',
            'template.categories.*.services.*.kind'                 => ['sometimes', Rule::in(['individual', 'group'])],
            'template.categories.*.services.*.capacity'             => 'sometimes|integer|min:1',
            'template.categories.*.services.*.recall'               => 'sometimes|array',
            'template.categories.*.services.*.recall.label'         => 'required_with:template.categories.*.services.*.recall|string|max:150',
            'template.categories.*.services.*.recall.days'          => 'required_with:template.categories.*.services.*.recall|integer|min:1',
            'template.categories.*.services.*.active'               => 'sometimes|boolean',
            'template.categories.*.services.*.rooms'                => 'sometimes|array',
            'template.categories.*.services.*.rooms.*'              => 'string|max:60',
            'template.rooms'                                        => 'sometimes|array|max:40',
            'template.rooms.*.name'                                 => 'required|string|max:100',
            'template.rooms.*.type'                                 => 'nullable|string|max:60',
            'template.rooms.*.kind'                                 => ['sometimes', Rule::in(['room', 'equipment'])],
            'template.packages'                                     => 'sometimes|array|max:30',
            'template.packages.*.name'                              => 'required|string|max:150',
            'template.packages.*.price'                             => 'required|numeric|min:0',
            'template.packages.*.validity_days'                     => 'required|integer|min:1|max:3650',
            'template.packages.*.items'                             => 'required|array|min:1',
            'template.packages.*.items.*.code'                      => 'required|string|max:30',
            'template.packages.*.items.*.sessions'                  => 'required|integer|min:1|max:200',
            'template.memberships'                                  => 'sometimes|array|max:30',
            'template.memberships.*.name'                           => 'required|string|max:150',
            'template.memberships.*.price'                          => 'required|numeric|min:0',
            'template.memberships.*.discount_percent'               => 'sometimes|numeric|min:0|max:100',
            'template.memberships.*.items'                          => 'sometimes|array',
            'template.memberships.*.items.*.code'                   => 'required|string|max:30',
            'template.memberships.*.items.*.sessions'               => 'required|integer|min:1|max:99',
            'template.record_template'                              => 'nullable|array',
            'template.record_template.name'                         => 'required_with:template.record_template|string|max:150',
            'template.record_template.fields'                       => 'sometimes|array',
            'template.record_template.fields.*.key'                 => 'required|string|max:60',
            'template.record_template.fields.*.label'               => 'required|string|max:150',
            'template.record_template.fields.*.type'                => ['required', Rule::in(['text', 'textarea', 'number', 'select', 'multiselect', 'date', 'boolean', 'scale', 'odontogram', 'next_control'])],
        ], [
            'modules_off.*.in' => 'Ese módulo no existe o es un módulo base, que no se puede apagar.',
            'color.regex'      => 'El color debe tener el formato #RRGGBB.',
            'template.packages.*.items.required' => 'Cada paquete necesita al menos un servicio.',
            'template.packages.*.items.min'      => 'Cada paquete necesita al menos un servicio.',
            'template.rooms.*.name.required'     => 'Escribe el nombre de cada sala o equipo.',
        ]);

        if (isset($validated['vocabulary'])) {
            $validated['vocabulary'] = collect($validated['vocabulary'])
                ->only(array_keys(Tenant::DEFAULT_VOCABULARY))
                ->map(fn ($value) => trim((string) $value))
                ->filter()
                ->all();
        }

        if (isset($validated['modules_off'])) {
            $validated['modules_off'] = array_values($validated['modules_off']);
        }

        if (array_key_exists('dependents', $validated)) {
            $dependents = $validated['dependents'];
            $validated['dependents'] = !empty($dependents['enabled'])
                ? ['enabled' => true, 'kind' => $dependents['kind'] ?? null, 'required' => !empty($dependents['required'])]
                : [];
        }

        if ($request->has('template')) {
            $validated['template'] = $request->input('template') ?: [];

            if ($validated['template'] !== []) {
                \App\Support\TemplateSchema::assertValid($validated['template']);
            }
        }

        if ($request->has('default_rules')) {
            $validated['default_rules'] = \App\Support\RuleCatalog::validateTemplate((array) ($request->input('default_rules') ?: []));
        }

        return $validated;
    }
}
