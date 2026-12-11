<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\AvailabilityBlock;
use App\Models\Branch;
use App\Models\Professional;
use App\Models\Tenant;
use App\Models\User;
use App\Support\AppointmentFlow;
use App\Support\AppointmentScheduler;
use App\Support\Audit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Support\Access;

class AvailabilityBlockController extends Controller
{
    private const LOCAL_FORMAT = 'Y-m-d\TH:i';

    private const AFFECTED_STATUSES = [
        AppointmentFlow::PENDING,
        AppointmentFlow::CONFIRMED,
        AppointmentFlow::CHECKED_IN,
        AppointmentFlow::IN_PROGRESS,
    ];

    private function tenant(Request $request): Tenant
    {
        $tenant = $request->user()->tenant;
        abort_unless($tenant, 403);

        return $tenant;
    }

    private array $zones = [];

    private function timezone(Tenant $tenant, ?string $professionalId = null, ?string $branchId = null): string
    {
        return $this->zones["{$professionalId}|{$branchId}"] ??= $this->zoneFor($tenant, $professionalId, $branchId);
    }

    private function zoneFor(Tenant $tenant, ?string $professionalId, ?string $branchId): string
    {
        if ($branchId && ($branch = Branch::where('tenant_id', $tenant->id)->find($branchId))) {
            return AppointmentScheduler::timezone($branch, $tenant);
        }

        if (!$professionalId) {
            return $tenant->zone();
        }

        $zones = Branch::where('tenant_id', $tenant->id)
            ->whereIn('id', DB::table('professional_schedules')->where('professional_id', $professionalId)->select('branch_id'))
            ->get(['id', 'timezone'])
            ->map(fn (Branch $branch) => AppointmentScheduler::timezone($branch, $tenant))
            ->unique()
            ->values();

        return $zones->count() === 1 ? $zones->first() : $tenant->zone();
    }

    private function ownProfessionalId(User $user): ?string
    {
        if ($user->isTenantAdmin() || !$user->roles()->where('slug', 'professional')->exists()) {
            return null;
        }

        return Professional::where('tenant_id', $user->tenant_id)->where('user_id', $user->id)->value('id') ?? 'none';
    }

    public function options(Request $request)
    {
        $tenant = $this->tenant($request);
        $own = $this->ownProfessionalId($request->user());

        $kinds = fn (array $keys) => collect($keys)->map(fn (string $key) => ['key' => $key, 'label' => AvailabilityBlock::KINDS[$key]])->values();

        return response()->json([
            'branches'           => Branch::where('tenant_id', $tenant->id)->where('status', 'active')->orderBy('name')->get(['id', 'name']),
            'professionals'      => Professional::where('tenant_id', $tenant->id)
                ->when($own, fn ($q) => $q->where('id', $own))
                ->with('status')
                ->orderBy('display_name')
                ->get()
                ->reject(fn (Professional $p) => $p->status?->slug === 'inactive')
                ->map(fn (Professional $p) => ['id' => $p->id, 'display_name' => $p->display_name])
                ->values(),
            'professional_kinds' => $kinds(AvailabilityBlock::PROFESSIONAL_KINDS),
            'branch_kinds'       => $kinds(AvailabilityBlock::BRANCH_KINDS),
            'can_block_branch'   => $own === null,
            'can_manage_holidays' => $request->user()->allows('holidays.edit'),
            'rooms'              => $own === null && $this->roomsOn($tenant)
                ? DB::table('rooms as r')
                    ->leftJoin('rooms as p', 'p.id', '=', 'r.parent_id')
                    ->join('branches as b', 'b.id', '=', 'r.branch_id')
                    ->where('r.tenant_id', $tenant->id)
                    ->when(Access::branchLimit($request->user()), fn ($q, $id) => $q->where('r.branch_id', $id))
                    ->orderBy('b.name')->orderByRaw('coalesce(p.name, r.name)')->orderBy('r.kind', 'desc')->orderBy('r.name')
                    ->get(['r.id', 'r.name', 'r.kind', 'r.branch_id', 'b.name as branch_name', 'p.name as parent_name'])
                    ->map(fn (object $r) => ['id' => $r->id, 'name' => $r->name, 'kind' => $r->kind, 'branch_id' => $r->branch_id, 'branch_name' => $r->branch_name, 'parent_name' => $r->parent_name])
                    ->values()
                : [],
        ]);
    }

    private function roomsOn(Tenant $tenant): bool
    {
        return \App\Support\RoomBooking::enabled($tenant) && \App\Support\RoomBlocks::ready();
    }

    private function findRoomBlock(Tenant $tenant, string $id): ?object
    {
        if (!\App\Support\RoomBlocks::ready() || !\Illuminate\Support\Str::isUuid($id)) {
            return null;
        }

        return DB::table('room_blocks as rb')
            ->join('rooms as r', 'r.id', '=', 'rb.room_id')
            ->leftJoin('branches as b', 'b.id', '=', 'r.branch_id')
            ->leftJoin('users as u', 'u.id', '=', 'rb.created_by')
            ->where('rb.tenant_id', $tenant->id)
            ->where('rb.id', $id)
            ->first(['rb.*', 'r.name as room_name', 'r.kind as room_kind', 'r.branch_id', 'r.parent_id', 'b.name as branch_name', 'u.first_name as by_first', 'u.last_name as by_last']);
    }

