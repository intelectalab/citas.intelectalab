<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenant;
use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Support\Access;
use App\Support\Audit;
use App\Support\Invoicing;
use App\Support\ListPage;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InvoiceController extends Controller
{
    use ResolvesTenant;

    private const MAX_ROWS = 500;

    private function tenant(Request $request): Tenant
    {
        return $this->currentTenant($request, ['settings', 'activeSubscription.plan']);
    }

    private function find(Request $request, Tenant $tenant, string $id): object
    {
        $invoice = DB::table('invoices')->where('tenant_id', $tenant->id)->where('id', $id)->first();
        abort_unless($invoice, 404);
        Access::assertBranch($request->user(), $invoice->branch_id);

        return $invoice;
    }

    private function row(object $invoice, array $extra = []): array
    {
        $iso = fn ($value) => $value ? Carbon::parse($value)->toIso8601String() : null;

        return Invoicing::present($invoice) + [
            'sale_id'     => $invoice->sale_id,
            'branch_id'   => $invoice->branch_id,
            'voided_at'   => $iso($invoice->voided_at ?? null),
            'void_reason' => $invoice->void_reason ?? null,
            'can_resend'  => $invoice->status === 'issued' && $invoice->doc_type !== Invoicing::TICKET && in_array($invoice->sunat_status, ['pending', 'rejected'], true),
            'can_void'    => $invoice->status === 'issued' && $invoice->doc_type !== Invoicing::CREDIT_NOTE,
            'void_plan'   => !$invoice->simulated && $invoice->doc_type !== Invoicing::TICKET && $invoice->sunat_status !== 'rejected'
                ? (Invoicing::voidWindowOpen($invoice) ? 'baja' : 'credit_note')
                : 'local',
        ] + $extra;
    }

    public function index(Request $request)
    {
        $tenant = $this->tenant($request);
        $info = [
            'can_manage' => $request->user()->allows('sales.delete'),
            'can_issue'  => $request->user()->allows('sales.create'),
            'voidable'   => true,
            'provider'   => Invoicing::provider($tenant)->key(),
            'void_days'  => Invoicing::VOID_DAYS,
            'not_ready'  => null,
        ];

        if (ListPage::wanted($request)) {
            return response()->json($this->page($request, $tenant) + $info);
        }

        $rows = $this->listQuery($request, $tenant)->orderByDesc('i.issued_at')->limit(self::MAX_ROWS)->get();

        return response()->json($info + ['invoices' => $this->rows($rows)]);
    }

    private function listQuery(Request $request, Tenant $tenant)
    {
        return DB::table('invoices as i')
            ->leftJoin('sales as s', 's.id', '=', 'i.sale_id')
            ->leftJoin('branches as b', 'b.id', '=', 'i.branch_id')
            ->leftJoin('invoices as r', 'r.id', '=', 'i.reference_invoice_id')
            ->where('i.tenant_id', $tenant->id)
            ->when(Access::branchLimit($request->user()), fn ($q, $id) => $q->where('i.branch_id', $id))
            ->select(['i.*', 's.code as sale_code', 'b.name as branch_name', 'r.serie as ref_serie', 'r.number as ref_number']);
    }

    private function rows($rows): array
    {
        $refunded = DB::table('sale_refunds')->whereIn('sale_id', $rows->pluck('sale_id')->unique())->pluck('sale_id')->flip();

        return $rows->map(fn ($i) => $this->row($i, [
            'sale_code'   => $i->sale_code,
            'branch_name' => $i->branch_name,
            'reference'   => $i->ref_serie ? sprintf('%s-%08d', $i->ref_serie, $i->ref_number) : null,
            'has_refund'  => $refunded->has($i->sale_id),
        ]))->values()->all();
    }

    private function page(Request $request, Tenant $tenant): array
    {
        $validated = $request->validate([
            'view'      => 'nullable|in:all,attention,credit,voided',
            'state'     => 'nullable|in:today,accepted,simulated,rejected,pending',
            'branch_id' => 'nullable|uuid',
            'search'    => 'nullable|string|max:100',
        ]);

        $today = now($tenant->zone())->startOfDay()->utc()->toIso8601String();
        $sent = "i.status = 'issued' and i.sunat_status <> 'not_applicable'";
        $conditions = [
            'attention' => ["i.status = 'issued' and i.sunat_status in ('pending', 'rejected')", []],
            'credit'    => ["i.doc_type = 'nota_credito'", []],
            'voided'    => ["i.status = 'voided'", []],
            'today'     => ["i.status = 'issued' and i.issued_at >= ?", [$today]],
            'accepted'  => ["{$sent} and not i.simulated and i.sunat_status in ('accepted', 'observed')", []],
            'simulated' => ["{$sent} and i.simulated", []],
            'rejected'  => ["{$sent} and i.sunat_status = 'rejected'", []],
            'pending'   => ["{$sent} and i.sunat_status = 'pending'", []],
        ];

        $counts = DB::table('invoices as i')
            ->where('i.tenant_id', $tenant->id)
            ->when(Access::branchLimit($request->user()), fn ($q, $id) => $q->where('i.branch_id', $id))
            ->selectRaw('count(*) as "all"');
        foreach ($conditions as $key => [$sql, $bindings]) {
            $counts->selectRaw("count(*) filter (where {$sql}) as {$key}", $bindings);
        }

        $query = $this->listQuery($request, $tenant)->when($validated['branch_id'] ?? null, fn ($q, $id) => $q->where('i.branch_id', $id));
        foreach (['view', 'state'] as $param) {
            if ($condition = $conditions[$validated[$param] ?? ''] ?? null) {
                $query->whereRaw(...$condition);
            }
        }
        ListPage::dates($query, $request, 'issued_at', 'i.issued_at', $tenant->zone());
        ListPage::search($query, $request, ["i.serie || '-' || lpad(i.number::text, 8, '0')", 'i.customer_name', 'i.customer_doc_number', 's.code']);
        ListPage::sort($query, $request, ['issued_at' => 'i.issued_at', 'total' => 'i.total', 'customer' => 'i.customer_name', 'number' => "i.serie || '-' || lpad(i.number::text, 8, '0')"], 'i.issued_at');
        $query->orderBy('i.id');

        return ListPage::run($query, $request, fn ($rows) => $this->rows($rows)) + [
            'counts' => array_map('intval', (array) $counts->first()),
        ];
    }

    public function file(string $invoice, string $kind)
    {
        return Invoicing::serveFile($invoice, $kind);
    }

    public function planFile(string $planInvoice, string $kind)
    {
        return Invoicing::serveFile($planInvoice, $kind, \App\Support\InvoiceFiles::PLANS);
    }

    public function resend(Request $request, string $invoice)
    {
        $tenant = $this->tenant($request);
        $invoice = $this->find($request, $tenant, $invoice);

        if ($invoice->status !== 'issued' || $invoice->doc_type === Invoicing::TICKET || !in_array($invoice->sunat_status, ['pending', 'rejected'], true)) {
            return response()->json(['message' => 'Este comprobante no necesita reenviarse.', 'code' => 'NOT_RESENDABLE'], 422);
        }

        DB::table('invoices')->where('id', $invoice->id)->update(['send_attempts' => 0]);

        Invoicing::deliver($tenant, $invoice->id);

        return response()->json($this->row(DB::table('invoices')->where('id', $invoice->id)->first()));
    }

    public function void(Request $request, string $invoice)
    {
        $tenant = $this->tenant($request);
        $validated = $request->validate(['reason' => 'required|string|min:5|max:255'], [
            'reason.required' => 'Escribe por qué se anula el comprobante.',
            'reason.min'      => 'Escribe por qué se anula el comprobante.',
        ]);

        return DB::transaction(function () use ($request, $tenant, $invoice, $validated) {
            $invoice = DB::table('invoices')->where('tenant_id', $tenant->id)->where('id', $invoice)->lockForUpdate()->first();
            abort_unless($invoice, 404);
            Access::assertBranch($request->user(), $invoice->branch_id);

            if ($invoice->status === 'voided') {
                throw ValidationException::withMessages(['invoice' => 'Este comprobante ya está anulado.']);
            }

            if ($invoice->doc_type === Invoicing::CREDIT_NOTE) {
                throw ValidationException::withMessages(['invoice' => 'Una nota de crédito no se anula desde aquí.']);
            }

            if (DB::table('sale_refunds')->where('sale_id', $invoice->sale_id)->exists()) {
                throw ValidationException::withMessages(['invoice' => 'La venta de este comprobante tiene devoluciones con nota de crédito. Para corregirlo, comunícate con tu contador.']);
            }

            $values = Invoicing::void($tenant, $invoice, $validated['reason'], $request->user());
            DB::table('invoices')->where('id', $invoice->id)->update($values);

            Audit::log($request, 'invoice.voided', [
                'tenant'       => $tenant->id,
                'entity_type'  => 'invoice',
                'entity_id'    => $invoice->id,
                'entity_label' => sprintf('%s %s-%08d', Invoicing::LABELS[$invoice->doc_type] ?? $invoice->doc_type, $invoice->serie, $invoice->number),
                'branch_id'    => $invoice->branch_id,
                'after'        => ['status' => 'Anulado', 'reason' => $validated['reason']] + (isset($values['void_method']) ? ['void_method' => ['baja' => 'Comunicación de baja a SUNAT', 'credit_note' => 'Nota de crédito', 'local' => 'Solo en el sistema'][$values['void_method']]] : []),
            ]);

            return response()->json($this->row(DB::table('invoices')->where('id', $invoice->id)->first()));
        });
    }
}
