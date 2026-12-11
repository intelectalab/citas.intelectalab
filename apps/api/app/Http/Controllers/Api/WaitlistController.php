<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerDependent;
use App\Models\Professional;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WaitlistEntry;
use App\Support\AppointmentFlow;
use App\Support\AppointmentScheduler;
use App\Support\Audit;
use App\Support\Search;
use App\Support\Waitlist;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Support\Access;

class WaitlistController extends Controller
{
    private const RELATIONS = [
        'customer:id,code,first_name,last_name,phone,email,deleted_at',
        'dependent:id,name,species',
        'service:id,name,duration_minutes,kind',
        'professional:id,display_name',
        'branch:id,name,timezone',
        'appointment:id,code,starts_at,status',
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

    public function index(Request $request)
    {
        $tenant = $this->tenant($request);
        $own = $this->ownProfessionalId($request->user());
        \App\Support\Waitlist::advance($tenant);

        $validated = $request->validate([
            'view'            => 'nullable|in:open,booked,closed',
            'branch_id'       => 'nullable|uuid',
            'service_id'      => 'nullable|uuid',
            'professional_id' => 'nullable|uuid',
            'customer_id'     => 'nullable|uuid',
            'search'          => 'nullable|string|max:100',
            'card'            => 'nullable|in:priority,ending,specific,notified',
        ]);

        Waitlist::expire($tenant);

        $view = $validated['view'] ?? 'open';
        $statuses = match ($view) {
            'booked' => [WaitlistEntry::BOOKED],
            'closed' => WaitlistEntry::CLOSED,
            default  => WaitlistEntry::OPEN,
        };

        $entriesQuery = WaitlistEntry::where('tenant_id', $tenant->id)
            ->whereIn('status', $statuses)
            ->whereHas('customer', fn ($q) => $q->whereNull('deleted_at'))
            ->when($own, fn ($q) => $q->where(fn ($q) => $q->whereNull('professional_id')->orWhere('professional_id', $own)))
            ->when($validated['professional_id'] ?? null, fn ($q, $id) => $q->where('professional_id', $id))
            ->when($validated['branch_id'] ?? null, fn ($q, $id) => $q->where('branch_id', $id))
            ->when(Access::branchLimit($request->user()), fn ($q, $id) => $q->where('branch_id', $id))
            ->when($validated['service_id'] ?? null, fn ($q, $id) => $q->where('service_id', $id))
            ->when($validated['customer_id'] ?? null, fn ($q, $id) => $q->where('customer_id', $id))
            ->when($validated['search'] ?? null, function ($q, $search) {
                $q->whereHas('customer', function ($q) use ($search) {
                    $q->where(function ($q) use ($search) {
                        Search::contains($q, "coalesce(first_name, '') || ' ' || coalesce(last_name, '')", $search);
                        foreach (['document_number', 'phone', 'code'] as $column) {
                            Search::orContains($q, $column, $search);
                        }
                    });
                });
            })
            ->with(self::RELATIONS);

        $today = $this->today($tenant);
        $paged = \App\Support\ListPage::wanted($request);
        $counts = null;

        if ($paged) {
            $openBase = clone $entriesQuery;
            $cards = [
                'priority' => fn ($q) => $q->where('priority', true),
                'ending'   => fn ($q) => $q->whereNotNull('date_to')->where('date_to', '<=', $today->copy()->addDays(3)->format('Y-m-d')),
                'specific' => fn ($q) => $q->whereNotNull('professional_id'),
                'notified' => fn ($q) => $q->where('status', WaitlistEntry::NOTIFIED),
            ];
            $counts = ['all' => (clone $openBase)->count()] + array_map(fn ($apply) => $apply(clone $openBase)->count(), $cards);
            if ($view === 'open' && ($card = $validated['card'] ?? null)) {
                $cards[$card]($entriesQuery);
            }
            \App\Support\ListPage::dates($entriesQuery, $request, 'created_at', 'waitlist_entries.created_at', $tenant->zone());
            $from = $request->input('date_from_from');
            $to = $request->input('date_from_to');
            if (is_string($to) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
                $entriesQuery->where(fn ($q) => $q->whereNull('date_from')->orWhere('date_from', '<=', $to));
            }
            if (is_string($from) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
                $entriesQuery->where(fn ($q) => $q->whereNull('date_to')->orWhere('date_to', '>=', $from));
            }
            $sort = [
                'days_waiting' => 'waitlist_entries.created_at',
                'created_at'   => 'waitlist_entries.created_at',
                'date_from'    => 'waitlist_entries.date_from',
                'customer'     => "(select coalesce(c.first_name, '') || ' ' || coalesce(c.last_name, '') from customers c where c.id = waitlist_entries.customer_id)",
                'service'      => '(select sv.name from services sv where sv.id = waitlist_entries.service_id)',
                'professional' => '(select p.display_name from professionals p where p.id = waitlist_entries.professional_id)',
            ];
            $id = (string) $request->input('sort', '');
            if (isset($sort[$id])) {
                $dir = \App\Support\ListPage::direction($request);
                $dir = $id === 'days_waiting' ? ($dir === 'asc' ? 'desc' : 'asc') : $dir;
                $entriesQuery->orderByRaw("{$sort[$id]} {$dir} nulls last");
                \App\Support\ListPage::then($entriesQuery, $request, $sort, ['days_waiting']);
            }
        }

        $entriesQuery->when($view === 'open', fn ($q) => $q->orderByDesc('priority')->orderBy('created_at'), fn ($q) => $q->orderByDesc('updated_at'));
        $page = $paged ? \App\Support\ListPage::run($entriesQuery, $request, fn ($rows) => $rows->all()) : null;
        $entries = $paged ? collect($page['data']) : $entriesQuery->limit(500)->get();
        $positions = $view === 'open'
            ? WaitlistEntry::where('tenant_id', $tenant->id)
                ->whereIn('status', WaitlistEntry::OPEN)
                ->whereHas('customer', fn ($q) => $q->whereNull('deleted_at'))
                ->when($own, fn ($q) => $q->where(fn ($q) => $q->whereNull('professional_id')->orWhere('professional_id', $own)))
                ->when(Access::branchLimit($request->user()), fn ($q, $id) => $q->where('branch_id', $id))
                ->orderByDesc('priority')->orderBy('created_at')
                ->pluck('id')->flip()->all()
            : [];

        $rows = $entries->map(fn (WaitlistEntry $entry) => $this->present($entry, $tenant, $today) + ['position' => isset($positions[$entry->id]) ? $positions[$entry->id] + 1 : null])->values();

        if ($paged) {
            return response()->json(['data' => $rows] + $page + ['counts' => $counts]);
        }

        return response()->json($rows);
    }

    public function store(Request $request)
    {
        $tenant = $this->tenant($request);
        $own = $this->ownProfessionalId($request->user());

        abort_unless(\App\Support\Waitlist::enabled($tenant), 422, 'La lista de espera está apagada. Puedes encenderla en Configuración → Lista de espera.');

        $validated = $request->validate(['customer_id' => 'required|uuid'] + $this->rules(), $this->messages());
        $customer = Customer::where('tenant_id', $tenant->id)->findOrFail($validated['customer_id']);
        $values = $this->values($tenant, $customer, $validated, $own);
        Access::assertBranch($request->user(), $values['branch_id'], true);

        if ($values['date_to'] && $values['date_to'] < $this->today($tenant)->format('Y-m-d')) {
            throw ValidationException::withMessages(['date_to' => 'La última fecha ya pasó.']);
        }

        $duplicate = WaitlistEntry::where('tenant_id', $tenant->id)
            ->whereIn('status', WaitlistEntry::OPEN)
            ->where('customer_id', $customer->id)
            ->where('service_id', $values['service_id'])
            ->where('branch_id', $values['branch_id'])
            ->where(fn ($q) => $values['customer_dependent_id']
                ? $q->where('customer_dependent_id', $values['customer_dependent_id'])
                : $q->whereNull('customer_dependent_id'))
            ->exists();

        if ($duplicate) {
            return response()->json([
                'message' => 'Ya está en la lista de espera para ese servicio. Cambia su registro en lugar de anotarlo otra vez.',
                'code'    => 'DUPLICATE',
            ], 409);
        }

        $entry = WaitlistEntry::create($values + [
            'tenant_id'   => $tenant->id,
            'customer_id' => $customer->id,
            'status'      => WaitlistEntry::WAITING,
            'created_by'  => $request->user()->id,
        ]);

        return response()->json($this->present($entry->fresh(self::RELATIONS), $tenant, $this->today($tenant)), 201);
    }

    public function update(Request $request, string $entry)
    {
        $tenant = $this->tenant($request);
        $own = $this->ownProfessionalId($request->user());
        $entry = $this->find($tenant, $entry, $own);
        Access::assertBranch($request->user(), $entry->branch_id);

        $expired = $entry->status === WaitlistEntry::EXPIRED;

        if (!$entry->isOpen() && !$expired) {
            return response()->json(['message' => 'Este registro ya no se puede cambiar.', 'code' => 'CLOSED'], 422);
        }

        $validated = $request->validate($this->rules(), $this->messages());
        $values = $this->values($tenant, $entry->customer, $validated, $own);
        Access::assertBranch($request->user(), $values['branch_id'], true);

        if ($expired) {
            if (!empty($values['date_to']) && substr((string) $values['date_to'], 0, 10) < $this->today($tenant)->format('Y-m-d')) {
                return response()->json(['message' => 'Pon una última fecha desde hoy en adelante para que vuelva a esperar.', 'code' => 'EXPIRED', 'errors' => ['date_to' => ['Pon una fecha desde hoy en adelante.']]], 422);
            }

            $values += ['status' => WaitlistEntry::WAITING, 'notified_at' => null];
        }

        $entry->update($values);

        return response()->json($this->present($entry->fresh(self::RELATIONS), $tenant, $this->today($tenant)));
    }

    public function changeStatus(Request $request, string $entry)
    {
        $tenant = $this->tenant($request);
        $entry = $this->find($tenant, $entry, $this->ownProfessionalId($request->user()));
        Access::assertBranch($request->user(), $entry->branch_id);

        $validated = $request->validate([
            'status' => ['required', Rule::in([WaitlistEntry::WAITING, WaitlistEntry::NOTIFIED, WaitlistEntry::CANCELLED])],
        ]);

        $to = $validated['status'];

        if ($entry->status === WaitlistEntry::BOOKED) {
            return response()->json([
                'message' => 'Ya tiene una cita. Para cambiarlo, cancela la cita ' . ($entry->appointment?->code ?? '') . '.',
                'code'    => 'BOOKED',
            ], 422);
        }

        if ($to !== WaitlistEntry::CANCELLED && $entry->date_to && $entry->date_to->format('Y-m-d') < $this->today($tenant)->format('Y-m-d')) {
            return response()->json([
                'message' => 'Su última fecha ya pasó. Usa «Extender» para darle una fecha nueva.',
                'code'    => 'EXPIRED',
            ], 422);
        }

        $wasOpen = $entry->isOpen();
        $notice = null;

        if ($to === WaitlistEntry::NOTIFIED && $entry->status !== WaitlistEntry::NOTIFIED) {
            $notice = \App\Support\Messaging::waitlistNotice($tenant, $entry, $request->user());

            if (!empty($notice['blocked'])) {
                return response()->json(['message' => $notice['message'], 'code' => 'NOT_SENT'], 422);
            }
        }

        $entry->update([
            'status'      => $to,
            'notified_at' => $to === WaitlistEntry::NOTIFIED ? now() : ($to === WaitlistEntry::WAITING ? null : $entry->notified_at),
        ]);

        if ($to === WaitlistEntry::CANCELLED && $wasOpen) {
            Audit::log($request, 'waitlist.withdrawn', [
                'tenant'       => $tenant->id,
                'entity_type'  => 'waitlist_entry',
                'entity_id'    => $entry->id,
                'entity_label' => \App\Support\Person::name($entry->customer),
                'branch_id'    => $entry->branch_id,
                'after'        => array_filter(['service' => $entry->service?->name, 'branch' => $entry->branch?->name, 'professional' => $entry->professional?->display_name]),
            ]);
        }

        return response()->json($this->present($entry->fresh(self::RELATIONS), $tenant, $this->today($tenant)) + ($notice ? ['notice' => $notice] : []));
    }

    public function slots(Request $request, string $entry)
    {
        $tenant = $this->tenant($request);
        $entry = $this->find($tenant, $entry, $this->ownProfessionalId($request->user()));
        Access::assertBranch($request->user(), $entry->branch_id);

        if (!$entry->isOpen()) {
            return response()->json(['message' => 'Este registro ya no está en espera.', 'code' => 'CLOSED'], 422);
        }

        $after = $request->validate(['after' => 'nullable|date_format:Y-m-d'])['after'] ?? null;

        return response()->json(Waitlist::slots($tenant, $entry, 5, 21, $after));
    }

    private function find(Tenant $tenant, string $id, ?string $own): WaitlistEntry
    {
        $entry = WaitlistEntry::where('tenant_id', $tenant->id)->with(self::RELATIONS)->findOrFail($id);

        \App\Support\Access::outOfScopeIf($own && $entry->professional_id && $entry->professional_id !== $own, 'Esta persona espera a otro profesional.');

        return $entry;
    }

    private function rules(): array
    {
        return [
            'service_id'            => 'required|uuid',
            'branch_id'             => 'required|uuid',
            'professional_id'       => 'nullable|uuid',
            'customer_dependent_id' => 'nullable|uuid',
            'date_from'             => 'required|date_format:Y-m-d',
            'date_to'               => 'nullable|date_format:Y-m-d|after_or_equal:date_from',
            'time_from'             => 'nullable|date_format:H:i',
            'time_to'               => 'nullable|date_format:H:i',
            'priority'              => 'nullable|boolean',
            'notes'                 => 'nullable|string|max:1000',
        ] + Waitlist::WINDOW_RULES;
    }

    private function messages(): array
    {
        return [
            'customer_id.required'   => 'Elige a quién se anota.',
            'service_id.required'    => 'Elige el servicio que espera.',
            'branch_id.required'     => 'Elige la sede.',
            'date_from.required'     => 'Indica desde qué fecha le sirve.',
            'date_to.after_or_equal' => 'La última fecha no puede ser anterior a la primera.',
            'time_from.date_format'  => 'La hora no es válida.',
            'time_to.date_format'    => 'La hora no es válida.',
        ];
    }

    private function values(Tenant $tenant, Customer $customer, array $validated, ?string $own): array
    {
        $service = Service::where('tenant_id', $tenant->id)->findOrFail($validated['service_id']);
        $branch = Branch::where('tenant_id', $tenant->id)->where('status', 'active')->findOrFail($validated['branch_id']);

        if ($service->kind === Service::KIND_GROUP) {
            throw ValidationException::withMessages(['service_id' => 'Las clases grupales tienen su propia lista, por cupos.']);
        }

        $professionalId = $validated['professional_id'] ?? null;

        if ($own) {
            \App\Support\Access::outOfScopeIf($own === 'none', 'Tu usuario no está vinculado a un profesional.');
            \App\Support\Access::outOfScopeIf($professionalId && $professionalId !== $own, 'Solo puedes anotar personas que te esperan a ti o a cualquiera.');
        }

        if ($professionalId) {
            Professional::where('tenant_id', $tenant->id)->findOrFail($professionalId);
        }

        $dependents = $tenant->dependents();
        $dependentId = $dependents['enabled'] ? ($validated['customer_dependent_id'] ?? null) : null;

        if ($dependentId && !CustomerDependent::where('customer_id', $customer->id)->whereKey($dependentId)->exists()) {
            throw ValidationException::withMessages(['customer_dependent_id' => 'No pertenece a este cliente.']);
        }

        if ($dependents['enabled'] && $dependents['required'] && !$dependentId) {
            throw ValidationException::withMessages(['customer_dependent_id' => 'Indica para quién es la cita.']);
        }

        $timeFrom = $validated['time_from'] ?? null;
        $timeTo = $validated['time_to'] ?? null;

        if ($timeFrom && $timeTo && $timeTo <= $timeFrom) {
            throw ValidationException::withMessages(['time_to' => 'La hora final debe ser posterior a la inicial.']);
        }

        $windows = Waitlist::cleanWindows($validated['windows'] ?? null);

        if ($windows) {
            $timeFrom = null;
            $timeTo = null;
        }

        return [
            'service_id'            => $service->id,
            'branch_id'             => $branch->id,
            'professional_id'       => $professionalId,
            'customer_dependent_id' => $dependentId,
            'date_from'             => $validated['date_from'],
            'date_to'               => $validated['date_to'] ?? null,
            'time_from'             => $timeFrom,
            'time_to'               => $timeTo,
            'priority'              => !empty($validated['priority']) ? 1 : 0,
            'notes'                 => $validated['notes'] ?? null,
        ] + (Waitlist::windowsReady() ? ['windows' => $windows] : []);
    }

    private function present(WaitlistEntry $entry, Tenant $tenant, Carbon $today): array
    {
        $customer = $entry->customer;
        $appointment = $entry->appointment;
        $timezone = $today->getTimezone();
        $dateTo = $entry->date_to ? Carbon::parse($entry->date_to->format('Y-m-d'), $timezone) : null;

        return [
            'id'           => $entry->id,
            'status'       => $entry->status,
            'status_name'  => WaitlistEntry::STATUSES[$entry->status] ?? $entry->status,
            'priority'     => $entry->priority > 0,
            'date_from'    => $entry->date_from->format('Y-m-d'),
            'date_to'      => $entry->date_to?->format('Y-m-d'),
            'time_from'    => $entry->time_from ? substr($entry->time_from, 0, 5) : null,
            'time_to'      => $entry->time_to ? substr($entry->time_to, 0, 5) : null,
            'windows'      => Waitlist::windowsOf($entry),
            'notes'        => $entry->notes,
            'notified_at'  => $entry->notified_at?->copy()->setTimezone($timezone)->format('Y-m-d\TH:i'),
            'offer_until'  => ($offer = \App\Support\Waitlist::openOffer($entry->id)) ? Carbon::parse($offer->expires_at)->setTimezone($timezone)->format('Y-m-d\TH:i') : null,
            'created_at'   => Carbon::parse($entry->created_at)->setTimezone($timezone)->format('Y-m-d\TH:i'),
            'days_waiting' => (int) Carbon::parse($entry->created_at)->setTimezone($timezone)->startOfDay()->diffInDays($today),
            'days_left'    => $dateTo ? (int) round($today->diffInDays($dateTo, false)) : null,
            'customer'     => $customer ? [
                'id'         => $customer->id,
                'code'       => $customer->code,
                'name'       => \App\Support\Person::name($customer),
                'phone'      => $customer->phone,
                'email'      => $customer->email,
            ] : null,
            'dependent'    => $entry->dependent ? ['id' => $entry->dependent->id, 'name' => $entry->dependent->name, 'species' => $entry->dependent->species] : null,
            'service'      => $entry->service ? ['id' => $entry->service->id, 'name' => $entry->service->name, 'duration_minutes' => $entry->service->duration_minutes] : null,
            'professional' => $entry->professional ? ['id' => $entry->professional->id, 'display_name' => $entry->professional->display_name] : null,
            'branch'       => $entry->branch ? ['id' => $entry->branch->id, 'name' => $entry->branch->name] : null,
            'appointment'  => $appointment ? [
                'id'          => $appointment->id,
                'code'        => $appointment->code,
                'status'      => $appointment->status,
                'status_name' => AppointmentFlow::name($tenant, $appointment->status),
                'starts_at'   => $appointment->starts_at->copy()
                    ->setTimezone(AppointmentScheduler::timezone($entry->branch ?? new Branch(), $tenant))
                    ->format('Y-m-d\TH:i'),
            ] : null,
        ];
    }
}