    private function roomBlocksQuery(Tenant $tenant)
    {
        return DB::table('room_blocks as rb')
            ->join('rooms as r', 'r.id', '=', 'rb.room_id')
            ->leftJoin('branches as b', 'b.id', '=', 'r.branch_id')
            ->leftJoin('users as u', 'u.id', '=', 'rb.created_by')
            ->where('rb.tenant_id', $tenant->id)
            ->select(['rb.*', 'r.name as room_name', 'r.kind as room_kind', 'r.branch_id', 'r.parent_id', 'b.name as branch_name', 'u.first_name as by_first', 'u.last_name as by_last']);
    }

    private function roomAffectedQuery(Tenant $tenant, object $room, Carbon $startsAt, Carbon $endsAt): Builder
    {
        $roomId = $room->kind === 'equipment' && $room->parent_id ? $room->parent_id : $room->id;

        return Appointment::where('tenant_id', $tenant->id)
            ->whereIn('status', self::AFFECTED_STATUSES)
            ->where('room_id', $roomId)
            ->where('starts_at', '<', $endsAt->toIso8601String())
            ->where('ends_at', '>', $startsAt->toIso8601String())
            ->where('ends_at', '>', now()->toIso8601String());
    }

    private function presentRoomBlock(object $block, Tenant $tenant): array
    {
        $timezone = $this->timezone($tenant, null, $block->branch_id);
        $startsAt = Carbon::parse($block->starts_at);
        $endsAt = Carbon::parse($block->ends_at);
        $room = (object) ['id' => $block->room_id, 'kind' => $block->room_kind, 'parent_id' => $block->parent_id];

        return [
            'id'              => $block->id,
            'professional_id' => null,
            'branch_id'       => $block->branch_id,
            'room_id'         => $block->room_id,
            'professional'    => null,
            'branch'          => $block->branch_id ? ['id' => $block->branch_id, 'name' => $block->branch_name] : null,
            'room'            => ['id' => $block->room_id, 'name' => $block->room_name, 'kind' => $block->room_kind],
            'scope'           => 'room',
            'kind'            => 'room',
            'kind_label'      => $block->room_kind === 'equipment' ? 'Equipo fuera de uso' : 'Sala bloqueada',
            'overridable'     => false,
            'reason'          => $block->reason,
            'starts_at'       => $startsAt->copy()->setTimezone($timezone)->format(self::LOCAL_FORMAT),
            'ends_at'         => $endsAt->copy()->setTimezone($timezone)->format(self::LOCAL_FORMAT),
            'state'           => $endsAt->lte(now()) ? 'past' : ($startsAt->lte(now()) ? 'current' : 'upcoming'),
            'affected_count'  => $this->roomAffectedQuery($tenant, $room, $startsAt, $endsAt)->count(),
            'can_manage'      => true,
            'created_by_name' => trim(($block->by_first ?? '') . ' ' . ($block->by_last ?? '')) ?: null,
            'created_at'      => $block->created_at ? Carbon::parse($block->created_at)->setTimezone($timezone)->format(self::LOCAL_FORMAT) : null,
            'timezone'        => $timezone,
            'series_id'       => null,
            'repeat_label'    => null,
        ];
    }

    private function roomValidated(Request $request, Tenant $tenant, ?string $own, bool $full = true): array
    {
        abort_unless($this->roomsOn($tenant), 403, 'Tu empresa no tiene encendido el módulo de salas y equipos.');
        \App\Support\Access::outOfScopeIf($own !== null, 'Solo el personal administrativo puede bloquear una sala o un equipo.');

        $validated = $request->validate([
            'room_id'   => 'required|uuid',
            'starts_at' => 'required|date_format:' . self::LOCAL_FORMAT,
            'ends_at'   => 'required|date_format:' . self::LOCAL_FORMAT,
            'reason'    => ($full ? 'required' : 'nullable') . '|string|max:255',
        ], [
            'starts_at.required' => 'Indica desde cuándo.',
            'ends_at.required'   => 'Indica hasta cuándo.',
            'reason.required'    => 'Escribe el motivo.',
        ]);

        $room = DB::table('rooms')->where('tenant_id', $tenant->id)->where('id', $validated['room_id'])->first();
        abort_unless($room, 404);
        $this->assertBranch($request, null, $room->branch_id);

        $timezone = $this->timezone($tenant, null, $room->branch_id);
        $startsAt = Carbon::createFromFormat(self::LOCAL_FORMAT, $validated['starts_at'], $timezone)->startOfMinute();
        $endsAt = Carbon::createFromFormat(self::LOCAL_FORMAT, $validated['ends_at'], $timezone)->startOfMinute();

        if ($endsAt->lte($startsAt)) {
            throw ValidationException::withMessages(['ends_at' => 'La fecha de fin debe ser posterior a la de inicio.']);
        }

        return [$room, trim((string) ($validated['reason'] ?? '')), $startsAt, $endsAt];
    }

    private function storeRoomBlock(Request $request, Tenant $tenant, ?string $own)
    {
        [$room, $reason, $startsAt, $endsAt] = $this->roomValidated($request, $tenant, $own);
        $id = (string) \Illuminate\Support\Str::uuid();

        DB::table('room_blocks')->insert([
            'id' => $id, 'tenant_id' => $tenant->id, 'room_id' => $room->id,
            'starts_at' => $startsAt->toIso8601String(), 'ends_at' => $endsAt->toIso8601String(),
            'reason' => $reason, 'created_by' => $request->user()->id, 'created_at' => now(),
        ]);

        $block = $this->findRoomBlock($tenant, $id);
        $this->auditRoom($request, 'room_block.created', $block, [], $this->roomAuditable($block));

        return response()->json($this->presentRoomBlock($block, $tenant), 201);
    }

