<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Support\Access;
use App\Support\Audit;
use App\Support\Currency;
use App\Support\Reconciliation;
use App\Support\Sales;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ReconciliationController extends Controller
{
    private function tenant(Request $request): Tenant
    {
        $tenant = $request->user()->tenant;
        abort_unless($tenant instanceof Tenant, 403);
        abort_unless(Sales::ready() && Reconciliation::ready(), 503, 'Falta actualizar la base de datos: ejecuta php artisan migrate.');

        return $tenant->loadMissing('settings');
    }

    public function index(Request $request)
    {
        $tenant = $this->tenant($request);
        $validated = $request->validate([
            'from'      => 'nullable|date_format:Y-m-d',
            'to'        => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'branch_id' => 'nullable|uuid',
            'method'    => ['nullable', Rule::in(Reconciliation::METHODS)],
            'status'    => ['nullable', Rule::in(array_keys(Reconciliation::STATUSES))],
        ], ['to.after_or_equal' => 'La fecha final no puede ser anterior a la inicial.']);

        $zone = $tenant->zone();
        $to = isset($validated['to']) ? Carbon::parse($validated['to'], $zone)->startOfDay() : now($zone)->startOfDay();
        $from = isset($validated['from']) ? Carbon::parse($validated['from'], $zone)->startOfDay() : $to->copy()->subDays(6);

        if ($from->diffInDays($to) > 366) {
            throw ValidationException::withMessages(['from' => 'Elige un periodo de hasta un año.']);
        }

        $limit = Access::branchLimit($request->user());
        $branchId = $limit ?: ($validated['branch_id'] ?? null);

        if ($branchId) {
            abort_unless(DB::table('branches')->where('tenant_id', $tenant->id)->where('id', $branchId)->exists(), 404);
        }

        $status = $validated['status'] ?? 'pending';
        $query = Reconciliation::query($tenant, $branchId, $from, $to->copy()->addDay(), $validated['method'] ?? null);

        return response()->json([
            'from'          => $from->format('Y-m-d'),
            'to'            => $to->format('Y-m-d'),
            'branch_id'     => $branchId,
            'branch_locked' => (bool) $limit,
            'method'        => $validated['method'] ?? null,
            'status'        => $status,
            'currency'      => Currency::of($tenant),
            'methods'       => collect(Reconciliation::METHODS)->map(fn ($m) => ['value' => $m, 'label' => Reconciliation::label($m)])->values(),
            'statuses'      => collect(Reconciliation::STATUSES)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values(),
            'branches'      => DB::table('branches')->where('tenant_id', $tenant->id)->when($limit, fn ($q, $id) => $q->where('id', $id))->orderBy('name')->get(['id', 'name']),
            'summary'       => Reconciliation::summary($query),
            'payments'      => Reconciliation::rows($query, $status),
            'can_edit'      => $request->user()->allows('cash.approve'),
        ]);
    }

    private function ids(Request $request, Tenant $tenant): array
    {
        $validated = $request->validate([
            'payment_ids'   => 'required|array|min:1|max:500',
            'payment_ids.*' => 'uuid',
        ], ['payment_ids.required' => 'Elige al menos un pago.']);

        $limit = Access::branchLimit($request->user());
        $ids = DB::table('payments')->where('tenant_id', $tenant->id)->whereIn('id', $validated['payment_ids'])
            ->when($limit, fn ($q, $id) => $q->where('branch_id', $id))->pluck('id')->all();

        abort_if(count($ids) === 0, 404);

        return $ids;
    }

    public function mark(Request $request)
    {
        $tenant = $this->tenant($request);
        $ids = $this->ids($request, $tenant);
        $validated = $request->validate([
            'received' => 'nullable|numeric|min:0|max:99999999',
            'fee'      => 'nullable|numeric|min:0|max:99999999',
            'note'     => 'nullable|string|max:300',
        ], [
            'received.numeric' => 'Escribe el monto que llegó como un número.',
            'fee.numeric'      => 'Escribe la comisión como un número.',
        ]);

        $single = count($ids) === 1 ? DB::table('payments')->where('id', $ids[0])->first() : null;

        if (isset($validated['fee']) && $single && (float) $validated['fee'] > (float) $single->amount) {
            throw ValidationException::withMessages(['fee' => 'La comisión no puede ser mayor que el pago.']);
        }

        $count = Reconciliation::mark(
            $tenant,
            $ids,
            $single && isset($validated['received']) ? round((float) $validated['received'], 2) : null,
            $single && isset($validated['fee']) ? round((float) $validated['fee'], 2) : null,
            trim((string) ($validated['note'] ?? '')) ?: null,
            $request->user(),
        );

        Audit::log($request, 'payment.reconciled', [
            'tenant'       => $tenant->id,
            'entity_type'  => 'payment',
            'entity_id'    => $single?->id,
            'entity_label' => $count === 1 ? 'Un pago' : "{$count} pagos",
            'after'        => array_filter([
                'reconciled_count' => $count,
                'received_amount'  => $single && isset($validated['received']) ? Currency::format((float) $validated['received'], $single->currency) : null,
                'fee_amount'       => $single && isset($validated['fee']) ? Currency::format((float) $validated['fee'], $single->currency) : null,
                'note'             => $validated['note'] ?? null,
            ], fn ($v) => $v !== null && $v !== ''),
        ]);

        return response()->json(['ok' => true, 'count' => $count]);
    }

    public function unmark(Request $request)
    {
        $tenant = $this->tenant($request);
        $ids = $this->ids($request, $tenant);
        $count = Reconciliation::unmark($tenant, $ids);

        Audit::log($request, 'payment.unreconciled', [
            'tenant'       => $tenant->id,
            'entity_type'  => 'payment',
            'entity_label' => $count === 1 ? 'Un pago' : "{$count} pagos",
            'after'        => ['reconciled_count' => $count],
        ]);

        return response()->json(['ok' => true, 'count' => $count]);
    }
}
