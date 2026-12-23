<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenant;
use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Cash;
use App\Support\GatewayRefunds;
use App\Support\Invoicing;
use App\Support\Refunds;
use App\Support\Sales;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use App\Support\Access;
use App\Support\Audit;
use App\Support\Currency;

class SalesController extends Controller
{
    use ResolvesTenant;

    private const MAX_ROWS = 500;

    private function tenant(Request $request): Tenant
    {
        return $this->currentTenant($request, ['settings', 'activeSubscription.plan']);
    }

    private function assertAdmin(User $user, string $what, string $permission = 'sales.delete'): void
    {
        abort_unless($user->allows($permission), 403, "Tu cuenta no tiene permiso para {$what}.");
    }

    private function find(Tenant $tenant, string $id): object
    {
        $sale = DB::table('sales as s')->where('s.tenant_id', $tenant->id)->where('s.id', $id)->select('s.*')->first();
        abort_unless($sale, 404);
        Access::assertBranch(request()->user(), $sale->branch_id);
        Access::outOfScopeIf(!DB::table('sales as s')->where('s.id', $id)->tap(fn ($q) => self::onlyOwn($q, request()->user()))->exists(), 'Con tu rol solo puedes ver las ventas de tus propias citas.');

        return $sale;
    }

    public static function onlyOwn($query, User $user, string $sale = 's'): void
    {
        $own = Access::ownProfessionalId($user);

        if ($own === null) {
            return;
        }

        if (!\Illuminate\Support\Str::isUuid($own)) {
            $query->where("{$sale}.created_by", $user->id);

            return;
        }

        $query->where(fn ($q) => $q
            ->where("{$sale}.created_by", $user->id)
            ->orWhereIn("{$sale}.appointment_id", DB::table('appointments')->where('professional_id', $own)->select('id'))
            ->orWhereExists(fn ($e) => $e->from('sale_items as own_i')
                ->leftJoin('appointments as own_a', 'own_a.id', '=', 'own_i.appointment_id')
                ->whereColumn('own_i.sale_id', "{$sale}.id")
                ->where(fn ($w) => $w->where('own_i.professional_id', $own)->orWhere('own_a.professional_id', $own))));
    }

    private function salesBase(Request $request, Tenant $tenant)
    {
        return DB::table('sales as s')
            ->where('s.tenant_id', $tenant->id)
            ->when(Access::branchLimit($request->user()), fn ($q, $id) => $q->where('s.branch_id', $id))
            ->tap(fn ($q) => self::onlyOwn($q, $request->user()));
    }

    private function salesView($query, string $view): void
    {
        $refunded = fn ($q) => $q->whereExists(fn ($e) => $e->from('sale_refunds as rf')->whereColumn('rf.sale_id', 's.id'));

        match ($view) {
            'open'     => $query->whereIn('s.status', ['pending', 'partial'])->whereNull('s.deposit_outcome'),
            'paid'     => $query->where('s.status', 'paid'),
            'refunded' => $query->where('s.status', '!=', 'void')->tap($refunded),
            'void'     => $query->where('s.status', 'void'),
            default    => null,
        };
    }

    private function salesPage(Request $request, Tenant $tenant)
    {
        $filters = $request->validate([
            'view'      => 'nullable|in:all,open,paid,refunded,void,unbilled',
            'status'    => 'nullable|in:pending,partial,paid,partially_refunded,refunded,void',
            'branch_id' => 'nullable|uuid',
            'item_type' => 'nullable|string|max:30',
            'search'    => 'nullable|string|max:200',
            'sort'      => 'nullable|string|max:30',
        ]);
        $zone = $tenant->zone();
        $own = Currency::of($tenant);
        $view = $filters['view'] ?? 'all';

        if ($view === 'unbilled') {
            $query = $this->unbilledQuery($tenant)
                ->when($filters['branch_id'] ?? null, fn ($q, $id) => $q->where('a.branch_id', $id))
                ->tap(fn ($q) => \App\Support\ListPage::dates($q, $request, 'created_at', 'a.starts_at', $zone))
                ->tap(fn ($q) => \App\Support\ListPage::search($q, $request, ['a.code', "c.first_name || ' ' || c.last_name", 'sv.name']));
            \App\Support\ListPage::sort($query, $request, ['created_at' => 'a.starts_at', 'total' => 'a.price', 'balance' => 'a.price', 'customer' => "c.first_name || ' ' || c.last_name"], 'a.starts_at');
            $page = \App\Support\ListPage::run($query, $request, fn ($rows) => $rows->map(fn ($a) => $this->presentUnbilled($a))->all());
        } else {
            $query = $this->salesBase($request, $tenant)
                ->leftJoin('customers as c', 'c.id', '=', 's.customer_id')
                ->leftJoin('branches as b', 'b.id', '=', 's.branch_id')
                ->leftJoin('appointments as a', 'a.id', '=', 's.appointment_id')
                ->tap(fn ($q) => $this->salesView($q, $view))
                ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('s.status', $status))
                ->when($filters['branch_id'] ?? null, fn ($q, $id) => $q->where('s.branch_id', $id))
                ->when($filters['item_type'] ?? null, fn ($q, $type) => $q->whereExists(fn ($e) => $e->from('sale_items as ti')->whereColumn('ti.sale_id', 's.id')->where('ti.item_type', $type)))
                ->tap(fn ($q) => \App\Support\ListPage::dates($q, $request, 'created_at', 's.created_at', $zone));

            if ($term = trim((string) ($filters['search'] ?? ''))) {
                $query->where(function ($q) use ($term) {
                    foreach (['s.code', "coalesce(c.first_name, '') || ' ' || coalesce(c.last_name, '')", 'a.code'] as $i => $expression) {
                        \App\Support\Search::contains($q, "coalesce({$expression}, '')", $term, $i === 0 ? 'and' : 'or');
                    }
                    $q->orWhereExists(function ($e) use ($term) {
                        $e->from('sale_items as si')->leftJoin('appointments as sa', 'sa.id', '=', 'si.appointment_id')->whereColumn('si.sale_id', 's.id')
                            ->where(fn ($w) => \App\Support\Search::contains($w, "coalesce(si.description, '')", $term)->tap(fn ($w) => \App\Support\Search::orContains($w, "coalesce(sa.code, '')", $term)));
                    });
                    $q->orWhereExists(function ($e) use ($term) {
                        $e->from('invoices as iv')->whereColumn('iv.sale_id', 's.id')->where('iv.status', 'issued')
                            ->where(fn ($w) => \App\Support\Search::contains($w, "iv.serie || '-' || lpad(iv.number::text, 8, '0')", $term));
                    });
                });
            }

            \App\Support\ListPage::sort($query, $request, [
                'created_at' => 's.created_at',
                'total'      => 's.total',
                'balance'    => 's.balance',
                'customer'   => "c.first_name || ' ' || c.last_name",
                'status'     => 's.status',
            ], 's.created_at');
            $query->select(['s.*', 'c.first_name', 'c.last_name', 'b.name as branch_name', 'a.code as appointment_code']);
            $page = \App\Support\ListPage::run($query, $request, fn ($rows) => $this->presentSales($rows)->all());
        }