    private function roomAuditable(object $block): array
    {
        return array_filter([
            'room'      => $block->room_name,
            'branch'    => $block->branch_name,
            'reason'    => $block->reason,
            'starts_at' => Carbon::parse($block->starts_at)->toIso8601String(),
            'until_at'  => Carbon::parse($block->ends_at)->toIso8601String(),
        ]);
    }

    private function auditRoom(Request $request, string $action, object $block, array $before = [], array $after = []): void
    {
        Audit::log($request, $action, array_filter([
            'tenant'       => $block->tenant_id,
            'entity_type'  => 'room_block',
            'entity_id'    => $block->id,
            'entity_label' => $block->room_name,
            'branch_id'    => $block->branch_id,
            'before'       => $before ?: null,
            'after'        => $after ?: null,
        ], fn ($value) => $value !== null));
    }

    private function roomAffectedList(Tenant $tenant, object $block): array
    {
        $room = (object) ['id' => $block->room_id, 'kind' => $block->room_kind, 'parent_id' => $block->parent_id];

        return $this->mapAffected($tenant, $this->roomAffectedQuery($tenant, $room, Carbon::parse($block->starts_at), Carbon::parse($block->ends_at)));
    }

    public function index(Request $request)
    {
        $tenant = $this->tenant($request);

        $request->validate([
            'professional_id' => 'nullable|uuid',
            'branch_id'       => 'nullable|uuid',
            'from'            => 'nullable|date',
            'to'              => 'nullable|date',
            'period'          => 'nullable|in:current,past',
        ]);

        $timezone = $this->timezone($tenant);
        $own = $this->ownProfessionalId($request->user());
        $past = $request->input('period') === 'past';

        $from = $request->filled('from') ? Carbon::parse($request->input('from'), $timezone) : now();

        $blocks = AvailabilityBlock::where('tenant_id', $tenant->id)
            ->with(['professional:id,display_name', 'branch:id,name', 'creator:id,first_name,last_name'])
            ->when($own, fn ($q) => $q->where(fn ($q) => $q->where('professional_id', $own)->orWhereNull('professional_id')))
            ->when($request->filled('professional_id'), fn ($q) => $q->where('professional_id', $request->input('professional_id')))
            ->when($request->filled('branch_id'), fn ($q) => $q->where('branch_id', $request->input('branch_id')))
            ->when(Access::branchLimit($request->user()), fn ($q, $id) => $q->where(fn ($q) => $q->where('branch_id', $id)->orWhereIn('professional_id', Access::professionalsAt($id))))
            ->when($past, fn ($q) => $q->where('ends_at', '<=', now()->toIso8601String())->orderByDesc('starts_at')->when($request->filled('from'), fn ($q) => $q->where('ends_at', '>', $from->toIso8601String()), fn ($q) => $q->limit(200)))
            ->when(!$past, fn ($q) => $q->where('ends_at', '>', $from->toIso8601String())->orderBy('starts_at'))
            ->when($request->filled('to'), fn ($q) => $q->where('starts_at', '<', Carbon::parse($request->input('to'), $timezone)->toIso8601String()))
            ->get();

        $rows = $blocks->map(fn (AvailabilityBlock $block) => $this->present($block, $tenant, $own));

        if ($own === null && $this->roomsOn($tenant) && !$request->filled('professional_id')) {
            $rooms = $this->roomBlocksQuery($tenant)
                ->when($request->filled('branch_id'), fn ($q) => $q->where('r.branch_id', $request->input('branch_id')))
                ->when(Access::branchLimit($request->user()), fn ($q, $id) => $q->where('r.branch_id', $id))
                ->when($past, fn ($q) => $q->where('rb.ends_at', '<=', now()->toIso8601String())->orderByDesc('rb.starts_at')->when($request->filled('from'), fn ($q) => $q->where('rb.ends_at', '>', $from->toIso8601String()), fn ($q) => $q->limit(200)))
                ->when(!$past, fn ($q) => $q->where('rb.ends_at', '>', $from->toIso8601String())->orderBy('rb.starts_at'))
                ->when($request->filled('to'), fn ($q) => $q->where('rb.starts_at', '<', Carbon::parse($request->input('to'), $timezone)->toIso8601String()))
                ->get();

            $rows = $rows->concat($rooms->map(fn (object $block) => $this->presentRoomBlock($block, $tenant)))
                ->sortBy('starts_at', SORT_REGULAR, $past)
                ->values();
        }

        return response()->json($rows);
    }

    public function show(Request $request, string $id)
    {
        $tenant = $this->tenant($request);
        $own = $this->ownProfessionalId($request->user());

        if ($own === null && ($room = $this->findRoomBlock($tenant, $id))) {
            $this->assertBranch($request, null, $room->branch_id);

            return response()->json($this->presentRoomBlock($room, $tenant) + ['affected' => $this->roomAffectedList($tenant, $room)]);
        }

        $block = $this->find($tenant, $id, $own, false);
        $this->assertBranch($request, $block->professional_id, $block->branch_id);

        return response()->json($this->present($block, $tenant, $own) + [
            'series_following' => AvailabilityBlock::hasSeries() && $block->series_id
                ? AvailabilityBlock::where('tenant_id', $tenant->id)->where('series_id', $block->series_id)->where('starts_at', '>=', Carbon::parse($block->starts_at)->toIso8601String())->count()
                : 0,
            'affected' => $this->affectedList($tenant, $block->professional_id, $block->branch_id, Carbon::parse($block->starts_at), Carbon::parse($block->ends_at)),
        ]);
    }

