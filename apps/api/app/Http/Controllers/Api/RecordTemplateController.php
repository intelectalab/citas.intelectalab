<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CareRecord;
use App\Models\RecordTemplate;
use App\Models\Service;
use App\Models\Tenant;
use App\Support\Audit;
use App\Support\RecordFields;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RecordTemplateController extends Controller
{
    private function tenant(Request $request, bool $mustAdmin = false): Tenant
    {
        $user = $request->user();
        abort_unless($user->tenant, 403);
        abort_if(
            $mustAdmin && !$user->allows('record_templates.create') && !$user->allows('record_templates.edit') && !$user->allows('record_templates.delete'),
            403,
            'Tu cuenta no tiene permiso para cambiar las plantillas de ficha.',
        );

        return $user->tenant;
    }

    public function index(Request $request)
    {
        $tenant = $this->tenant($request);

        $templates = RecordTemplate::where('tenant_id', $tenant->id)
            ->with('services:id')
            ->withCount('records')
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();

        $outdated = $this->outdatedDrafts($tenant->id);
        $owner = $templates->flatMap(fn (RecordTemplate $t) => $t->services->mapWithKeys(fn ($s) => [$s->id => $t->id]));

        return response()->json([
            'can_edit'  => $request->user()->allows('record_templates.edit'),
            'templates' => $templates->map(fn (RecordTemplate $t) => $this->present($t, $outdated[$t->id] ?? 0)),
            'services'  => Service::where('tenant_id', $tenant->id)
                ->where('kind', Service::KIND_INDIVIDUAL)
                ->with('category:id,name')
                ->orderBy('name')
                ->get()
                ->map(fn (Service $s) => [
                    'id'          => $s->id,
                    'name'        => $s->name,
                    'category'    => $s->category?->name,
                    'template_id' => $owner[$s->id] ?? null,
                ]),
        ]);
    }

    public function store(Request $request)
    {
        $tenant = $this->tenant($request, true);
        $data = $this->validated($request, $tenant);

        $template = DB::transaction(function () use ($tenant, $data) {
            $template = RecordTemplate::create([
                'tenant_id'       => $tenant->id,
                'name'            => $data['name'],
                'description'     => $data['description'],
                'fields'          => $data['fields'],
                'consent_text'    => $data['consent_text'],
                'require_consent' => $data['require_consent'],
                'is_default'      => !RecordTemplate::where('tenant_id', $tenant->id)->exists(),
                'status'          => $data['status'] ?? 'active',
            ] + (RecordTemplate::confidentialReady() ? ['is_confidential' => $data['is_confidential']] : []));

            $this->syncServices($template, $data['service_ids']);

            return $template;
        });

        Audit::log($request, 'record_template.created', [
            'tenant'       => $tenant->id,
            'entity_type'  => 'record_template',
            'entity_id'    => $template->id,
            'entity_label' => $template->name,
            'after'        => array_filter($this->auditable($template->fresh()), fn ($value) => $value !== null && $value !== []),
        ]);

        return response()->json($this->present($template->fresh()->load('services:id')->loadCount('records')), 201);
    }

    public function update(Request $request, string $recordTemplate)
    {
        $tenant = $this->tenant($request, true);
        $template = RecordTemplate::where('tenant_id', $tenant->id)->findOrFail($recordTemplate);
        $data = $this->validated($request, $tenant, $template);
        $auditBefore = $this->auditable($template);

        DB::transaction(function () use ($template, $data) {
            $fieldsChanged = $template->fields != $data['fields'];

            $template->update([
                'name'            => $data['name'],
                'description'     => $data['description'],
                'fields'          => $data['fields'],
                'consent_text'    => $data['consent_text'],
                'require_consent' => $data['require_consent'],
                'version'         => $template->version + ($fieldsChanged ? 1 : 0),
                'status'          => $data['status'] ?? $template->status,
            ] + (RecordTemplate::confidentialReady() ? ['is_confidential' => $data['is_confidential']] : []));

            $this->syncServices($template, $data['service_ids']);
        });

        [$from, $to] = Audit::changed($auditBefore, $this->auditable($template->fresh()));

        if ($from || $to) {
            Audit::log($request, 'record_template.updated', [
                'tenant'       => $tenant->id,
                'entity_type'  => 'record_template',
                'entity_id'    => $template->id,
                'entity_label' => $template->name,
                'before'       => $from,
                'after'        => $to,
            ]);
        }

        return response()->json($this->present($template->fresh()->load('services:id')->loadCount('records'), $this->outdatedDrafts($tenant->id, $template->id)[$template->id] ?? 0));
    }

    public function destroy(Request $request, string $recordTemplate)
    {
        $tenant = $this->tenant($request, true);
        $template = RecordTemplate::where('tenant_id', $tenant->id)->findOrFail($recordTemplate);

        $template->delete();
        Audit::log($request, 'record_template.deleted', [
            'tenant'       => $tenant->id,
            'entity_type'  => 'record_template',
            'entity_id'    => $template->id,
            'entity_label' => $template->name,
        ]);

        return response()->json(['message' => 'Plantilla eliminada correctamente']);
    }

    private function validated(Request $request, Tenant $tenant, ?RecordTemplate $template = null): array
    {
        $validated = $request->validate([
            'name'             => ['required', 'string', 'max:150', Rule::unique('record_templates', 'name')->where('tenant_id', $tenant->id)->ignore($template?->id)],
            'description'      => 'nullable|string|max:255',
            'fields'           => 'present|array|max:60',
            'fields.*.key'     => 'nullable|string|max:60',
            'fields.*.label'   => 'nullable|string|max:150',
            'fields.*.type'    => ['required', Rule::in(RecordFields::TYPES)],
            'consent_text'     => 'nullable|string|max:5000',
            'require_consent'  => 'boolean',
            'is_confidential'  => 'boolean',
            'active'           => 'nullable|boolean',
            'service_ids'      => 'present|array',
            'service_ids.*'    => 'uuid',
        ], [
            'name.required' => 'Ponle nombre a la ficha.',
            'name.unique'   => 'Ya tienes una ficha con ese nombre.',
        ]);

        $fields = RecordFields::clean($request->input('fields', []));

        if ($problems = RecordFields::problems($fields)) {
            throw ValidationException::withMessages(['fields' => $problems[0]]);
        }

        $consent = trim((string) ($validated['consent_text'] ?? ''));

        if (!empty($validated['require_consent']) && $consent === '') {
            throw ValidationException::withMessages(['consent_text' => 'Escribe el texto del consentimiento o desmarca que es obligatorio.']);
        }

        $serviceIds = Service::where('tenant_id', $tenant->id)->whereIn('id', $validated['service_ids'])->pluck('id')->all();

        return [
            'name'            => trim($validated['name']),
            'description'     => trim((string) ($validated['description'] ?? '')) ?: null,
            'fields'          => $fields,
            'consent_text'    => $consent ?: null,
            'require_consent' => !empty($validated['require_consent']),
            'service_ids'     => $serviceIds,
            'is_confidential' => !empty($validated['is_confidential']),
            'status'          => array_key_exists('active', $validated) && $validated['active'] !== null ? ($validated['active'] ? 'active' : 'inactive') : null,
        ];
    }

    private function auditable(RecordTemplate $template): array
    {
        return [
            'name'            => $template->name,
            'description'     => $template->description,
            'fields_count'    => count($template->fields ?? []),
            'version'         => $template->version,
            'require_consent' => (bool) $template->require_consent,
            'consent_text'    => $template->consent_text ? mb_strimwidth($template->consent_text, 0, 160, '…') : null,
            'is_confidential' => (bool) ($template->is_confidential ?? false),
            'status'          => $template->status === 'inactive' ? 'Inactiva' : 'Activa',
            'services'        => DB::table('record_template_services')
                ->join('services', 'services.id', '=', 'record_template_services.service_id')
                ->where('record_template_services.record_template_id', $template->id)
                ->orderBy('services.name')
                ->pluck('services.name')
                ->all(),
        ];
    }

    private function syncServices(RecordTemplate $template, array $serviceIds): void
    {
        DB::table('record_template_services')
            ->where('tenant_id', $template->tenant_id)
            ->where(fn ($q) => $q->where('record_template_id', $template->id)->orWhereIn('service_id', $serviceIds))
            ->delete();

        DB::table('record_template_services')->insert(array_map(fn ($serviceId) => [
            'tenant_id'          => $template->tenant_id,
            'record_template_id' => $template->id,
            'service_id'         => $serviceId,
        ], $serviceIds));
    }

    private function outdatedDrafts(string $tenantId, ?string $templateId = null): array
    {
        $templates = RecordTemplate::where('tenant_id', $tenantId)
            ->when($templateId, fn ($q) => $q->whereKey($templateId))
            ->get(['id', 'name', 'fields', 'consent_text'])
            ->keyBy('id');

        return CareRecord::where('tenant_id', $tenantId)
            ->where('status', CareRecord::DRAFT)
            ->whereIn('record_template_id', $templates->keys())
            ->get(['id', 'record_template_id', 'template_snapshot', 'template_name', 'consent_text'])
            ->filter(function (CareRecord $record) use ($templates) {
                $template = $templates[$record->record_template_id];

                return ($record->template_snapshot ?? []) != ($template->fields ?? [])
                    || $record->template_name !== $template->name
                    || $record->consent_text !== $template->consent_text;
            })
            ->countBy('record_template_id')
            ->all();
    }

    private function present(RecordTemplate $template, int $outdated = 0): array
    {
        return [
            'id'              => $template->id,
            'name'            => $template->name,
            'description'     => $template->description,
            'fields'          => $template->fields ?? [],
            'consent_text'    => $template->consent_text,
            'require_consent' => $template->require_consent,
            'is_default'      => $template->is_default,
            'version'         => $template->version,
            'service_ids'     => $template->services->pluck('id')->values(),
            'records_count'   => $template->records_count ?? 0,
            'is_confidential' => (bool) ($template->is_confidential ?? false),
            'active'          => $template->status !== 'inactive',
            'outdated_drafts' => $outdated,
        ];
    }
}