        $counts = [];
        foreach (['all', 'open', 'paid', 'refunded', 'void'] as $key) {
            $counts[$key] = $this->salesBase($request, $tenant)->tap(fn ($q) => $this->salesView($q, $key))->count();
        }
        $unbilledCount = $this->unbilledQuery($tenant)->count();
        $todayStart = now($zone)->startOfDay()->utc();
        $live = fn () => $this->salesBase($request, $tenant)->where('s.status', '!=', 'void')->where(fn ($q) => $q->whereNull('s.currency')->orWhere('s.currency', $own));
        $todays = $live()->where('s.created_at', '>=', $todayStart)->selectRaw('count(*) as n, coalesce(sum(s.total), 0) as total')->first();
        $todaysRefunded = (float) DB::table('sale_refunds')->whereIn('sale_id', $live()->where('s.created_at', '>=', $todayStart)->select('s.id'))->sum('amount');
        $open = $this->salesBase($request, $tenant)->tap(fn ($q) => $this->salesView($q, 'open'))->where(fn ($q) => $q->whereNull('s.currency')->orWhere('s.currency', $own))->selectRaw('count(*) as n, coalesce(sum(s.balance), 0) as total')->first();

        return $page + [
            'counts'   => $counts + ['unbilled' => $unbilledCount],
            'unbilled_tab' => $unbilledCount > 0 || !Sales::mustPayFirst($tenant),
            'today'    => ['count' => (int) $todays->n, 'total' => round((float) $todays->total - $todaysRefunded, 2)],
            'open'     => ['count' => (int) $open->n, 'total' => round((float) $open->total, 2)],
            'branches' => $this->salesBase($request, $tenant)->join('branches as ob', 'ob.id', '=', 's.branch_id')->distinct()->orderBy('ob.name')->get(['ob.id', 'ob.name'])->map(fn ($b) => ['value' => $b->id, 'label' => $b->name])->values(),
            'item_types' => DB::table('sale_items as it')->whereIn('it.sale_id', $this->salesBase($request, $tenant)->select('s.id'))->whereNotNull('it.item_type')->distinct()->pluck('it.item_type')->values(),
        ];
    }

    private function presentSales($sales)
    {
        $iso = fn ($value) => $value ? Carbon::parse($value)->toIso8601String() : null;
        $ids = $sales->pluck('id');
        $items = DB::table('sale_items as i')->leftJoin('appointments as a', 'a.id', '=', 'i.appointment_id')->whereIn('i.sale_id', $ids)->get(['i.sale_id', 'i.description', 'i.quantity', 'i.item_type', 'a.code as appointment_code'])->groupBy('sale_id');
        $invoices = DB::table('invoices')->whereIn('sale_id', $ids)->where('status', 'issued')->where('doc_type', '!=', Invoicing::CREDIT_NOTE)->get()->keyBy('sale_id');
        $refunds = DB::table('sale_refunds')->whereIn('sale_id', $ids)->groupBy('sale_id')->selectRaw('sale_id, sum(amount) as total')->pluck('total', 'sale_id');

        return $sales->map(fn ($s) => [
            'id'               => $s->id,
            'code'             => $s->code,
            'status'           => $s->status,
            'status_label'     => Sales::label($s),
            'created_at'       => $iso($s->created_at),
            'branch_id'        => $s->branch_id,
            'branch_name'      => $s->branch_name,
            'customer'         => $s->customer_id ? ['id' => $s->customer_id, 'name' => \App\Support\Person::name($s)] : null,
            'appointment_code' => ($items[$s->id] ?? collect())->pluck('appointment_code')->filter()->implode(', ') ?: $s->appointment_code,
            'item_types'       => ($items[$s->id] ?? collect())->pluck('item_type')->filter()->unique()->values(),
            'detail'           => ($items[$s->id] ?? collect())->map(fn ($i) => ((float) $i->quantity > 1 ? (int) $i->quantity . ' × ' : '') . $i->description)->implode(', '),
            'total'            => round((float) $s->total, 2),
            'currency'         => $s->currency ?? Currency::DEFAULT,
            'paid'             => round((float) $s->paid, 2),
            'balance'          => round((float) $s->balance, 2),
            'refunded'         => round((float) ($refunds[$s->id] ?? 0), 2),
            'deposit_outcome'  => $s->deposit_outcome ?? null,
            'invoice_number'   => isset($invoices[$s->id]) ? sprintf('%s-%08d', $invoices[$s->id]->serie, $invoices[$s->id]->number) : null,
            'invoice_label'    => isset($invoices[$s->id]) ? (Invoicing::LABELS[$invoices[$s->id]->doc_type] ?? null) : null,
        ])->values();
    }

    public function index(Request $request)
    {
        $tenant = $this->tenant($request);

        if (\App\Support\ListPage::wanted($request)) {
            return response()->json($this->salesPage($request, $tenant) + [
                'can_manage'   => $request->user()->allows('sales.delete'),
                'refunded_30d' => $this->refunded30($request, $tenant),
            ]);
        }

        $iso = fn ($value) => $value ? Carbon::parse($value)->toIso8601String() : null;

        $sales = DB::table('sales as s')
            ->leftJoin('customers as c', 'c.id', '=', 's.customer_id')
            ->leftJoin('branches as b', 'b.id', '=', 's.branch_id')
            ->leftJoin('appointments as a', 'a.id', '=', 's.appointment_id')
            ->where('s.tenant_id', $tenant->id)
            ->when(Access::branchLimit($request->user()), fn ($q, $id) => $q->where('s.branch_id', $id))
            ->tap(fn ($q) => self::onlyOwn($q, $request->user()))
            ->orderByDesc('s.created_at')
            ->limit(self::MAX_ROWS)
            ->get(['s.*', 'c.first_name', 'c.last_name', 'b.name as branch_name', 'a.code as appointment_code']);

        $ids = $sales->pluck('id');
        $items = DB::table('sale_items as i')->leftJoin('appointments as a', 'a.id', '=', 'i.appointment_id')->whereIn('i.sale_id', $ids)->get(['i.sale_id', 'i.description', 'i.quantity', 'i.item_type', 'a.code as appointment_code'])->groupBy('sale_id');
        $invoices = DB::table('invoices')->whereIn('sale_id', $ids)->where('status', 'issued')->where('doc_type', '!=', Invoicing::CREDIT_NOTE)->get()->keyBy('sale_id');
        $refunds = DB::table('sale_refunds')->whereIn('sale_id', $ids)->groupBy('sale_id')->selectRaw('sale_id, sum(amount) as total')->pluck('total', 'sale_id');

        $refunded30 = (float) DB::table('sale_refunds as r')
            ->join('sales as s', 's.id', '=', 'r.sale_id')
            ->where('r.tenant_id', $tenant->id)
            ->where('r.created_at', '>=', now()->subDays(30))
            ->when(Access::branchLimit($request->user()), fn ($q, $id) => $q->where('s.branch_id', $id))
            ->where('s.currency', Currency::of($tenant))
            ->sum('r.amount');
        $refundedCount = (int) DB::table('sale_refunds as r')
            ->join('sales as s', 's.id', '=', 'r.sale_id')
            ->where('r.tenant_id', $tenant->id)
            ->where('r.created_at', '>=', now()->subDays(30))
            ->when(Access::branchLimit($request->user()), fn ($q, $id) => $q->where('s.branch_id', $id))
            ->where('s.currency', Currency::of($tenant))
            ->count();

        return response()->json([
            'can_manage' => $request->user()->allows('sales.delete'),
            'refunded_30d' => ['total' => round($refunded30, 2), 'count' => $refundedCount],
            'unbilled'   => ($unbilled = $this->unbilled($tenant)) || !Sales::mustPayFirst($tenant) ? $unbilled : null,
            'sales'      => $sales->map(fn ($s) => [
                'id'               => $s->id,
                'code'             => $s->code,
                'status'           => $s->status,
                'status_label'     => Sales::label($s),
                'created_at'       => $iso($s->created_at),
                'branch_id'        => $s->branch_id,
                'branch_name'      => $s->branch_name,
                'customer'         => $s->customer_id ? ['id' => $s->customer_id, 'name' => \App\Support\Person::name($s)] : null,
                'appointment_code' => ($items[$s->id] ?? collect())->pluck('appointment_code')->filter()->implode(', ') ?: $s->appointment_code,
                'item_types'       => ($items[$s->id] ?? collect())->pluck('item_type')->filter()->unique()->values(),
                'detail'           => ($items[$s->id] ?? collect())->map(fn ($i) => ((float) $i->quantity > 1 ? (int) $i->quantity . ' × ' : '') . $i->description)->implode(', '),
                'total'            => round((float) $s->total, 2),
                'currency'         => $s->currency ?? Currency::DEFAULT,
                'paid'             => round((float) $s->paid, 2),
                'balance'          => round((float) $s->balance, 2),
                'refunded'         => round((float) ($refunds[$s->id] ?? 0), 2),
                'deposit_outcome'  => $s->deposit_outcome ?? null,
                'invoice_number'   => isset($invoices[$s->id]) ? sprintf('%s-%08d', $invoices[$s->id]->serie, $invoices[$s->id]->number) : null,
                'invoice_label'    => isset($invoices[$s->id]) ? (Invoicing::LABELS[$invoices[$s->id]->doc_type] ?? null) : null,
            ])->values(),
        ]);
    }

    private function refunded30(Request $request, Tenant $tenant): array
    {
        $query = fn () => DB::table('sale_refunds as r')
            ->join('sales as s', 's.id', '=', 'r.sale_id')
            ->where('r.tenant_id', $tenant->id)
            ->where('r.created_at', '>=', now()->subDays(30))
            ->when(Access::branchLimit($request->user()), fn ($q, $id) => $q->where('s.branch_id', $id))
            ->where('s.currency', Currency::of($tenant));

        return ['total' => round((float) $query()->sum('r.amount'), 2), 'count' => (int) $query()->count()];
    }

    private function unbilledQuery(Tenant $tenant)
    {
        return DB::table('appointments as a')
            ->leftJoin('customers as c', 'c.id', '=', 'a.customer_id')
            ->leftJoin('services as sv', 'sv.id', '=', 'a.service_id')
            ->leftJoin('branches as b', 'b.id', '=', 'a.branch_id')
            ->where('a.tenant_id', $tenant->id)
            ->when(Access::branchLimit(request()->user()), fn ($q, $id) => $q->where('a.branch_id', $id))
            ->where('a.status', \App\Support\AppointmentFlow::COMPLETED)
            ->where('a.price', '>', 0)
            ->whereNotExists(fn ($q) => $q->from('sale_items as i')->join('sales as s', 's.id', '=', 'i.sale_id')->whereColumn('i.appointment_id', 'a.id')->where('s.status', '!=', 'void'))
            ->select(['a.*', 'c.first_name', 'c.last_name', 'sv.name as service_name', 'b.name as branch_name']);
    }

    private function presentUnbilled(object $a): array
    {
        return [
            'appointment_id'   => $a->id,
            'appointment_code' => $a->code,
            'at'               => Carbon::parse($a->starts_at)->toIso8601String(),
            'branch_id'        => $a->branch_id,
            'branch_name'      => $a->branch_name,
            'customer'         => $a->customer_id ? ['id' => $a->customer_id, 'name' => \App\Support\Person::name($a)] : null,
            'detail'           => $a->service_name,
            'total'            => round((float) $a->price, 2),
            'currency'         => $a->currency ?? Currency::DEFAULT,
        ];
    }

    private function unbilled(Tenant $tenant): array
    {
        return DB::table('appointments as a')
            ->leftJoin('customers as c', 'c.id', '=', 'a.customer_id')
            ->leftJoin('services as sv', 'sv.id', '=', 'a.service_id')
            ->leftJoin('branches as b', 'b.id', '=', 'a.branch_id')
            ->where('a.tenant_id', $tenant->id)
            ->when(Access::branchLimit(request()->user()), fn ($q, $id) => $q->where('a.branch_id', $id))
            ->where('a.status', \App\Support\AppointmentFlow::COMPLETED)
            ->where('a.price', '>', 0)
            ->whereNotExists(fn ($q) => $q->from('sale_items as i')->join('sales as s', 's.id', '=', 'i.sale_id')->whereColumn('i.appointment_id', 'a.id')->where('s.status', '!=', 'void'))
            ->orderByDesc('a.starts_at')
            ->limit(self::MAX_ROWS)
            ->get(['a.*', 'c.first_name', 'c.last_name', 'sv.name as service_name', 'b.name as branch_name'])
            ->map(fn ($a) => [
                'appointment_id'   => $a->id,
                'appointment_code' => $a->code,
                'at'               => Carbon::parse($a->starts_at)->toIso8601String(),
                'branch_id'        => $a->branch_id,
                'branch_name'      => $a->branch_name,
                'customer'         => $a->customer_id ? ['id' => $a->customer_id, 'name' => \App\Support\Person::name($a)] : null,
                'detail'           => $a->service_name,
                'total'            => round((float) $a->price, 2),
                'currency'         => $a->currency ?? Currency::DEFAULT,
            ])
            ->values()
            ->all();
    }

    private function detail(Tenant $tenant, object $sale, User $user): array
    {
        $iso = fn ($value) => $value ? Carbon::parse($value)->toIso8601String() : null;
        $customer = $sale->customer_id ? DB::table('customers')->where('id', $sale->customer_id)->first(['id', 'first_name', 'last_name']) : null;
        $company = DB::table('companies')->where('tenant_id', $tenant->id)->orderBy('created_at')->first();
        $refund = Refunds::availability($tenant, $sale);
        $notes = DB::table('invoices')->where('sale_id', $sale->id)->where('doc_type', Invoicing::CREDIT_NOTE)->orderBy('created_at')->get()->keyBy('id');

        $refunds = DB::table('sale_refunds as r')
            ->leftJoin('users as u', 'u.id', '=', 'r.created_by')
            ->where('r.sale_id', $sale->id)
            ->orderByDesc('r.created_at')
            ->get(['r.*', 'u.first_name', 'u.last_name']);

        return Sales::present($sale) + [
            'branch'           => ['id' => $sale->branch_id, 'name' => DB::table('branches')->where('id', $sale->branch_id)->value('name')],
            'customer'         => $customer ? ['id' => $customer->id, 'name' => \App\Support\Person::name($customer)] : null,
            'appointment'      => $sale->appointment_id ? ['id' => $sale->appointment_id, 'code' => DB::table('appointments')->where('id', $sale->appointment_id)->value('code')] : null,
            'appointments'     => DB::table('sale_items as i')->join('appointments as a', 'a.id', '=', 'i.appointment_id')->where('i.sale_id', $sale->id)->get(['a.id', 'a.code'])->map(fn ($a) => ['id' => $a->id, 'code' => $a->code])->values(),
            'can_edit'         => $user->allows('pos.edit') && !\App\Support\Cart::editBlocked($sale),
            'void_reason'      => $sale->void_reason,
            'issuer'           => [
                'name'    => $company->legal_name ?? $company->trade_name ?? $tenant->name,
                'tax_id'  => $company->tax_id ?? null,
                'address' => $company->address ?? null,
            ] + \App\Support\Documents::forReceipt($tenant),
            'refunds'          => $refunds->map(fn ($r) => [
                'id'           => $r->id,
                'amount'       => round((float) $r->amount, 2),
                'method_label' => (Sales::METHODS + Sales::OTHER_METHODS)[$r->method] ?? $r->method,
                'reason'       => $r->reason,
                'by'           => \App\Support\Person::name($r) ?: null,
                'at'           => $iso($r->created_at),
                'credit_note'  => $r->invoice_id && isset($notes[$r->invoice_id]) ? Invoicing::present($notes[$r->invoice_id]) : null,
            ])->values(),
            'can_manage'       => $user->allows('sales.delete'),
            'can_refund'       => $user->allows('sales.refund'),
            'can_approve'      => $user->allows('sales.approve'),
            'refund_approval_over' => Sales::rules($tenant)['refund_approval_over'],
            'refund_requests'  => Refunds::requestsOf($sale->id, $user),
            'refund_open'      => GatewayRefunds::present($sale, $user),
            'void_blocked'     => Refunds::voidBlocked($sale),
            'refund_available' => $refund['available'],
            'refund_blocked'   => $refund['blocked'],
            'refund_stock'     => collect(\App\Support\Inventory::returnable($tenant->id, $sale->id))->map(fn ($r) => ['product_id' => $r['product_id'], 'name' => $r['name'], 'left' => $r['left']])->values()->all(),
            'refund_to_loyalty' => min($refund['available'], \App\Support\Loyalty::paidWithLoyalty($tenant->id, $sale->id)['total']),
            'refund_methods'   => ($methods = Refunds::methodsFor($tenant, $sale))['options'],
            'refund_suggested' => $methods['suggested'],
            'cash_sessions'    => Cash::choices($tenant->id, $sale->branch_id),
            'penalty_notice'   => $this->penaltyNotice($tenant, $sale),
            'commissions'      => $this->saleCommissions($tenant, $sale, $user),
        ];
    }

    private function penaltyNotice(Tenant $tenant, object $sale): ?string
    {
        $item = DB::table('sale_items')->where('sale_id', $sale->id)->where('item_type', 'penalty')->first(['details', 'appointment_id']);

        if (!$item) {
            return null;
        }

        $details = $item->details ? (json_decode($item->details, true) ?: []) : [];
        $appointment = $item->appointment_id ? DB::table('appointments')->where('id', $item->appointment_id)->first(['code', 'starts_at', 'price']) : null;
        $percent = rtrim(rtrim(number_format((float) ($details['percent'] ?? 0), 2, '.', ''), '0'), '.');
        $currency = $sale->currency ?? Currency::of($tenant);
        $when = $appointment ? Carbon::parse($appointment->starts_at)->setTimezone($tenant->zone())->locale('es')->isoFormat('dddd D [de] MMMM [a las] HH:mm') : null;
        $code = $appointment ? "la cita {$appointment->code}" . ($when ? " del {$when}" : '') : 'la cita';

        $text = ($details['penalty'] ?? null) === \App\Support\Penalties::LATE_CANCEL
            ? 'Se cobra porque se canceló ' . $code . ' con menos de ' . \App\Support\Penalties::rules($tenant)['window_hours'] . ' horas de anticipación.'
            : 'Se cobra porque el cliente no asistió a ' . $code . ' y no avisó.';

        $text .= " Según las reglas de tu empresa, es el {$percent} % del precio" . ($appointment ? ' (' . Currency::format((float) $appointment->price, $currency) . ')' : '') . '.';

        if ((float) ($details['deposit_retained'] ?? 0) > 0) {
            $text .= ' Ya se descontó el adelanto de ' . Currency::format((float) $details['deposit_retained'], $currency) . ' que pagó.';
        }

        return $text . ' Si corresponde perdonarla, anula esta venta y escribe el motivo.';
    }

    private function saleCommissions(Tenant $tenant, object $sale, User $user): ?array
    {
        if (!\App\Support\Commissions::enabled($tenant) || !$user->allows('commissions.view')) {
            return null;
        }

        return \App\Support\Commissions::scoped($user)
            ->leftJoin('professionals as p', 'p.id', '=', 'e.professional_id')
            ->where('e.sale_id', $sale->id)
            ->orderBy('e.created_at')
            ->get(['e.id', 'e.description', 'e.base', 'e.percent', 'e.fixed', 'e.amount', 'e.status', 'e.source', 'e.currency', 'p.display_name'])
            ->map(fn ($e) => [
                'id'           => $e->id,
                'professional' => $e->display_name,
                'description'  => $e->description,
                'base'         => round((float) $e->base, 2),
                'percent'      => round((float) $e->percent, 2),
                'fixed'        => round((float) $e->fixed, 2),
                'amount'       => round((float) $e->amount, 2),
                'status_label' => \App\Support\Commissions::STATUSES[$e->status] ?? $e->status,
                'source_label' => \App\Support\Commissions::SOURCES[$e->source] ?? $e->source,
            ])
            ->values()
            ->all();
    }

    private function customerName(object $sale): ?string
    {
        $customer = $sale->customer_id ? DB::table('customers')->where('id', $sale->customer_id)->first(['first_name', 'last_name']) : null;

        return \App\Support\Person::name($customer) ?: null;
    }

    public function show(Request $request, string $sale)
    {
        $tenant = $this->tenant($request);

        return response()->json($this->detail($tenant, $this->find($tenant, $sale), $request->user()));
    }

    public function receiptPdf(Request $request, string $sale)
    {
        $tenant = $this->tenant($request);
        $row = $this->find($tenant, $sale);
        abort_if($row->status === 'void', 422, 'Esta venta está anulada: no tiene comprobante.');

        return response(\App\Support\SaleReceipts::pdf($tenant, $row), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . \App\Support\SaleReceipts::fileName($row) . '"',
        ]);
    }

    public function void(Request $request, string $sale)
    {
        $tenant = $this->tenant($request);
        $this->assertAdmin($request->user(), 'anular una venta');

        $validated = $request->validate(['reason' => 'required|string|max:255'], ['reason.required' => 'Escribe por qué se anula la venta.']);

        $row = DB::transaction(function () use ($tenant, $sale, $validated) {
            $row = DB::table('sales')->where('tenant_id', $tenant->id)->where('id', $sale)->lockForUpdate()->first();
            abort_unless($row, 404);
            Access::assertBranch(request()->user(), $row->branch_id, true);
            Refunds::void($row, trim($validated['reason']));

            return $row;
        });

        Audit::log($request, 'sale.voided', [
            'tenant' => $tenant->id, 'entity_type' => 'sale', 'entity_id' => $row->id, 'entity_label' => $row->code, 'branch_id' => $row->branch_id,
            'before' => ['status' => Sales::STATUS_LABELS[$row->status] ?? $row->status],
            'after'  => ['status' => Sales::STATUS_LABELS['void'], 'reason' => trim($validated['reason']), 'total' => round((float) $row->total, 2), 'customer' => $this->customerName($row)],
        ]);

        return response()->json($this->detail($tenant, $this->find($tenant, $sale), $request->user()));
    }

    public function refund(Request $request, string $sale)
    {
        $tenant = $this->tenant($request);
        $this->assertAdmin($request->user(), 'devolver dinero de una venta', 'sales.refund');

        $validated = $request->validate([
            'amount'          => 'required|numeric|min:0.01|max:9999999',
            'method'          => ['required', Rule::in([...array_keys(Sales::METHODS), 'gateway'])],
            'reason'          => 'required|string|max:255',
            'cash_session_id' => 'nullable|uuid',
            'restock'         => 'nullable|array|max:100',
            'restock.*.product_id' => 'required|uuid',
            'restock.*.quantity'   => 'required|numeric|min:0|max:999999',
        ], [
            'amount.required' => 'Escribe cuánto se devuelve.',
            'amount.numeric'  => 'Escribe el monto como un número.',
            'amount.min'      => 'El monto debe ser mayor que cero.',
            'method.required' => 'Elige por qué medio se devuelve el dinero.',
            'reason.required' => 'Escribe por qué se devuelve.',
        ]);

        $validated['reason'] = trim($validated['reason']);
        $row = $this->find($tenant, $sale);

        if (Refunds::hasPendingRequest($row->id)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['amount' => 'Esta venta ya tiene una devolución esperando aprobación: espera a que la aprueben o la rechacen.']);
        }

        if (Refunds::needsApproval($tenant, (float) $validated['amount'])) {
            $requestId = DB::transaction(fn () => Refunds::request($tenant, $sale, $validated, $request->user()));
            $fresh = DB::table('sales')->where('id', $row->id)->first();

            Audit::log($request, 'refund.requested', [
                'tenant' => $tenant->id, 'entity_type' => 'sale', 'entity_id' => $fresh->id, 'entity_label' => $fresh->code, 'branch_id' => $fresh->branch_id,
                'after'  => [
                    'amount'   => round((float) $validated['amount'], 2),
                    'method'   => (Sales::METHODS + Sales::OTHER_METHODS)[$validated['method']] ?? $validated['method'],
                    'reason'   => $validated['reason'],
                    'customer' => $this->customerName($fresh),
                ],
            ]);

            Refunds::notifyRequested($tenant, $requestId, $request->user());

            return response()->json($this->detail($tenant, $this->find($tenant, $sale), $request->user()) + ['requested' => true], 202);
        }

        return $this->finishSaleRefund($request, $tenant, $row, $validated);
    }

    private function finishSaleRefund(Request $request, Tenant $tenant, object $row, array $data, ?bool $gone = null)
    {
        $user = $request->user();
        $result = GatewayRefunds::run($tenant, $row, $data, $user, fn (array $values) => Refunds::refund($tenant, $row->id, $values, $user), null, $gone);
        $this->auditRefund($request, $tenant, $result['sale'], $data);

        return response()->json($this->detail($tenant, $this->find($tenant, $row->id), $user) + ['refund_notice' => $result['notice']]);
    }

    private function auditRefund(Request $request, Tenant $tenant, ?object $sale, array $data, array $extra = []): void
    {
        if (!$sale) {
            return;
        }

        Audit::log($request, 'sale.refunded', [
            'tenant' => $tenant->id, 'entity_type' => 'sale', 'entity_id' => $sale->id, 'entity_label' => $sale->code, 'branch_id' => $sale->branch_id,
            'after'  => [
                'amount'   => round((float) $sale->refund_amount, 2),
                'method'   => (Sales::METHODS + Sales::OTHER_METHODS)[$data['method']] ?? $data['method'],
                'reason'   => $data['reason'],
                'status'   => Sales::STATUS_LABELS[$sale->status] ?? $sale->status,
                'customer' => $this->customerName($sale),
            ] + $extra,
        ]);
    }

    public function finishRefund(Request $request, string $sale)
    {
        $tenant = $this->tenant($request);
        $this->assertAdmin($request->user(), 'devolver dinero de una venta', 'sales.refund');
        $gone = $request->validate(['gone' => 'nullable|boolean'])['gone'] ?? null;
        $gone = $gone === null ? null : (bool) $gone;
        $row = $this->find($tenant, $sale);
        [$data, $requestId] = GatewayRefunds::pendingData($row->id);

        if ($requestId) {
            $this->assertAdmin($request->user(), 'aprobar devoluciones', 'sales.approve');
        }

        if ($gone !== null) {
            abort_unless($request->user()->isTenantAdmin(), 403, 'Solo la administración puede decir si el dinero salió. Pídele que revise la cuenta de la pasarela.');
            Audit::log($request, 'refund.checked', [
                'tenant' => $tenant->id, 'entity_type' => 'sale', 'entity_id' => $row->id, 'entity_label' => $row->code, 'branch_id' => $row->branch_id,
                'after'  => ['refund_went_out' => $gone ? 'Sí' : 'No', 'amount' => round((float) $data['amount'], 2), 'customer' => $this->customerName($row)],
            ]);
        }

        return $requestId ? $this->finishRequestedRefund($request, $tenant, $requestId, $gone) : $this->finishSaleRefund($request, $tenant, $row, $data, $gone);
    }

    private function pendingRequest(Tenant $tenant, string $id): object
    {
        $row = DB::table('refund_requests')->where('tenant_id', $tenant->id)->where('id', $id)->lockForUpdate()->first();
        abort_unless($row, 404);
        Access::assertBranch(request()->user(), $row->branch_id, true);
        abort_if($row->status !== 'pending', 409, 'Esta devolución ya se revisó.');
        abort_if($row->requested_by === request()->user()->id, 403, 'Una devolución que pediste tú la aprueba otra persona.');

        return $row;
    }

    public function approveRefund(Request $request, string $refundRequest)
    {
        $tenant = $this->tenant($request);

        return $this->finishRequestedRefund($request, $tenant, $refundRequest);
    }

    private function finishRequestedRefund(Request $request, Tenant $tenant, string $refundRequest, ?bool $gone = null)
    {
        $user = $request->user();
        $row = $this->pendingRequest($tenant, $refundRequest);
        $data = [
            'amount' => (float) $row->amount, 'method' => $row->method, 'reason' => $row->reason, 'cash_session_id' => $row->cash_session_id,
            'restock' => isset($row->restock) && $row->restock ? json_decode($row->restock, true) : null,
        ];

        $result = GatewayRefunds::run($tenant, $this->find($tenant, $row->sale_id), $data, $user, function (array $values) use ($tenant, $row, $user) {
            $row = $this->pendingRequest($tenant, $row->id);
            $fresh = Refunds::refund($tenant, $row->sale_id, $values, $user);
            $partial = $fresh->refund_amount + 0.001 < (float) $row->amount;

            DB::table('refund_requests')->where('id', $row->id)->update([
                'status' => 'approved', 'reviewed_by' => $user->id, 'reviewed_at' => now(), 'sale_refund_id' => $fresh->refund_id, 'updated_at' => now(),
            ] + ($partial ? ['review_notes' => 'La pasarela solo devolvió ' . Currency::format($fresh->refund_amount, $row->currency) . '.'] : []));

            return $fresh;
        }, $row->id, $gone);

        if ($result['sale']) {
            $this->auditRefund($request, $tenant, $result['sale'], $data, [
                'requested_by' => \App\Support\Person::name(DB::table('users')->where('id', $row->requested_by)->first(['first_name', 'last_name'])) ?: null,
            ]);
            $row->amount = $result['sale']->refund_amount;
            Refunds::notifyReviewed($tenant, $row, true, $user, null);
        }

        return response()->json($this->detail($tenant, $this->find($tenant, $row->sale_id), $user) + ['refund_notice' => $result['notice']]);
    }

    public function rejectRefund(Request $request, string $refundRequest)
    {
        $tenant = $this->tenant($request);
        $user = $request->user();
        $validated = $request->validate(['notes' => 'required|string|max:255'], ['notes.required' => 'Escribe por qué no se aprueba la devolución.']);
        $notes = trim($validated['notes']);

        $row = DB::transaction(function () use ($tenant, $refundRequest, $user, $notes) {
            $row = $this->pendingRequest($tenant, $refundRequest);
            abort_if(GatewayRefunds::open($row->sale_id)->isNotEmpty(), 409, 'Esta devolución ya se pidió a la pasarela: termínala o confirma que el dinero no salió antes de rechazarla.');
            DB::table('refund_requests')->where('id', $row->id)->update([
                'status' => 'rejected', 'reviewed_by' => $user->id, 'reviewed_at' => now(), 'review_notes' => $notes, 'updated_at' => now(),
            ]);

            return $row;
        });

        $sale = $this->find($tenant, $row->sale_id);

        Audit::log($request, 'refund.rejected', [
            'tenant' => $tenant->id, 'entity_type' => 'sale', 'entity_id' => $sale->id, 'entity_label' => $sale->code, 'branch_id' => $sale->branch_id,
            'after'  => ['amount' => round((float) $row->amount, 2), 'reason' => $row->reason, 'notes' => $notes, 'customer' => $this->customerName($sale)],
        ]);

        Refunds::notifyReviewed($tenant, $row, false, $user, $notes);

        return response()->json($this->detail($tenant, $sale, $user));
    }

    private function paymentsBase(Request $request, Tenant $tenant)
    {
        return DB::table('payments as p')
            ->where('p.tenant_id', $tenant->id)
            ->when(Access::branchLimit($request->user()), fn ($q, $id) => $q->where('p.branch_id', $id))
            ->when(Access::ownProfessionalId($request->user()) !== null, fn ($q) => $q->whereExists(fn ($e) => $e->from('sales as s')->whereColumn('s.id', 'p.sale_id')->tap(fn ($w) => self::onlyOwn($w, $request->user()))));
    }

    private function presentPayment(object $p, array $labels): array
    {
        return [
            'id'           => $p->id,
            'at'           => Carbon::parse($p->created_at)->toIso8601String(),
            'method'       => $p->method,
            'method_label' => $labels[$p->method] ?? $p->method,
            'kind'         => (float) $p->amount < 0 ? 'refund' : 'payment',
            'status'       => $p->status,
            'amount'       => round((float) $p->amount, 2),
            'currency'     => $p->currency ?? Currency::DEFAULT,
            'reference'    => (float) $p->amount < 0 ? null : $p->external_reference,
            'sale_id'      => $p->sale_id,
            'sale_code'    => $p->sale_code,
            'customer'     => $p->customer_id ? ['id' => $p->customer_id, 'name' => \App\Support\Person::name($p)] : null,
            'branch_id'    => $p->branch_id,
            'branch_name'  => $p->branch_name,
            'register'     => $p->register_name,
            'by'           => trim("{$p->user_first} {$p->user_last}") ?: null,
        ];
    }

    private function paymentsPage(Request $request, Tenant $tenant, array $labels): array
    {
        $filters = $request->validate([
            'view'      => 'nullable|in:all,payment,refund',
            'method'    => 'nullable|string|max:40',
            'branch_id' => 'nullable|uuid',
            'search'    => 'nullable|string|max:200',
        ]);
        $zone = $tenant->zone();
        $own = Currency::of($tenant);
        $kind = fn ($q, string $view) => match ($view) {
            'payment' => $q->where('p.amount', '>=', 0),
            'refund'  => $q->where('p.amount', '<', 0),
            default   => $q,
        };

        $query = $this->paymentsBase($request, $tenant)
            ->leftJoin('sales as s', 's.id', '=', 'p.sale_id')
            ->leftJoin('customers as c', 'c.id', '=', 'p.customer_id')
            ->leftJoin('branches as b', 'b.id', '=', 'p.branch_id')
            ->leftJoin('users as u', 'u.id', '=', 'p.created_by')
            ->leftJoin('cash_sessions as cs', 'cs.id', '=', 'p.cash_session_id')
            ->leftJoin('cash_registers as r', 'r.id', '=', 'cs.cash_register_id')
            ->tap(fn ($q) => $kind($q, $filters['view'] ?? 'all'))
            ->when($filters['method'] ?? null, fn ($q, $m) => $q->where('p.method', $m))
            ->when($filters['branch_id'] ?? null, fn ($q, $id) => $q->where('p.branch_id', $id))
            ->tap(fn ($q) => \App\Support\ListPage::dates($q, $request, 'at', 'p.created_at', $zone))
            ->tap(fn ($q) => \App\Support\ListPage::search($q, $request, ['s.code', "c.first_name || ' ' || c.last_name", 'p.external_reference', "u.first_name || ' ' || u.last_name"]));
        \App\Support\ListPage::sort($query, $request, ['at' => 'p.created_at', 'amount' => 'p.amount', 'method' => 'p.method', 'customer' => "c.first_name || ' ' || c.last_name"], 'p.created_at');
        $query->select(['p.*', 's.code as sale_code', 'c.first_name', 'c.last_name', 'b.name as branch_name', 'u.first_name as user_first', 'u.last_name as user_last', 'r.name as register_name']);

        $page = \App\Support\ListPage::run($query, $request, fn ($rows) => $rows->map(fn ($p) => $this->presentPayment($p, $labels))->all());

        $today = $this->paymentsBase($request, $tenant)
            ->where('p.created_at', '>=', now($zone)->startOfDay()->utc())
            ->where(fn ($q) => $q->whereNull('p.currency')->orWhere('p.currency', $own))
            ->groupBy('p.method')
            ->selectRaw('p.method, coalesce(sum(case when p.amount >= 0 then p.amount else 0 end), 0) as paid, coalesce(sum(case when p.amount < 0 then p.amount else 0 end), 0) as refunded, sum(case when p.amount >= 0 then 1 else 0 end) as n')
            ->get();

        return $page + [
            'counts'       => [
                'all'     => $this->paymentsBase($request, $tenant)->count(),
                'payment' => $this->paymentsBase($request, $tenant)->where('p.amount', '>=', 0)->count(),
                'refund'  => $this->paymentsBase($request, $tenant)->where('p.amount', '<', 0)->count(),
            ],
            'today'        => [
                'paid'      => round((float) $today->sum('paid'), 2),
                'refunded'  => round(abs((float) $today->sum('refunded')), 2),
                'by_method' => $today->filter(fn ($m) => (int) $m->n > 0)->map(fn ($m) => ['method' => $m->method, 'label' => $labels[$m->method] ?? $m->method, 'total' => round((float) $m->paid, 2), 'count' => (int) $m->n])->sortByDesc('total')->values(),
            ],
            'used_methods' => $this->paymentsBase($request, $tenant)->distinct()->pluck('p.method')->values(),
            'branches'     => $this->paymentsBase($request, $tenant)->join('branches as ob', 'ob.id', '=', 'p.branch_id')->distinct()->orderBy('ob.name')->get(['ob.id', 'ob.name'])->map(fn ($b) => ['value' => $b->id, 'label' => $b->name])->values(),
        ];
    }

    public function payments(Request $request)
    {
        $tenant = $this->tenant($request);
        $labels = Sales::METHODS + Sales::OTHER_METHODS;

        if (\App\Support\ListPage::wanted($request)) {
            return response()->json($this->paymentsPage($request, $tenant, $labels) + [
                'methods' => collect($labels)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values(),
            ]);
        }

        $payments = DB::table('payments as p')
            ->leftJoin('sales as s', 's.id', '=', 'p.sale_id')
            ->leftJoin('customers as c', 'c.id', '=', 'p.customer_id')
            ->leftJoin('branches as b', 'b.id', '=', 'p.branch_id')
            ->leftJoin('users as u', 'u.id', '=', 'p.created_by')
            ->when(Access::branchLimit($request->user()), fn ($q, $id) => $q->where('p.branch_id', $id))
            ->leftJoin('cash_sessions as cs', 'cs.id', '=', 'p.cash_session_id')
            ->leftJoin('cash_registers as r', 'r.id', '=', 'cs.cash_register_id')
            ->where('p.tenant_id', $tenant->id)
            ->when(Access::ownProfessionalId($request->user()) !== null, fn ($q) => $q->whereExists(fn ($e) => $e->from('sales as s')->whereColumn('s.id', 'p.sale_id')->tap(fn ($w) => self::onlyOwn($w, $request->user()))))
            ->orderByDesc('p.created_at')
            ->limit(self::MAX_ROWS)
            ->get(['p.*', 's.code as sale_code', 'c.first_name', 'c.last_name', 'b.name as branch_name', 'u.first_name as user_first', 'u.last_name as user_last', 'r.name as register_name']);

        return response()->json([
            'methods'  => collect($labels)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values(),
            'payments' => $payments->map(fn ($p) => [
                'id'           => $p->id,
                'at'           => Carbon::parse($p->created_at)->toIso8601String(),
                'method'       => $p->method,
                'method_label' => $labels[$p->method] ?? $p->method,
                'kind'         => (float) $p->amount < 0 ? 'refund' : 'payment',
                'status'       => $p->status,
                'amount'       => round((float) $p->amount, 2),
                'currency'     => $p->currency ?? Currency::DEFAULT,
                'reference'    => (float) $p->amount < 0 ? null : $p->external_reference,
                'sale_id'      => $p->sale_id,
                'sale_code'    => $p->sale_code,
                'customer'     => $p->customer_id ? ['id' => $p->customer_id, 'name' => \App\Support\Person::name($p)] : null,
                'branch_id'    => $p->branch_id,
                'branch_name'  => $p->branch_name,
                'register'     => $p->register_name,
                'by'           => trim("{$p->user_first} {$p->user_last}") ?: null,
            ])->values(),
        ]);
    }
}