    public function notifyCustomers(Request $request, string $id)
    {
        $tenant = $this->tenant($request);
        $own = $this->ownProfessionalId($request->user());
        abort_unless(\App\Support\Messaging::ready(), 422, \App\Support\Messaging::NOT_READY);

        if ($own === null && ($room = $this->findRoomBlock($tenant, $id))) {
            $this->assertBranch($request, null, $room->branch_id);
            $target = (object) ['id' => $room->room_id, 'kind' => $room->room_kind, 'parent_id' => $room->parent_id];
            $query = $this->roomAffectedQuery($tenant, $target, Carbon::parse($room->starts_at), Carbon::parse($room->ends_at));
            $detail = $room->reason ?: ($room->room_kind === 'equipment' ? 'el equipo estará fuera de uso' : 'la sala estará cerrada');
        } else {
            $block = $this->find($tenant, $id, $own);
            $this->assertBranch($request, $block->professional_id, $block->branch_id);
            $query = $this->affectedQuery($tenant, $block->professional_id, $block->branch_id, Carbon::parse($block->starts_at), Carbon::parse($block->ends_at));
            $detail = $block->professional instanceof Professional ? "{$block->professional->display_name} no atenderá ese día" : 'la sede estará cerrada';
            $detail .= $block->reason ? " ({$block->reason})" : '';
        }

        $sent = 0;
        $skipped = 0;

        foreach ($query->with(['customer', 'service', 'professional', 'branch'])->orderBy('starts_at')->get() as $appointment) {
            $customer = $appointment instanceof Appointment ? $appointment->customer : null;

            if (!$appointment instanceof Appointment || !$customer instanceof \App\Models\Customer || (!$customer->email && !$customer->phone)) {
                $skipped++;
                continue;
            }

            $message = \App\Support\Messaging::queue($tenant, 'appointment_affected', $customer,['Detalle' => $detail] + \App\Support\Messaging::appointmentVars($tenant, $appointment), [
                'force' => true, 'user' => $request->user(), 'branch_id' => $appointment->branch_id,
                'entity_type' => 'appointment', 'entity_id' => $appointment->id, 'dedupe_key' => "block-notice:{$id}:{$appointment->id}",
            ]);

            $message ? $sent++ : $skipped++;
        }

        Audit::log($request, 'availability_block.customers_notified', [
            'tenant'      => $tenant->id,
            'entity_type' => 'availability_block',
            'entity_id'   => $id,
            'after'       => ['sent' => $sent, 'skipped' => $skipped],
        ]);

        return response()->json([
            'sent'    => $sent,
            'skipped' => $skipped,
            'message' => $sent === 0
                ? 'No se envió ningún aviso: ' . ($skipped ? 'esos clientes no tienen correo ni celular registrado, o ya se les avisó.' : 'no hay citas dentro del bloqueo.')
                : "Se preparó el aviso para {$sent} " . ($sent === 1 ? 'cliente' : 'clientes') . ($skipped ? " ({$skipped} sin correo ni celular o ya avisados)" : '') . '. Lo ves en Mensajes.',
        ]);
    }

    public function affected(Request $request)
    {
        $tenant = $this->tenant($request);
        $own = $this->ownProfessionalId($request->user());

        if ($request->filled('room_id')) {
            [$room, , $startsAt, $endsAt] = $this->roomValidated($request, $tenant, $own, false);

            return response()->json($this->mapAffected($tenant, $this->roomAffectedQuery($tenant, $room, $startsAt, $endsAt)));
        }

        [$data, $startsAt, $endsAt] = $this->validated($request, $tenant, $own, false);

        return response()->json($this->affectedList($tenant, $data['professional_id'], $data['branch_id'], $startsAt, $endsAt));
    }

    public function store(Request $request)
    {
        $tenant = $this->tenant($request);
        $own = $this->ownProfessionalId($request->user());

        if ($request->filled('room_id')) {
            return $this->storeRoomBlock($request, $tenant, $own);
        }

        $repeat = $this->repeatRequest($request);
        [$data, $startsAt, $endsAt] = $this->validated($request, $tenant, $own, true, null, $repeat === null);
        $zone = $this->timezone($tenant, $data['professional_id'], $data['branch_id']);
        $dates = $repeat ? $this->occurrences($repeat, $startsAt, $endsAt, $zone) : [[$startsAt, $endsAt]];

        if ($repeat) {
            foreach ($dates as [$from, $to]) {
                $this->assertNoOverlap($tenant, $data['professional_id'], $data['branch_id'], $from, $to, null);
            }
        }

        $series = $repeat ? ['series_id' => (string) \Illuminate\Support\Str::uuid(), 'repeat_label' => $this->repeatLabel($repeat, $startsAt->copy()->setTimezone($zone))] : [];

        $blocks = DB::transaction(fn () => collect($dates)->map(fn (array $range) => AvailabilityBlock::create($this->columns($data, $range[0], $range[1]) + [
            'tenant_id' => $tenant->id,
        ] + (AvailabilityBlock::hasKind() ? ['created_by' => $request->user()->id] : []) + $series)));

        $block = $blocks->first()->fresh(['professional:id,display_name', 'branch:id,name']);
        $this->audit($request, 'availability_block.created', $block, [], array_filter($this->auditable($block) + ($repeat ? ['block_repeat' => $series['repeat_label'], 'block_count' => count($dates)] : [])));

        foreach ($blocks as $created) {
            $this->notifyAffected($tenant, $created->setRelation('professional', $block->professional)->setRelation('branch', $block->branch), $request->user()->id);
        }

        return response()->json($this->present($block, $tenant, $own) + ($repeat ? ['created_count' => count($dates)] : []), 201);
    }

