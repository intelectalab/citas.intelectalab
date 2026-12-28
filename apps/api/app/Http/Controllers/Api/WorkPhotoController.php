<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenant;
use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Support\Access;
use App\Support\Audit;
use App\Support\Files;
use App\Support\HealthData;
use App\Support\Microsite;
use App\Support\PhotoFiles;
use App\Support\Rls;
use App\Support\RuleCatalog;
use App\Support\WorkPhotos;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WorkPhotoController extends Controller
{
    use ResolvesTenant;

    private function tenant(Request $request): Tenant
    {
        $with = ['settings', 'activeSubscription.plan'];
        $own = $request->user() instanceof \App\Models\User ? Access::ownProfessionalId($request->user()) : null;

        return $own !== null && Str::isUuid($own) ? $this->currentTenant($request, $with) : $this->permittedTenant($request, 'professionals.view', $with);
    }

    public function index(Request $request)
    {
        $tenant = $this->tenant($request);
        $filters = $request->validate([
            'professional_id' => 'nullable|uuid', 'service_id' => 'nullable|uuid', 'status' => 'nullable|in:published,private', 'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:60',
        ]);
        $own = Access::ownProfessionalId($request->user());
        $page = WorkPhotos::detailed(WorkPhotos::query($tenant, $request->user()))
            ->when($filters['professional_id'] ?? null, fn ($q, $id) => $q->where('w.professional_id', $id))
            ->when($filters['service_id'] ?? null, fn ($q, $id) => $q->where('w.service_id', $id))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('w.published', $status === 'published'))
            ->orderByDesc('w.created_at')->orderByDesc('w.id')->paginate((int) ($filters['per_page'] ?? WorkPhotos::PER_PAGE));

        return response()->json([
            'items'     => array_map(WorkPhotos::present(...), $page->items()),
            'meta'      => ['page' => $page->currentPage(), 'pages' => $page->lastPage(), 'total' => $page->total(), 'per_page' => $page->perPage()],
            'used'      => DB::table('work_photos')->where('tenant_id', $tenant->id)->count(),
            'max'       => WorkPhotos::MAX,
            'public_limit' => WorkPhotos::PUBLIC_LIMIT,
            'sensitive' => HealthData::sensitive($tenant),
            'can_publish' => $this->publishes($request, $tenant),
            'own_professional_id' => $own !== null && Str::isUuid($own) ? $own : null,
            'site_active' => Microsite::live($tenant),
            'professionals' => $this->professionals($request, $tenant),
            'services'  => DB::table('services')->where('tenant_id', $tenant->id)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    private function rules(Tenant $tenant): array
    {
        return [
            'service_id'  => ['nullable', 'uuid', Rule::exists('services', 'id')->where('tenant_id', $tenant->id)],
            'customer_id' => ['nullable', 'uuid', Rule::exists('customers', 'id')->where('tenant_id', $tenant->id)->whereNull('deleted_at')],
            'caption'     => 'nullable|string|max:160',
            'consent'     => 'nullable|boolean',
            'published'   => 'nullable|boolean',
        ];
    }

    private const MESSAGES = [
        'professional_id.required' => 'Elige quién hizo el trabajo.',
        'professional_id.exists'   => 'Elige quién hizo el trabajo.',
        'service_id.exists'        => 'Ese servicio ya no existe.',
        'customer_id.exists'       => 'Esa persona ya no está en tus clientes.',
        'caption.max'              => 'El texto admite hasta 160 letras.',
    ];

    private function professionals(Request $request, Tenant $tenant): array
    {
        $own = Access::ownProfessionalId($request->user());
        $limit = Access::branchLimit($request->user());

        return DB::table('professionals')->where('tenant_id', $tenant->id)->when($own !== null, fn ($q) => $q->where('id', $own))
            ->orderBy('display_name')->get(['id', 'display_name as name'])
            ->filter(fn ($p) => $own !== null || !$limit || Access::worksAt($p->id, (string) $limit))->values()->all();
    }

    private function assertProfessional(Request $request, Tenant $tenant, string $id): void
    {
        $user = $request->user();
        $own = Access::ownProfessionalId($user);
        $limit = Access::branchLimit($user);
        $allowed = $own !== null ? $own === $id : (!$limit || Access::worksAt($id, (string) $limit));

        if (!$allowed || !DB::table('professionals')->where('tenant_id', $tenant->id)->where('id', $id)->exists()) {
            throw ValidationException::withMessages(['professional_id' => $own !== null ? 'Solo puedes subir fotos de tus propios trabajos.' : 'Elige quién hizo el trabajo.']);
        }
    }

    private function publishes(Request $request, Tenant $tenant): bool
    {
        return Access::ownProfessionalId($request->user()) === null || (bool) RuleCatalog::value($tenant, 'booking.staff_photos');
    }

    private function permission(Request $request, Tenant $tenant, array $row, ?object $before): array
    {
        $consent = (bool) $row['consent'];
        $published = $consent && $row['published'];

        if ($row['published'] && !$consent && ($before === null || !$before->published)) {
            throw ValidationException::withMessages(['published' => WorkPhotos::NEEDS_CONSENT]);
        }

        if ($published && $row['customer_id'] === null && HealthData::sensitive($tenant)) {
            throw ValidationException::withMessages(['customer_id' => WorkPhotos::NEEDS_CUSTOMER]);
        }

        if ($published && !$before?->published && !$this->publishes($request, $tenant)) {
            throw ValidationException::withMessages(['published' => 'En tu negocio, las fotos las publica otra persona. Guárdala sin publicar.']);
        }

        $samePerson = $before && $before->consent && $before->customer_id === $row['customer_id'];

        return [
            'consent'    => $consent,
            'consent_at' => $consent ? ($samePerson ? $before->consent_at : now()) : null,
            'consent_by' => $consent ? ($samePerson ? $before->consent_by : $request->user()->id) : null,
            'published'  => $published,
        ];
    }

    public function store(Request $request)
    {
        $tenant = $this->tenant($request);
        $values = $request->validate([
            'professional_id' => 'required|uuid',
            'after'           => 'required|' . PhotoFiles::RULE,
            'before'          => 'nullable|' . PhotoFiles::RULE,
        ] + $this->rules($tenant), self::MESSAGES + ['after.required' => 'Sube la foto del resultado.'] + PhotoFiles::messages('after') + PhotoFiles::messages('before'));
        $this->assertProfessional($request, $tenant, $values['professional_id']);

        if (DB::table('work_photos')->where('tenant_id', $tenant->id)->count() >= WorkPhotos::MAX) {
            throw ValidationException::withMessages(['after' => 'Llegaste al máximo de ' . number_format(WorkPhotos::MAX) . ' fotos. Quita alguna para subir otra.']);
        }

        $row = [
            'service_id' => $values['service_id'] ?? null, 'customer_id' => $values['customer_id'] ?? null, 'caption' => trim((string) ($values['caption'] ?? '')) ?: null,
            'consent' => (bool) ($values['consent'] ?? false), 'published' => (bool) ($values['published'] ?? false),
        ];
        $row = $this->permission($request, $tenant, $row, null) + $row;
        $paths = [];

        try {
            $paths['after_path'] = WorkPhotos::store($tenant, $values['after'], 'after');
            $paths['before_path'] = isset($values['before']) ? WorkPhotos::store($tenant, $values['before'], 'before') : null;
            $id = (string) Str::uuid();
            DB::table('work_photos')->insert($row + $paths + ['id' => $id, 'tenant_id' => $tenant->id, 'professional_id' => $values['professional_id'], 'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);
        } catch (\Throwable $e) {
            PhotoFiles::delete(...array_values($paths));

            throw $e;
        }

        $this->done($request, $tenant, $id, 'work_photo.created', null, ['publicada' => $row['published'], 'permiso' => $row['consent']]);

        return response()->json($this->one($request, $tenant, $id) + ['message' => $row['published'] ? 'Foto guardada y publicada en tu página.' : 'Foto guardada. Solo la ve tu equipo.'], 201);
    }

    public function update(Request $request, string $photo)
    {
        $tenant = $this->tenant($request);
        $before = $this->row($request, $tenant, $photo);
        $values = $request->validate(['professional_id' => 'sometimes|required|uuid'] + $this->rules($tenant), self::MESSAGES);

        if (isset($values['professional_id']) && $values['professional_id'] !== $before->professional_id) {
            $this->assertProfessional($request, $tenant, $values['professional_id']);
        }

        $keep = fn (string $key) => array_key_exists($key, $values) ? $values[$key] : $before->{$key};
        $consent = (bool) $keep('consent');
        $row = [
            'professional_id' => $keep('professional_id'), 'service_id' => $keep('service_id'), 'customer_id' => $keep('customer_id'),
            'caption' => trim((string) $keep('caption')) ?: null, 'consent' => $consent, 'published' => (bool) $keep('published'),
        ];

        if (!$consent && $request->boolean('published')) {
            throw ValidationException::withMessages(['published' => WorkPhotos::NEEDS_CONSENT]);
        }

        $row = $this->permission($request, $tenant, $row, $before) + $row;
        DB::table('work_photos')->where('id', $before->id)->update($row + ['updated_at' => now()]);
        $this->done($request, $tenant, $before->id, 'work_photo.updated', ['publicada' => (bool) $before->published, 'permiso' => (bool) $before->consent], ['publicada' => $row['published'], 'permiso' => $row['consent']]);

        return response()->json($this->one($request, $tenant, $before->id) + [
            'message' => $before->published && !$row['published'] ? 'La foto dejó de verse en tu página.' : (!$before->published && $row['published'] ? 'Foto publicada en tu página.' : 'Cambios guardados.'),
        ]);
    }

    public function destroy(Request $request, string $photo)
    {
        $tenant = $this->tenant($request);
        $row = $this->row($request, $tenant, $photo);
        WorkPhotos::erase([$row]);
        $this->done($request, $tenant, $row->id, 'work_photo.deleted', ['publicada' => (bool) $row->published], null);

        return response()->json(['message' => 'Foto eliminada.']);
    }

    public function file(string $photo, string $side)
    {
        $path = Rls::bypass(fn () => DB::table('work_photos')->where('id', $photo)->value("{$side}_path"));
        abort_unless($path && Files::disk()->exists($path), 404, 'Esta foto ya no existe.');

        return Files::serve($path, ['Cache-Control' => 'private, max-age=600']);
    }

    private function row(Request $request, Tenant $tenant, string $photo): object
    {
        $row = WorkPhotos::query($tenant, $request->user())->where('w.id', $photo)->first(['w.*']);
        abort_unless($row !== null, 404, 'Esta foto ya no existe.');

        return $row;
    }

    private function one(Request $request, Tenant $tenant, string $id): array
    {
        return WorkPhotos::present(WorkPhotos::detailed(WorkPhotos::query($tenant, $request->user()))->where('w.id', $id)->first());
    }

    private function done(Request $request, Tenant $tenant, string $id, string $action, ?array $before, ?array $after): void
    {
        Microsite::forget($tenant->id);
        Audit::log($request, $action, ['tenant' => $tenant->id, 'entity_type' => 'work_photo', 'entity_id' => $id, 'entity_label' => 'Foto de un trabajo', 'before' => $before, 'after' => $after]);
    }
}
