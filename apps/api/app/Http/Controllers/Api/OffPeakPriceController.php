<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenant;
use App\Http\Controllers\Controller;
use App\Models\Service;
use App\Models\Tenant;
use App\Support\Access;
use App\Support\Audit;
use App\Support\Inactive;
use App\Support\QuietHours;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OffPeakPriceController extends Controller
{
    use ResolvesTenant;

    private const DAYS = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];

    public function index(Request $request)
    {
        $tenant = $this->tenant($request);
        $limit = Access::branchLimit($request->user());

        return response()->json([
            'items'       => DB::table('off_peak_prices')->where('tenant_id', $tenant->id)
                ->when($limit, fn ($q, $id) => $q->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $id)))
                ->orderByDesc('active')->orderByDesc('created_at')->get()->map($this->present(...))->values(),
            'suggestions' => QuietHours::suggestions($tenant, $limit),
            'branches'    => DB::table('branches')->where('tenant_id', $tenant->id)->where('status', 'active')
                ->when($limit, fn ($q, $id) => $q->where('id', $id))->orderBy('name')->get(['id', 'name']),
            'services'    => Inactive::skip(Service::where('tenant_id', $tenant->id)->where('kind', Service::KIND_INDIVIDUAL))->orderBy('name')->get()
                ->map(fn (Service $s) => ['id' => $s->id, 'name' => $s->name])->values(),
            'all_branches' => Access::ownBranchLimit($request->user()) === null,
        ]);
    }

    public function store(Request $request)
    {
        $tenant = $this->tenant($request);
        $values = $this->values($request, $tenant);
        $id = (string) Str::uuid();
        DB::table('off_peak_prices')->insert($values + ['id' => $id, 'tenant_id' => $tenant->id, 'created_at' => now(), 'updated_at' => now()]);
        $row = $this->find($tenant, $id);
        $this->audit($request, 'off_peak.created', $row, [], $this->auditable($row));

        return response()->json($this->present($row), 201);
    }

    public function update(Request $request, string $rule)
    {
        $tenant = $this->tenant($request);
        $before = $this->find($tenant, $rule);
        Access::assertBranch($request->user(), $before->branch_id, true);
        $values = $this->values($request, $tenant);
        DB::table('off_peak_prices')->where('tenant_id', $tenant->id)->where('id', $rule)->update($values + ['updated_at' => now()]);
        $row = $this->find($tenant, $rule);
        [$from, $to] = Audit::changed($this->auditable($before), $this->auditable($row));

        if ($to) {
            $this->audit($request, 'off_peak.updated', $row, $from, $to);
        }

        return response()->json($this->present($row));
    }

    public function destroy(Request $request, string $rule)
    {
        $tenant = $this->tenant($request);
        $row = $this->find($tenant, $rule);
        Access::assertBranch($request->user(), $row->branch_id, true);
        DB::table('off_peak_prices')->where('tenant_id', $tenant->id)->where('id', $rule)->delete();
        $this->audit($request, 'off_peak.deleted', $row, $this->auditable($row));

        return response()->noContent();
    }

    private function tenant(Request $request): Tenant
    {
        return $this->currentTenant($request, ['settings', 'activeSubscription.plan']);
    }

    private function find(Tenant $tenant, string $id): object
    {
        $row = DB::table('off_peak_prices')->where('tenant_id', $tenant->id)->where('id', $id)->first();
        abort_unless($row !== null, 404);

        return $row;
    }

    private function values(Request $request, Tenant $tenant): array
    {
        $data = $request->validate([
            'name'          => 'required|string|max:80',
            'branch_id'     => ['nullable', 'uuid', Rule::exists('branches', 'id')->where('tenant_id', $tenant->id)],
            'weekdays'      => 'required|array|min:1|max:7',
            'weekdays.*'    => 'integer|between:0,6|distinct',
            'starts_local'  => 'required|date_format:H:i',
            'ends_local'    => 'required|date_format:H:i|after:starts_local',
            'percent'       => 'required|integer|between:1,90',
            'service_ids'   => 'nullable|array|max:500',
            'service_ids.*' => ['uuid', 'distinct', Rule::exists('services', 'id')->where('tenant_id', $tenant->id)->where('kind', Service::KIND_INDIVIDUAL)],
            'ends_on'       => 'nullable|date_format:Y-m-d',
            'active'        => 'sometimes|boolean',
        ], [
            'name.required'         => 'Ponle un nombre al descuento.',
            'name.max'              => 'El nombre puede tener hasta 80 letras.',
            'branch_id.exists'      => 'Esa sede no es de tu empresa.',
            'weekdays.required'     => 'Elige al menos un día.',
            'weekdays.min'          => 'Elige al menos un día.',
            'starts_local.required' => 'Elige desde qué hora.',
            'ends_local.required'   => 'Elige hasta qué hora.',
            'ends_local.after'      => 'La hora final tiene que ser después de la hora de inicio.',
            'percent.required'      => 'Escribe cuánto baja el precio.',
            'percent.integer'       => 'Escribe el descuento sin decimales.',
            'percent.between'       => 'El descuento va de 1 a 90 %.',
            'service_ids.*.exists'  => 'Uno de los servicios ya no existe. Vuelve a elegirlos.',
            'ends_on.date_format'   => 'Elige una fecha final válida.',
        ]);
        $active = $request->boolean('active', true);

        if ($active && !empty($data['ends_on']) && $data['ends_on'] < now($tenant->zone())->toDateString()) {
            throw ValidationException::withMessages(['ends_on' => 'Esa fecha final ya pasó. Elige otra o apaga el descuento.']);
        }

        Access::assertBranch($request->user(), $data['branch_id'] ?? null, true);
        $weekdays = array_map('intval', $data['weekdays']);
        sort($weekdays);

        return [
            'name'         => trim($data['name']),
            'branch_id'    => $data['branch_id'] ?? null,
            'weekdays'     => json_encode($weekdays),
            'starts_local' => $data['starts_local'],
            'ends_local'   => $data['ends_local'],
            'percent'      => (int) $data['percent'],
            'service_ids'  => !empty($data['service_ids']) ? json_encode(array_values($data['service_ids'])) : null,
            'ends_on'      => $data['ends_on'] ?? null,
            'active'       => $active,
        ];
    }

    private function present(object $row): array
    {
        return [
            'id'           => $row->id,
            'name'         => $row->name,
            'branch_id'    => $row->branch_id,
            'weekdays'     => array_map('intval', (array) json_decode((string) $row->weekdays, true)),
            'starts_local' => $row->starts_local,
            'ends_local'   => $row->ends_local,
            'percent'      => (int) $row->percent,
            'service_ids'  => $row->service_ids === null ? null : json_decode((string) $row->service_ids, true),
            'ends_on'      => $row->ends_on ? substr((string) $row->ends_on, 0, 10) : null,
            'active'       => (bool) $row->active,
            'created_at'   => Carbon::parse($row->created_at)->toIso8601String(),
        ];
    }

    private function auditable(object $row): array
    {
        $services = $row->service_ids === null ? null : (array) json_decode((string) $row->service_ids, true);

        return [
            'name'             => $row->name,
            'off_peak_days'    => implode(', ', array_map(fn ($day) => self::DAYS[(int) $day], (array) json_decode((string) $row->weekdays, true))),
            'off_peak_hours'   => "{$row->starts_local} a {$row->ends_local}",
            'off_peak_percent' => (int) $row->percent . ' %',
            'branch'           => $row->branch_id ? DB::table('branches')->where('id', $row->branch_id)->value('name') : 'Todas las sedes',
            'off_peak_services' => $services === null ? 'Todos los servicios' : DB::table('services')->whereIn('id', $services)->orderBy('name')->pluck('name')->implode(', '),
            'ends_on'          => $row->ends_on ? substr((string) $row->ends_on, 0, 10) : null,
            'active'           => (bool) $row->active,
        ];
    }

    private function audit(Request $request, string $action, object $row, array $before = [], array $after = []): void
    {
        Audit::log($request, $action, array_filter([
            'tenant'       => $request->user()->tenant_id,
            'entity_type'  => 'off_peak_price',
            'entity_id'    => $row->id,
            'entity_label' => $row->name,
            'branch_id'    => $row->branch_id,
            'before'       => $before ?: null,
            'after'        => $after ?: null,
        ], fn ($value) => $value !== null));
    }
}