    public function update(Request $request, string $id)
    {
        $tenant = $this->tenant($request);
        $own = $this->ownProfessionalId($request->user());

        if ($own === null && ($room = $this->findRoomBlock($tenant, $id))) {
            $this->assertBranch($request, null, $room->branch_id);
            $request->merge(['room_id' => $request->input('room_id', $room->room_id)]);
            [$target, $reason, $startsAt, $endsAt] = $this->roomValidated($request, $tenant, $own);
            $before = $this->roomAuditable($room);
            DB::table('room_blocks')->where('id', $room->id)->update([
                'room_id' => $target->id, 'reason' => $reason,
                'starts_at' => $startsAt->toIso8601String(), 'ends_at' => $endsAt->toIso8601String(),
            ]);
            $room = $this->findRoomBlock($tenant, $id);
            [$from, $to] = Audit::changed($before, $this->roomAuditable($room));

            if ($from || $to) {
                $this->auditRoom($request, 'room_block.updated', $room, $from, $to);
            }

            return response()->json($this->presentRoomBlock($room, $tenant));
        }

        $block = $this->find($tenant, $id, $own);
        $this->assertBranch($request, $block->professional_id, $block->branch_id);
        [$data, $startsAt, $endsAt] = $this->validated($request, $tenant, $own, true, $block->id);

        $auditBefore = $this->auditable($block);
        $block->update($this->columns($data, $startsAt, $endsAt));
        $block = $block->fresh(['professional:id,display_name', 'branch:id,name']);
        [$from, $to] = Audit::changed($auditBefore, $this->auditable($block));

        if ($from || $to) {
            \App\Support\Notifier::forgetBlock($block->id);
            $this->audit($request, 'availability_block.updated', $block, $from, $to);
            $this->notifyAffected($tenant, $block, $request->user()->id);
        }

        return response()->json($this->present($block, $tenant, $own));
    }

    private function repeatRequest(Request $request): ?array
    {
        if (!AvailabilityBlock::hasSeries() || !$request->filled('repeat_until') || $request->filled('room_id')) {
            return null;
        }

        $validated = $request->validate([
            'repeat_until'   => 'required|date_format:Y-m-d',
            'repeat_every'   => 'nullable|integer|min:1|max:4',
            'repeat_days'    => 'nullable|array|max:7',
            'repeat_days.*'  => 'integer|min:0|max:6|distinct',
        ], [
            'repeat_until.date_format' => 'La fecha hasta la que se repite no es válida.',
        ]);

        return [
            'until' => $validated['repeat_until'],
            'every' => (int) ($validated['repeat_every'] ?? 1),
            'days'  => array_values(array_map('intval', $validated['repeat_days'] ?? [])),
        ];
    }

    private function occurrences(array $repeat, Carbon $startsAt, Carbon $endsAt, string $zone): array
    {
        $start = $startsAt->copy()->setTimezone($zone);
        $minutes = (int) $startsAt->diffInMinutes($endsAt);
        $until = Carbon::createFromFormat('Y-m-d', $repeat['until'], $zone)->endOfDay();
        $days = $repeat['days'] ?: [$start->dayOfWeek];

        if ($until->lt($start)) {
            throw ValidationException::withMessages(['repeat_until' => 'La fecha hasta la que se repite debe ser posterior al inicio.']);
        }

        if ($until->gt($start->copy()->addYear())) {
            throw ValidationException::withMessages(['repeat_until' => 'Un bloqueo puede repetirse hasta un año como máximo.']);
        }

        if ($minutes > 24 * 60) {
            throw ValidationException::withMessages(['ends_at' => 'Un bloqueo que se repite debe durar un día como máximo. Para varios días seguidos registra un solo bloqueo.']);
        }

        $weekStart = $start->copy()->startOfWeek(Carbon::MONDAY);
        $dates = [];

        for ($cursor = $start->copy()->startOfDay(); $cursor->lte($until); $cursor->addDay()) {
            $week = intdiv((int) $weekStart->diffInDays($cursor->copy()->startOfWeek(Carbon::MONDAY)), 7);

            if ($week % $repeat['every'] !== 0 || !in_array($cursor->dayOfWeek, $days, true)) {
                continue;
            }

            $from = Carbon::createFromFormat('Y-m-d H:i', $cursor->format('Y-m-d') . ' ' . $start->format('H:i'), $zone);

            if ($from->lt($start)) {
                continue;
            }

            $dates[] = [$from, $from->copy()->addMinutes($minutes)];
        }

        if ($dates === []) {
            throw ValidationException::withMessages(['repeat_days' => 'Con esos días no sale ninguna fecha. Revisa los días y la fecha final.']);
        }

        if (count($dates) > 200) {
            throw ValidationException::withMessages(['repeat_until' => 'Salen más de 200 fechas. Elige una fecha final más cercana.']);
        }

        return $dates;
    }

