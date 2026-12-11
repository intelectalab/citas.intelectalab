<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerDependent;
use App\Models\Professional;
use App\Models\Recall;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use App\Support\AppointmentFlow;
use App\Support\AppointmentScheduler;
use App\Support\Audit;
use App\Support\Search;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RecallController extends Controller
{
    private const RELATIONS = [
        'customer:id,code,first_name,last_name,phone,email,deleted_at',
        'dependent:id,name,species',
        'service:id,name',
        'professional:id,display_name',
        'appointment:id,code,starts_at,status,branch_id',
        'appointment.branch:id,timezone',
        'sourceAppointment:id,code',
    ];

    private function tenant(Request $request): Tenant
    {
        $tenant = $request->user()->tenant;
        abort_unless($tenant, 403);

        return $tenant;
    }

    private function ownProfessionalId(User $user): ?string
    {
        if ($user->isTenantAdmin() || !$user->roles()->where('slug', 'professional')->exists()) {
            return null;
        }

        return Professional::where('tenant_id', $user->tenant_id)->where('user_id', $user->id)->value('id') ?? 'none';
    }

    private function today(Tenant $tenant): Carbon
    {
        return now($tenant->zone())->startOfDay();
    }

    private static function closedMoment(): string
    {
        return Recall::closedAtReady() ? 'coalesce(recalls.closed_at, recalls.updated_at)' : 'recalls.updated_at';
    }

    public function index(Request $request)
    {
        $tenant = $this->tenant($request);
        $own = $this->ownProfessionalId($request->user());

        $validated = $request->validate([
            'view'            => 'nullable|in:open,booked,closed',
            'customer_id'     => 'nullable|uuid',
            'service_id'      => 'nullable|uuid',
            'professional_id' => 'nullable|uuid',
            'search'          => 'nullable|string|max:100',
            'card'            => 'nullable|in:overdue,week,later,notified',
        ]);

        $view = $validated['view'] ?? 'open';
        $statuses = match ($view) {
            'booked' => [Recall::BOOKED],
            'closed' => Recall::CLOSED,
            default  => Recall::OPEN,
        };

        $recallsQuery = Recall::where('tenant_id', $tenant->id)
            ->whereIn('status', $statuses)
            ->whereHas('customer', fn ($q) => $q->whereNull('deleted_at'))
            ->when($own ?? ($validated['professional_id'] ?? null), fn ($q, $id) => $q->where('professional_id', $id))
            ->when(\App\Support\Access::branchLimit($request->user()), fn ($q, $branch) => self::inBranch($q, $branch))
            ->when($validated['customer_id'] ?? null, fn ($q, $id) => $q->where('customer_id', $id))
            ->when($validated['service_id'] ?? null, fn ($q, $id) => $q->where('service_id', $id))
            ->when($validated['search'] ?? null, function ($q, $search) {
                $q->where(function ($q) use ($search) {
                    Search::contains($q, 'label', $search);
                    $q->orWhereHas('customer', function ($q) use ($search) {
                        $q->where(function ($q) use ($search) {
                            Search::contains($q, "coalesce(first_name, '') || ' ' || coalesce(last_name, '')", $search);
                            foreach (['document_number', 'phone', 'code'] as $column) {
                                Search::orContains($q, $column, $search);
                            }
                        });
                    });
                });
            })
            ->with(self::RELATIONS);

        $today = $this->today($tenant);

        if (\App\Support\ListPage::wanted($request)) {
            $day = $today->toDateString();
            $week = $today->copy()->addDays(7)->toDateString();
            $cards = [
                'overdue'  => fn ($q) => $q->where('due_date', '<', $day),
                'week'     => fn ($q) => $q->where('due_date', '>=', $day)->where('due_date', '<=', $week),
                'later'    => fn ($q) => $q->where('due_date', '>', $week),
                'notified' => fn ($q) => $q->where('status', 'notified'),
            ];
            $counts = ['all' => (clone $recallsQuery)->count()] + array_map(fn ($apply) => $apply(clone $recallsQuery)->count(), $cards);
            if ($view === 'open' && ($card = $validated['card'] ?? null)) {
                $cards[$card]($recallsQuery);
            }
            foreach (['from' => '>=', 'to' => '<='] as $edge => $operator) {
                $value = $request->input("due_date_{$edge}");
                if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                    $recallsQuery->where('due_date', $operator, $value);
                }
                $closed = $request->input("closed_at_{$edge}");
                if ($view === 'closed' && is_string($closed) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $closed)) {
                    $recallsQuery->whereRaw("(" . self::closedMoment() . " at time zone ?)::date {$operator} ?", [$today->getTimezone()->getName(), $closed]);
                }
            }
            $sort = [
                'due_date'     => 'recalls.due_date',
                'customer'     => "(select coalesce(c.first_name, '') || ' ' || coalesce(c.last_name, '') from customers c where c.id = recalls.customer_id)",
                'label'        => 'lower(recalls.label)',
                'service'      => '(select sv.name from services sv where sv.id = recalls.service_id)',
                'professional' => '(select p.display_name from professionals p where p.id = recalls.professional_id)',
                'status'       => 'recalls.status',
                'closed_at'    => self::closedMoment(),
            ];
            $id = (string) $request->input('sort', '');
            if (isset($sort[$id])) {
                $recallsQuery->orderByRaw("{$sort[$id]} " . \App\Support\ListPage::direction($request) . ' nulls last');
                \App\Support\ListPage::then($recallsQuery, $request, $sort);
            }
            $recallsQuery->when($view === 'closed', fn ($q) => $q->orderByRaw(self::closedMoment() . ' desc'), fn ($q) => $q->orderBy('due_date'))->orderBy('id');
            $page = \App\Support\ListPage::run($recallsQuery, $request, fn ($rows) => $rows->map(fn (Recall $recall) => $this->present($recall, $tenant, $today))->all());

            return response()->json($page + ['counts' => $counts]);
        }

        $recalls = $recallsQuery
            ->when($view === 'closed', fn ($q) => $q->orderByDesc('updated_at'), fn ($q) => $q->orderBy('due_date'))
            ->limit(500)
            ->get();

        return response()->json($recalls->map(fn (Recall $recall) => $this->present($recall, $tenant, $today)));
    }

    public function summary(Request $request)
    {
        $tenant = $this->tenant($request);
        $own = $this->ownProfessionalId($request->user());
        $today = $this->today($tenant)->toDateString();

        $rows = Recall::where('tenant_id', $tenant->id)
            ->whereHas('customer', fn ($q) => $q->whereNull('deleted_at'))
            ->when($own, fn ($q, $id) => $q->where('professional_id', $id))
            ->when(\App\Support\Access::branchLimit($request->user()), fn ($q, $branch) => self::inBranch($q, $branch))
            ->where('due_date', '>=', $this->today($tenant)->subMonths(12)->toDateString())
            ->where(fn ($q) => $q->whereNotIn('status', Recall::OPEN)->orWhere('due_date', '<', $today))
            ->selectRaw('status, count(*) AS total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $total = (int) $rows->sum();
        $booked = (int) ($rows[Recall::BOOKED] ?? 0) + (int) ($rows['done'] ?? 0);

        return response()->json([
            'total'  => $total,
            'booked' => $booked,
            'rate'   => $total > 0 ? (int) round($booked * 100 / $total) : null,
        ]);
    }

    public function store(Request $request)
    {
        $tenant = $this->tenant($request);
        $own = $this->ownProfessionalId($request->user());

        $validated = $request->validate(['customer_id' => 'required|uuid'] + $this->rules(), $this->messages());

        $customer = Customer::where('tenant_id', $tenant->id)->findOrFail($validated['customer_id']);
        $links = $this->links($tenant, $customer, $validated, $own);

        $label = trim($validated['label']);
        $twin = Recall::where('tenant_id', $tenant->id)
            ->where('customer_id', $customer->id)
            ->whereIn('status', [...Recall::OPEN, Recall::BOOKED])
            ->when($links['customer_dependent_id'], fn ($q, $id) => $q->where('customer_dependent_id', $id), fn ($q) => $q->whereNull('customer_dependent_id'))
            ->where(function ($q) use ($label, $links) {
                $q->whereRaw('lower(label) = ?', [mb_strtolower($label)]);
                if ($links['service_id']) {
                    $q->orWhere('service_id', $links['service_id']);
                }
            })
            ->first();

        if ($twin) {
            return response()->json([
                'message' => 'Ya tiene un control abierto igual: «' . $twin->label . '» para el ' . $twin->due_date->format('d/m/Y') . '. Cambia su fecha en lugar de anotarlo otra vez.',
                'code'    => 'DUPLICATE',
                'id'      => $twin->id,
            ], 422);
        }

        $recall = Recall::create($links + [
            'tenant_id'   => $tenant->id,
            'customer_id' => $customer->id,
            'label'       => trim($validated['label']),
            'due_date'    => $validated['due_date'],
            'notes'       => $validated['notes'] ?? null,
            'status'      => Recall::PENDING,
            'created_by'  => $request->user()->id,
        ]);

        return response()->json($this->present($recall->fresh(self::RELATIONS), $tenant, $this->today($tenant)), 201);
    }

    public function update(Request $request, string $recall)
    {
        $tenant = $this->tenant($request);
        $own = $this->ownProfessionalId($request->user());
        $recall = $this->find($tenant, $recall, $own);

        if (!$recall->isOpen()) {
            return response()->json(['message' => 'Este control ya no se puede cambiar: está ' . mb_strtolower(Recall::STATUSES[$recall->status]) . '.', 'code' => 'CLOSED'], 422);
        }

        $validated = $request->validate($this->rules(), $this->messages());
        $links = $this->links($tenant, $recall->customer, $validated, $own);

        $recall->update($links + [
            'label'    => trim($validated['label']),
            'due_date' => $validated['due_date'],
            'notes'    => $validated['notes'] ?? null,
        ]);

        return response()->json($this->present($recall->fresh(self::RELATIONS), $tenant, $this->today($tenant)));
    }

    public function changeStatus(Request $request, string $recall)
    {
        $tenant = $this->tenant($request);
        $recall = $this->find($tenant, $recall, $this->ownProfessionalId($request->user()));

        $validated = $request->validate([
            'status' => ['required', Rule::in([Recall::PENDING, Recall::NOTIFIED, Recall::DONE, Recall::CANCELLED])],
            'reason' => 'nullable|string|max:255',
        ]);

        $to = $validated['status'];

        if ($recall->status === Recall::BOOKED) {
            return response()->json([
                'message' => 'Este control ya tiene una cita. Para cambiarlo, atiende o cancela la cita ' . ($recall->appointment?->code ?? '') . '.',
                'code'    => 'BOOKED',
            ], 422);
        }

        if ($recall->status === $to) {
            return response()->json($this->present($recall, $tenant, $this->today($tenant)));
        }

        $notice = $to === Recall::NOTIFIED ? \App\Support\Messaging::recallNotice($tenant, $recall, $request->user()) : null;

        if (!empty($notice['blocked'])) {
            return response()->json(['message' => $notice['message'], 'code' => 'NOT_SENT'], 422);
        }

        $recall->update([
            'status'        => $to,
            'notified_at'   => match ($to) {
                Recall::NOTIFIED => now(),
                Recall::PENDING  => null,
                default          => $recall->notified_at,
            },
            'closed_reason' => in_array($to, Recall::CLOSED, true) ? (trim((string) ($validated['reason'] ?? '')) ?: null) : null,
        ]);

        if ($to === Recall::CANCELLED) {
            Audit::log($request, 'recall.discarded', array_filter([
                'tenant'       => $tenant->id,
                'entity_type'  => 'recall',
                'entity_id'    => $recall->id,
                'entity_label' => \App\Support\Person::name($recall->customer),
                'branch_id'    => $recall->source_appointment_id ? \Illuminate\Support\Facades\DB::table('appointments')->where('id', $recall->source_appointment_id)->value('branch_id') : null,
                'after'        => array_filter(['recall_label' => $recall->label, 'service' => $recall->service?->name, 'due_date' => $recall->due_date?->format('Y-m-d'), 'reason' => $recall->closed_reason]),
            ], fn ($value) => $value !== null));
        }

        return response()->json($this->present($recall->fresh(self::RELATIONS), $tenant, $this->today($tenant)) + ($notice ? ['notice' => $notice] : []));
    }

    private function find(Tenant $tenant, string $id, ?string $own): Recall
    {
        $recall = Recall::where('tenant_id', $tenant->id)->with(self::RELATIONS)->findOrFail($id);

        \App\Support\Access::outOfScopeIf($own && $recall->professional_id !== $own, 'Este control es de otro profesional.');

        if ($branch = \App\Support\Access::ownBranchLimit(request()->user())) {
            \App\Support\Access::outOfScopeIf(!self::inBranch(Recall::where('id', $recall->id), $branch)->exists(), 'Este control es de un cliente atendido en otra sede. ' . \App\Support\Access::onlyBranch(request()->user()));
        }

        return $recall;
    }

    private static function inBranch($query, string $branch)
    {
        return $query->where(fn ($w) => $w
            ->whereIn('source_appointment_id', DB::table('appointments')->where('branch_id', $branch)->select('id'))
            ->orWhere(fn ($x) => $x->whereNull('source_appointment_id')->where(fn ($y) => $y->whereNull('professional_id')->orWhereIn('professional_id', \App\Support\Access::professionalsAt($branch)))));
    }

    private function rules(): array
    {
        return [
            'label'                 => 'required|string|max:150',
            'due_date'              => 'required|date_format:Y-m-d',
            'customer_dependent_id' => 'nullable|uuid',
            'service_id'            => 'nullable|uuid',
            'professional_id'       => 'nullable|uuid',
            'notes'                 => 'nullable|string|max:1000',
        ];
    }

    private function messages(): array
    {
        return [
            'customer_id.required' => 'Elige a quién hay que hacerle seguimiento.',
            'label.required'       => 'Escribe para qué es el control.',
            'due_date.required'    => 'Indica para cuándo es.',
            'due_date.date_format' => 'La fecha no es válida.',
        ];
    }

    private function links(Tenant $tenant, Customer $customer, array $validated, ?string $own): array
    {
        $serviceId = $validated['service_id'] ?? null;
        $professionalId = $own ?? ($validated['professional_id'] ?? null);
        $dependentId = $validated['customer_dependent_id'] ?? null;

        if ($serviceId) {
            Service::where('tenant_id', $tenant->id)->findOrFail($serviceId);
        }

        if ($professionalId) {
            \App\Support\Access::outOfScopeIf($professionalId === 'none', 'Tu usuario no está vinculado a un profesional.');
            Professional::where('tenant_id', $tenant->id)->findOrFail($professionalId);
        }

        if ($dependentId) {
            if (!$tenant->dependents()['enabled']) {
                $dependentId = null;
            } elseif (!CustomerDependent::where('customer_id', $customer->id)->whereKey($dependentId)->exists()) {
                throw ValidationException::withMessages(['customer_dependent_id' => 'No pertenece a este cliente.']);
            }
        }

        return [
            'service_id'            => $serviceId,
            'professional_id'       => $professionalId,
            'customer_dependent_id' => $dependentId,
        ];
    }

    private function present(Recall $recall, Tenant $tenant, Carbon $today): array
    {
        $customer = $recall->customer;
        $appointment = $recall->appointment;
        $due = Carbon::parse($recall->due_date->format('Y-m-d'), $today->getTimezone());

        return [
            'id'            => $recall->id,
            'label'         => $recall->label,
            'due_date'      => $recall->due_date->format('Y-m-d'),
            'days_left'     => (int) round($today->diffInDays($due, false)),
            'status'        => $recall->status,
            'status_name'   => Recall::STATUSES[$recall->status] ?? $recall->status,
            'notified_at'   => $recall->notified_at?->copy()->setTimezone($today->getTimezone())->format('Y-m-d\TH:i'),
            'notes'         => $recall->notes,
            'closed_reason' => $recall->closed_reason,
            'closed_at'     => in_array($recall->status, Recall::CLOSED, true) ? ($recall->closed_at ?? $recall->updated_at)->copy()->setTimezone($today->getTimezone())->format('Y-m-d\TH:i') : null,
            'origin'        => $recall->care_record_id ? 'record' : ($recall->source_appointment_id ? 'service' : 'manual'),
            'source_code'   => $recall->sourceAppointment?->code,
            'customer'      => $customer ? [
                'id'    => $customer->id,
                'code'  => $customer->code,
                'name'  => \App\Support\Person::name($customer),
                'first_name' => $customer->first_name,
                'last_name'  => $customer->last_name,
                'phone' => $customer->phone,
                'email' => $customer->email,
            ] : null,
            'dependent'     => $recall->dependent ? [
                'id'      => $recall->dependent->id,
                'name'    => $recall->dependent->name,
                'species' => $recall->dependent->species,
            ] : null,
            'service'       => $recall->service ? ['id' => $recall->service->id, 'name' => $recall->service->name] : null,
            'professional'  => $recall->professional ? ['id' => $recall->professional->id, 'display_name' => $recall->professional->display_name] : null,
            'appointment'   => $appointment ? [
                'id'          => $appointment->id,
                'code'        => $appointment->code,
                'status'      => $appointment->status,
                'status_name' => AppointmentFlow::name($tenant, $appointment->status),
                'starts_at'   => $appointment->starts_at->copy()
                    ->setTimezone(AppointmentScheduler::timezone($appointment->branch ?? new \App\Models\Branch(), $tenant))
                    ->format('Y-m-d\TH:i'),
            ] : null,
        ];
    }
}
