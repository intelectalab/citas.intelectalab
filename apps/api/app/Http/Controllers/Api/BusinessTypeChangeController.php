<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditEvent;
use App\Models\BusinessType;
use App\Models\Tenant;
use App\Models\TenantSetting;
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

    public const UNDOABLE = ['tenant.business_profile_applied', 'tenant.business_type_changed'];

    public function lastChange(string $tenant)
    {
        $tenant = Tenant::findOrFail($tenant);

        return response()->json(['change' => $this->presentChange($this->lastUndoable($tenant))]);
    }

    public function undo(Request $request, string $tenant)
    {
        $tenant = Tenant::findOrFail($tenant);
        $event = $this->lastUndoable($tenant);

        abort_unless($event !== null, 422, 'Esta empresa no tiene un cambio del rubro para deshacer.');

        $before = (array) $event->before_data;
        $current = ['business_type_id' => $tenant->business_type_id, 'business_profile' => $tenant->business_profile, 'modules_off' => $tenant->settings instanceof TenantSetting ? $tenant->settings->modules_off : null];

        \Illuminate\Support\Facades\DB::transaction(function () use ($tenant, $before) {
            if (array_key_exists('business_type_id', $before) && $before['business_type_id'] && BusinessType::whereKey($before['business_type_id'])->exists()) {
                $tenant->business_type_id = $before['business_type_id'];
                $tenant->unsetRelation('businessType');
            }

            if (array_key_exists('business_profile', $before)) {
                $tenant->business_profile = $before['business_profile'];
                $tenant->business_profile_synced_at = now();
            }

            $tenant->save();

            if (array_key_exists('modules_off', $before) && is_array($before['modules_off'])) {
                $tenant->settings()->updateOrCreate([], ['modules_off' => $before['modules_off']]);
                $tenant->unsetRelation('settings');
            }
        });

        AuditEvent::record($request, 'tenant.business_profile_undone', $tenant, $current, array_intersect_key($before, $current) + ['undoes' => $event->id]);

        try {
            foreach (\App\Support\Notifier::adminIds($tenant->id) as $userId) {
                \App\Support\Notifier::send($tenant->id, $userId, 'business_type.applied', 'Se deshizo un cambio de tu rubro', 'El equipo de la plataforma volvió tu configuración a como estaba antes del último cambio del rubro. Revisa que siga como la necesitas.', '/settings', 'tenant', $tenant->id, 'business-type-undone:' . $event->id);
            }
        } catch (\Throwable $e) {
            report($e);
        }

        $installed = (array) (((array) $event->after_data)['installed'] ?? []);

        return response()->json([
            'message' => array_filter($installed)
                ? 'Listo: la empresa volvió a como estaba. Los servicios y salas que se instalaron con el rubro siguen en su catálogo; quítalos desde su panel si no los quiere.'
                : 'Listo: la empresa volvió a como estaba antes del último cambio del rubro.',
            'change'  => $this->presentChange($this->lastUndoable($tenant)),
        ]);
    }

    private function lastUndoable(Tenant $tenant): ?AuditEvent
    {
        return \App\Support\Rls::bypass(function () use ($tenant) {
            $last = \App\Platform\AllTenants::query(AuditEvent::class, fn ($q) => $q
                ->where('entity_type', 'tenant')
                ->where('entity_id', $tenant->id)
                ->whereIn('action', [...self::UNDOABLE, 'tenant.business_profile_undone'])
                ->orderByDesc('created_at')->orderByDesc('id')
                ->first());

            if (!$last || !in_array($last->action, self::UNDOABLE, true)) {
                return null;
            }

            $before = (array) $last->before_data;

            return array_key_exists('business_profile', $before) ? $last : null;
        });
    }

    private function presentChange(?AuditEvent $event): ?array
    {
        if (!$event) {
            return null;
        }

        $after = (array) $event->after_data;

        return [
            'id'     => $event->id,
            'action' => $event->action === 'tenant.business_type_changed' ? 'type_changed' : 'applied',
            'label'  => $event->action === 'tenant.business_type_changed' ? 'Cambio de rubro' : 'Cambios del rubro aplicados',
            'parts'  => array_values(array_filter((array) ($after['parts'] ?? []), 'is_string')),
            'at'     => $event->created_at->toIso8601String(),
        ];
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