    private function repeatLabel(array $repeat, Carbon $start): string
    {
        $names = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
        $days = collect($repeat['days'] ?: [$start->dayOfWeek])->sortBy(fn (int $d) => ($d + 6) % 7)->map(fn (int $d) => $names[$d])->values();
        $list = $days->count() > 1 ? $days->slice(0, -1)->implode(', ') . ' y ' . $days->last() : $days->first();
        $every = $repeat['every'] === 1 ? 'Cada ' : "Cada {$repeat['every']} semanas, ";

        return $every . $list . ' hasta el ' . Carbon::createFromFormat('Y-m-d', $repeat['until'])->format('d/m/Y');
    }

    public function destroy(Request $request, string $id)
    {
        $tenant = $this->tenant($request);

        if ($this->ownProfessionalId($request->user()) === null && ($room = $this->findRoomBlock($tenant, $id))) {
            $this->assertBranch($request, null, $room->branch_id);
            DB::table('room_blocks')->where('id', $room->id)->delete();
            $this->auditRoom($request, 'room_block.deleted', $room, $this->roomAuditable($room));

            return response()->json(['message' => 'Bloqueo eliminado correctamente']);
        }

        $block = $this->find($tenant, $id, $this->ownProfessionalId($request->user()));
        $this->assertBranch($request, $block->professional_id, $block->branch_id);
        $block->loadMissing(['professional:id,display_name', 'branch:id,name']);

        if ($request->input('scope') === 'following' && AvailabilityBlock::hasSeries() && $block->series_id) {
            $following = AvailabilityBlock::where('tenant_id', $tenant->id)->where('series_id', $block->series_id)->where('starts_at', '>=', Carbon::parse($block->starts_at)->toIso8601String())->get();

            foreach ($following as $item) {
                \App\Support\Notifier::forgetBlock($item->id);
            }

            AvailabilityBlock::whereIn('id', $following->pluck('id'))->delete();
            Audit::log($request, 'availability_block.series_deleted', [
                'tenant'       => $tenant->id,
                'entity_type'  => 'availability_block',
                'entity_id'    => $block->id,
                'entity_label' => $block->professional instanceof Professional ? $block->professional->display_name : ($block->branch instanceof Branch ? $block->branch->name : null),
                'branch_id'    => $block->branch_id,
                'before'       => array_filter([
                    'reason'       => $block->reason,
                    'block_repeat' => $block->repeat_label,
                    'starts_at'    => Carbon::parse($block->starts_at)->toIso8601String(),
                    'block_count'  => $following->count(),
                ]),
            ]);

            $count = $following->count();

            return response()->json(['message' => $count === 1 ? 'Se eliminó 1 bloqueo.' : "Se eliminaron {$count} bloqueos de la serie."]);
        }

        \App\Support\Notifier::forgetBlock($block->id);
        $block->delete();

        $kind = $block->kindKey();
        Audit::log($request, 'availability_block.deleted', [
            'tenant'       => $tenant->id,
            'entity_type'  => 'availability_block',
            'entity_id'    => $block->id,
            'entity_label' => $block->professional?->display_name ?? $block->branch?->name,
            'branch_id'    => $block->branch_id,
            'before'       => array_filter([
                'block_kind' => AvailabilityBlock::KINDS[$kind] ?? AvailabilityBlock::KINDS[AvailabilityBlock::KIND_OTHER],
                'reason'     => $block->reason,
                'starts_at'  => Carbon::parse($block->starts_at)->toIso8601String(),
                'until_at'   => Carbon::parse($block->ends_at)->toIso8601String(),
                'branch'     => $block->branch?->name,
            ]),
        ]);

        return response()->json(['message' => 'Bloqueo eliminado correctamente']);
    }

    private function auditable(AvailabilityBlock $block): array
    {
        $kind = $block->kindKey();

        return [
            'block_kind'   => AvailabilityBlock::KINDS[$kind] ?? AvailabilityBlock::KINDS[AvailabilityBlock::KIND_OTHER],
            'professional' => $block->professional?->display_name,
            'branch'       => $block->branch?->name,
            'reason'       => $block->reason,
            'starts_at'    => Carbon::parse($block->starts_at)->toIso8601String(),
            'until_at'     => Carbon::parse($block->ends_at)->toIso8601String(),
        ];
    }

    private function audit(Request $request, string $action, AvailabilityBlock $block, array $before = [], array $after = []): void
    {
        Audit::log($request, $action, array_filter([
            'tenant'       => $block->tenant_id,
            'entity_type'  => 'availability_block',
            'entity_id'    => $block->id,
            'entity_label' => $block->professional?->display_name ?? $block->branch?->name,
            'branch_id'    => $block->branch_id,
            'before'       => $before ?: null,
            'after'        => $after ?: null,
        ], fn ($value) => $value !== null));
    }

    private function assertBranch(Request $request, ?string $professionalId, ?string $branchId): void
    {
        $limit = Access::branchLimit($request->user());

        if ($limit === null) {
            return;
        }

        $mine = $professionalId ? Access::worksAt($professionalId, $limit) : $branchId === $limit;
        \App\Support\Access::outOfScopeIf(!$mine, Access::otherBranch($request->user()));
    }

