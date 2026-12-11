<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Specialty;
use App\Support\Audit;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SpecialtyController extends Controller
{
    private function present(Specialty $specialty): array
    {
        return [
            'id'                  => $specialty->id,
            'tenant_id'           => $specialty->tenant_id,
            'name'                => $specialty->name,
            'description'         => $specialty->description,
            'professionals_count' => (int) ($specialty->professionals_count ?? $specialty->professionals()->count()),
        ];
    }

    private function assertUniqueName(string $tenantId, string $name, ?string $ignoreId = null): void
    {
        $taken = Specialty::where('tenant_id', $tenantId)
            ->whereRaw('lower(trim(name)) = ?', [mb_strtolower($name)])
            ->when($ignoreId, fn ($q, $id) => $q->where('id', '!=', $id))
            ->value('name');

        if ($taken !== null) {
            throw ValidationException::withMessages(['name' => 'Ya existe la especialidad «' . trim((string) $taken) . '».']);
        }
    }

    private function validated(Request $request, bool $partial = false): array
    {
        $request->merge(['name' => is_string($request->input('name')) ? trim(preg_replace('/\s+/u', ' ', $request->input('name'))) : $request->input('name')]);

        return $request->validate([
            'name'        => ($partial ? 'sometimes|' : '') . 'required|string|max:150',
            'description' => 'nullable|string|max:255',
        ], [
            'name.required' => 'Escribe el nombre de la especialidad.',
            'name.max'      => 'El nombre es muy largo: usa hasta 150 letras.',
        ]);
    }

    public function index(Request $request)
    {
        $currentUser = $request->user();

        if (!$currentUser || !$currentUser->tenant_id) {
            return response()->json([]);
        }

        $query = Specialty::where('tenant_id', $currentUser->tenant_id)->withCount('professionals');

        if ($request->filled('search')) {
            \App\Support\Search::contains($query, 'name', (string) $request->input('search'));
        }

        return response()->json($query->orderBy('name', 'asc')->get()->map(fn (Specialty $specialty) => $this->present($specialty))->values());
    }

    public function store(Request $request)
    {
        $currentUser = $request->user();

        if (!$currentUser || !$currentUser->tenant_id) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $validated = $this->validated($request);
        $this->assertUniqueName($currentUser->tenant_id, $validated['name']);

        $specialty = Specialty::create([
            'id' => (string) Str::uuid(),
            'tenant_id' => $currentUser->tenant_id,
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
        ]);

        return response()->json($this->present($specialty), 201);
    }

    public function show(Request $request, $id)
    {
        $currentUser = $request->user();

        $specialty = Specialty::where('tenant_id', $currentUser->tenant_id)->withCount('professionals')
            ->findOrFail($id);

        return response()->json($this->present($specialty));
    }

    public function update(Request $request, $id)
    {
        $currentUser = $request->user();

        $specialty = Specialty::where('tenant_id', $currentUser->tenant_id)
            ->findOrFail($id);

        $validated = $this->validated($request, true);

        if (isset($validated['name'])) {
            $this->assertUniqueName($currentUser->tenant_id, $validated['name'], $specialty->id);
        }

        $before = $specialty->name;
        $specialty->update($validated);

        if ($before !== $specialty->name) {
            Audit::log($request, 'specialty.renamed', [
                'tenant'       => $currentUser->tenant_id,
                'entity_type'  => 'specialty',
                'entity_id'    => $specialty->id,
                'entity_label' => $specialty->name,
                'before'       => ['name' => $before],
                'after'        => ['name' => $specialty->name],
            ]);
        }

        return response()->json($this->present($specialty->loadCount('professionals')));
    }

    public function destroy(Request $request, $id)
    {
        $currentUser = $request->user();

        $specialty = Specialty::where('tenant_id', $currentUser->tenant_id)
            ->findOrFail($id);

        $count = $specialty->professionals()->count();
        $specialty->professionals()->detach();
        $specialty->delete();
        Audit::log($request, 'specialty.deleted', [
            'tenant'       => $currentUser->tenant_id,
            'entity_type'  => 'specialty',
            'entity_id'    => $specialty->id,
            'entity_label' => $specialty->name,
            'before'       => array_filter(['name' => $specialty->name, 'professionals' => $count ?: null]),
        ]);

        return response()->json(['message' => 'Especialidad eliminada.', 'professionals' => $count]);
    }
}