    private function find(Tenant $tenant, string $id, ?string $own, bool $manage = true): AvailabilityBlock
    {
        $block = AvailabilityBlock::where('tenant_id', $tenant->id)
            ->with(['professional:id,display_name', 'branch:id,name', 'creator:id,first_name,last_name'])
            ->findOrFail($id);

        if ($own && $block->professional_id !== $own) {
            \App\Support\Access::outOfScopeIf($manage || $block->professional_id, 'Solo puedes cambiar tus propias ausencias.');
        }

        return $block;
    }

    private function validated(Request $request, Tenant $tenant, ?string $own, bool $full = true, ?string $ignoreId = null, bool $overlap = true): array
    {
        $validated = $request->validate([
            'professional_id' => 'nullable|uuid|required_without:branch_id',
            'branch_id'       => 'nullable|uuid|required_without:professional_id',
            'starts_at'       => 'required|date_format:' . self::LOCAL_FORMAT,
            'ends_at'         => 'required|date_format:' . self::LOCAL_FORMAT,
            'reason'          => ($full ? 'required' : 'nullable') . '|string|max:255',
            'kind'            => ['nullable', Rule::in(array_keys(AvailabilityBlock::KINDS))],
        ], [
            'professional_id.required_without' => 'Elige a quién se bloquea la agenda.',
            'branch_id.required_without'       => 'Elige a quién se bloquea la agenda.',
            'starts_at.required'               => 'Indica desde cuándo.',
            'ends_at.required'                 => 'Indica hasta cuándo.',
            'reason.required'                  => 'Escribe el motivo.',
        ]);

        $professionalId = $validated['professional_id'] ?? null;
        $branchId = $professionalId ? null : ($validated['branch_id'] ?? null);

        if ($professionalId) {
            Professional::where('tenant_id', $tenant->id)->findOrFail($professionalId);
            \App\Support\Access::outOfScopeIf($own && $professionalId !== $own, 'Solo puedes registrar tus propias ausencias.');
        } else {
            Branch::where('tenant_id', $tenant->id)->findOrFail($branchId);
            \App\Support\Access::outOfScopeIf($own !== null, 'Solo el personal administrativo puede cerrar una sede.');
        }

        $this->assertBranch($request, $professionalId, $branchId);

        $timezone = $this->timezone($tenant, $professionalId, $branchId);
        $startsAt = Carbon::createFromFormat(self::LOCAL_FORMAT, $validated['starts_at'], $timezone)->startOfMinute();
        $endsAt = Carbon::createFromFormat(self::LOCAL_FORMAT, $validated['ends_at'], $timezone)->startOfMinute();

        if ($endsAt->lte($startsAt)) {
            throw ValidationException::withMessages(['ends_at' => 'La fecha de fin debe ser posterior a la de inicio.']);
        }

        if ($full && $overlap) {
            $this->assertNoOverlap($tenant, $professionalId, $branchId, $startsAt, $endsAt, $ignoreId);
        }

        $kind = $validated['kind'] ?? AvailabilityBlock::KIND_OTHER;
        $allowed = $professionalId ? AvailabilityBlock::PROFESSIONAL_KINDS : AvailabilityBlock::BRANCH_KINDS;

        if (!in_array($kind, $allowed, true)) {
            throw ValidationException::withMessages(['kind' => $professionalId
                ? 'Ese tipo es para una sede completa, no para una persona.'
                : 'Ese tipo es para una persona, no para una sede completa.']);
        }

        return [[
            'professional_id' => $professionalId,
            'branch_id'       => $branchId,
            'kind'            => $kind,
            'reason'          => trim((string) ($validated['reason'] ?? '')),
        ], $startsAt, $endsAt];
    }

    private function assertNoOverlap(Tenant $tenant, ?string $professionalId, ?string $branchId, Carbon $startsAt, Carbon $endsAt, ?string $ignoreId): void
    {
        $other = AvailabilityBlock::where('tenant_id', $tenant->id)
            ->when($professionalId, fn ($q) => $q->where('professional_id', $professionalId), fn ($q) => $q->whereNull('professional_id')->where('branch_id', $branchId))
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->where('starts_at', '<', $endsAt->toIso8601String())
            ->where('ends_at', '>', $startsAt->toIso8601String())
            ->with('creator:id,first_name,last_name')
            ->orderBy('starts_at')
            ->first();

        if (!$other) {
            return;
        }

        $zone = $this->timezone($tenant, $professionalId, $branchId);
        $range = Carbon::parse($other->starts_at)->setTimezone($zone)->locale('es')->isoFormat('D [de] MMMM, HH:mm') . ' a ' . Carbon::parse($other->ends_at)->setTimezone($zone)->locale('es')->isoFormat('D [de] MMMM, HH:mm');
        $who = $other->creator ? ' (registrado por ' . \App\Support\Person::name($other->creator) . ')' : '';

        throw ValidationException::withMessages(['starts_at' => 'Ya hay un bloqueo en esas fechas: ' . ($other->reason ?: 'sin motivo') . ', del ' . $range . $who . '. Cambia ese bloqueo en vez de registrar otro.']);
    }

    private function columns(array $data, Carbon $startsAt, Carbon $endsAt): array
    {
        return [
            'professional_id' => $data['professional_id'],
            'branch_id'       => $data['branch_id'],
            'starts_at'       => $startsAt->toIso8601String(),
            'ends_at'         => $endsAt->toIso8601String(),
            'reason'          => $data['reason'],
        ] + (AvailabilityBlock::hasKind() ? ['kind' => $data['kind']] : []);
    }

    private function notifyAffected(Tenant $tenant, AvailabilityBlock $block, string $actorId): void
    {
        $zone = $this->timezone($tenant, $block->professional_id, $block->branch_id);
        $from = Carbon::parse($block->starts_at)->setTimezone($zone);
        $what = ($block->professional ? "La ausencia de {$block->professional->display_name}" : 'El cierre de ' . ($block->branch?->name ?? 'la sede')) . ' del ' . $from->locale('es')->isoFormat('D [de] MMMM');
        $appointments = $this->affectedQuery($tenant, $block->professional_id, $block->branch_id, Carbon::parse($block->starts_at), Carbon::parse($block->ends_at))->get(['id', 'professional_id', 'branch_id']);

        \App\Support\DueNotices::closure($tenant, $appointments, $what, '/agenda', $actorId, "block:{$block->id}:" . Carbon::parse($block->starts_at)->format('YmdHi') . '-' . Carbon::parse($block->ends_at)->format('YmdHi'), $block->professional ? 'Tu ausencia del ' . $from->locale('es')->isoFormat('D [de] MMMM') : null);
    }

    private function affectedQuery(Tenant $tenant, ?string $professionalId, ?string $branchId, Carbon $startsAt, Carbon $endsAt): Builder
    {
        return Appointment::where('tenant_id', $tenant->id)
            ->whereIn('status', self::AFFECTED_STATUSES)
            ->when($professionalId, fn ($q) => $q->where('professional_id', $professionalId))
            ->when(!$professionalId, fn ($q) => $q->where('branch_id', $branchId))
            ->where('starts_at', '<', $endsAt->toIso8601String())
            ->where('ends_at', '>', $startsAt->toIso8601String())
            ->where('ends_at', '>', now()->toIso8601String());
    }

    private function affectedList(Tenant $tenant, ?string $professionalId, ?string $branchId, Carbon $startsAt, Carbon $endsAt): array
    {
        return $this->mapAffected($tenant, $this->affectedQuery($tenant, $professionalId, $branchId, $startsAt, $endsAt));
    }

    private function mapAffected(Tenant $tenant, Builder $query): array
    {
        return $query
            ->with(['customer:id,first_name,last_name', 'service:id,name', 'professional:id,display_name', 'branch:id,timezone'])
            ->orderBy('starts_at')
            ->limit(100)
            ->get()
            ->map(function (Appointment $a) use ($tenant) {
                $timezone = AppointmentScheduler::timezone($a->branch ?? new Branch(), $tenant);

                return [
                    'id'           => $a->id,
                    'code'         => $a->code,
                    'status'       => $a->status,
                    'status_name'  => AppointmentFlow::name($tenant, $a->status),
                    'starts_at'    => $a->starts_at->copy()->setTimezone($timezone)->format(self::LOCAL_FORMAT),
                    'ends_at'      => $a->ends_at->copy()->setTimezone($timezone)->format(self::LOCAL_FORMAT),
                    'customer'     => $a->customer ? \App\Support\Person::name($a->customer) : null,
                    'service'      => $a->service?->name,
                    'professional' => $a->professional?->display_name,
                    'package'      => \App\Support\Packages::ready() && $a->customer_package_id ? \Illuminate\Support\Facades\DB::table('customer_packages')->where('id', $a->customer_package_id)->value('code') : null,
                ];
            })
            ->all();
    }

    private function present(AvailabilityBlock $block, Tenant $tenant, ?string $own): array
    {
        $timezone = $this->timezone($tenant, $block->professional_id, $block->branch_id);
        $startsAt = Carbon::parse($block->starts_at);
        $endsAt = Carbon::parse($block->ends_at);
        $kind = $block->kindKey();

        return [
            'id'              => $block->id,
            'professional_id' => $block->professional_id,
            'branch_id'       => $block->branch_id,
            'professional'    => $block->professional ? ['id' => $block->professional->id, 'display_name' => $block->professional->display_name] : null,
            'branch'          => $block->branch ? ['id' => $block->branch->id, 'name' => $block->branch->name] : null,
            'scope'           => $block->professional_id ? 'professional' : 'branch',
            'kind'            => $kind,
            'kind_label'      => AvailabilityBlock::KINDS[$kind] ?? AvailabilityBlock::KINDS[AvailabilityBlock::KIND_OTHER],
            'overridable'     => $block->isOverridable(),
            'reason'          => $block->reason,
            'starts_at'       => $startsAt->copy()->setTimezone($timezone)->format(self::LOCAL_FORMAT),
            'ends_at'         => $endsAt->copy()->setTimezone($timezone)->format(self::LOCAL_FORMAT),
            'state'           => $endsAt->lte(now()) ? 'past' : ($startsAt->lte(now()) ? 'current' : 'upcoming'),
            'affected_count'  => $this->affectedQuery($tenant, $block->professional_id, $block->branch_id, $startsAt, $endsAt)->count(),
            'can_manage'      => $own === null || $block->professional_id === $own,
            'created_by_name' => $block->created_by ? (($creator = $block->creator) ? \App\Support\Person::name($creator) : null) : null,
            'created_at'      => $block->created_at ? Carbon::parse($block->created_at)->setTimezone($timezone)->format(self::LOCAL_FORMAT) : null,
            'timezone'        => $timezone,
            'series_id'       => AvailabilityBlock::hasSeries() ? $block->series_id : null,
            'repeat_label'    => AvailabilityBlock::hasSeries() ? $block->repeat_label : null,
        ];
    }
}
