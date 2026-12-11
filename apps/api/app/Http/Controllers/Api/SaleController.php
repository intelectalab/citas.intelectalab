<?php

namespace App\Http\Controllers\Api;

use App\Models\Appointment;
use App\Models\Tenant;
use App\Support\AppointmentFlow;
use App\Support\Cash;
use App\Support\Coupons;
use App\Support\Invoicing;
use App\Support\Sales;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use App\Support\Currency;

class SaleController extends AppointmentController
{
    protected function assertReady(): void
    {
        abort_unless(Sales::ready(), 503, Sales::NOT_READY);
    }

    private function blocked(Tenant $tenant, Appointment $appointment): ?string
    {
        if (\App\Support\Packages::ready() && $appointment->customer_package_id) {
            $package = DB::table('customer_packages')->where('id', $appointment->customer_package_id)->first(['code', 'name']);

            return str_starts_with((string) $package?->name, 'Plan de tratamiento')
                ? "Esta cita es parte del {$package->name}: se paga con el presupuesto, no aparte."
                : "Esta cita se paga con el paquete {$package?->code}: no se cobra aparte.";
        }

        if (in_array($appointment->status, AppointmentFlow::RELEASED, true)) {
            return 'Una cita ' . mb_strtolower(AppointmentFlow::name($tenant, $appointment->status)) . ' no se cobra.';
        }

        if ((float) $appointment->price <= 0) {
            return 'Esta cita no tiene un monto por cobrar: su servicio se agendó con precio cero.';
        }

        $currency = Currency::of($tenant);

        if (Currency::ready() && ($appointment->currency ?? $currency) !== $currency) {
            $from = Currency::present($appointment->currency);
            $to = Currency::present($currency);

            return "El precio de esta cita está en {$from['symbol']} y tu empresa ahora cobra en {$to['symbol']}. Pásala a {$to['symbol']} en Configuración → Moneda → \"Cambiar registros anteriores\" para poder cobrarla.";
        }

        return null;
    }

    private function payload(Tenant $tenant, Appointment $appointment, ?string $couponCode = null): array
    {
        $sale = Sales::ofAppointment($tenant->id, $appointment->id);
        $applied = !$sale && $couponCode ? Coupons::check($tenant->id, $couponCode, (float) $appointment->price, Currency::of($tenant), Sales::couponContext($appointment)) : null;

        return $this->chargeContext($tenant, $sale, $appointment->branch_id, $appointment->customer, $appointment->service?->name, (float) $appointment->price, $applied, $sale ? null : $this->blocked($tenant, $appointment), [['amount' => (float) $appointment->price] + \App\Support\Taxes::forLine($tenant->id, 'service', $appointment->service_id, (float) Sales::rules($tenant)['tax_rate'])])
            + ['package' => $this->packageContext($tenant, $appointment, $sale), 'membership' => $sale ? null : $this->membershipContext($tenant, $appointment), 'deposit_link' => \App\Support\PaymentLinks::staffDeposit($tenant, $appointment, $sale)];
    }

    private function membershipContext(Tenant $tenant, Appointment $appointment): ?array
    {
        $current = \App\Support\Memberships::current($tenant, $appointment->customer_id);

        if (!$current || $appointment->customer_package_id) {
            return null;
        }

        $summary = \App\Support\Memberships::summary($tenant, $current);
        $left = collect($summary['included'])->firstWhere('service_id', $appointment->service_id)['left'] ?? 0;

        if ($left <= 0 && $summary['discount_percent'] <= 0) {
            return null;
        }

        return [
            'code'     => $summary['code'],
            'name'     => $summary['name'],
            'included' => $left > 0,
            'percent'  => $summary['discount_percent'],
            'pos_url'  => '/pos?cita=' . $appointment->id,
        ];
    }

    private function packageContext(Tenant $tenant, Appointment $appointment, ?object $sale): ?array
    {
        if (!\App\Support\Packages::linkable($tenant)) {
            return null;
        }

        $current = $appointment->customer_package_id ? DB::table('customer_packages')->where('id', $appointment->customer_package_id)->first() : null;
        $usage = DB::table('package_usages')->where('appointment_id', $appointment->id)->first();
        $free = !$sale || ((float) $sale->paid <= 0 && $sale->status === 'pending');

        return [
            'current'  => $current ? \App\Support\Packages::summary($current) + [
                'consumed'     => (bool) $usage,
                'usage_label'  => $usage ? (\App\Support\Packages::USAGE_KINDS[$usage->kind] ?? $usage->kind) : null,
                'late_policy'  => \App\Support\Packages::conditions($current)['late_policy'],
            ] : null,
            'usable'   => !$current && $free && !in_array($appointment->status, AppointmentFlow::RELEASED, true)
                ? \App\Support\Packages::usable($tenant->id, $appointment->customer_id, $appointment->service_id, $appointment->starts_at)
                : [],
            'can_use'  => request()->user()?->allows('sales.create') ?? false,
        ];
    }

    public function usePackage(Request $request, string $appointment)
    {
        abort_unless(\App\Support\Packages::ready(), 503, \App\Support\Packages::NOT_READY);
        $appointment = $this->find($request, $appointment);
        $tenant = $this->tenant($request);
        $validated = $request->validate(['customer_package_id' => 'required|uuid'], ['customer_package_id.required' => 'Elige el paquete.']);

        DB::transaction(function () use ($tenant, $appointment, $validated, $request) {
            $locked = Appointment::where('id', $appointment->id)->lockForUpdate()->first();
            \App\Support\Packages::link($tenant, $locked->load('service'), $validated['customer_package_id'], $request->user());
        });

        return response()->json($this->payload($tenant, $appointment->fresh(self::RELATIONS)));
    }

    public function releasePackage(Request $request, string $appointment)
    {
        abort_unless(\App\Support\Packages::ready(), 503, \App\Support\Packages::NOT_READY);
        $appointment = $this->find($request, $appointment);
        $tenant = $this->tenant($request);

        DB::transaction(function () use ($tenant, $appointment, $request) {
            $locked = Appointment::where('id', $appointment->id)->lockForUpdate()->first();
            \App\Support\Packages::unlink($tenant, $locked, $request->user());
        });

        return response()->json($this->payload($tenant, $appointment->fresh(self::RELATIONS)));
    }

    protected function chargeContext(Tenant $tenant, ?object $sale, string $branchId, ?object $customer, ?string $item, float $gross, ?array $applied, ?string $blocked, array $taxLines = []): array
    {
        $rules = Sales::rules($tenant);
        $company = DB::table('companies')->where('tenant_id', $tenant->id)->orderBy('created_at')->first();
        $currency = $sale->currency ?? Currency::of($tenant);
        $preview = Sales::totals($rules, $gross, $applied['discount'] ?? 0, 0, $taxLines) + ['tax_rate' => $rules['tax_rate'], 'prices_include_tax' => $rules['prices_include_tax'], 'currency' => $currency];
        $due = $sale ? (float) $sale->balance : (float) $preview['total'];

        return [
            'sale'             => $sale ? Sales::present($sale) : null,
            'preview'          => $preview,
            'coupon'           => $applied ? Coupons::summary($applied['coupon'], $applied['discount'], $currency) : null,
            'blocked'          => $blocked,
            'item'             => $item,
            'methods'          => collect(Sales::METHODS)->map(fn ($label, $key) => ['value' => $key, 'label' => $label, 'needs_reference' => in_array($key, Sales::NEEDS_REFERENCE, true)])->values(),
            'partial_payments' => $rules['partial_payments'] || ($sale && \App\Support\Quotes::isQuoteSale($sale)),
            'loyalty'          => \App\Support\Loyalty::chargeContext($tenant, $customer, $due),
            'credit'           => ['balance' => \App\Support\CustomerCredit::balance($tenant->id, $customer->id ?? null)],
            'cash'             => [
                'required' => $rules['require_open_cash'],
                'sessions' => Cash::openSessions($tenant->id, $branchId)->map(fn ($s) => ['id' => $s->id, 'register_name' => $s->register_name])->values(),
            ],
            'doc_types'        => collect(Invoicing::types($tenant))->map(fn ($type) => ['value' => $type, 'label' => Invoicing::LABELS[$type]])->values(),
            'default_doc_type' => Invoicing::defaultType($tenant),
            'auto_issue'       => Invoicing::autoIssues($tenant),
            'customer'         => $customer ? [
                'name'            => \App\Support\Person::name($customer),
                'document_number' => $customer->document_number,
            ] : null,
            'issuer'           => [
                'name'    => $company->legal_name ?? $company->trade_name ?? $tenant->name,
                'tax_id'  => $company->tax_id ?? null,
                'address' => $company->address ?? null,
            ],
            'links'            => [
                'ready'      => \App\Support\PaymentLinks::available($tenant),
                'hours'      => (int) AppointmentFlow::rule($tenant, 'payments.link_hours'),
                'simulated'  => \App\Support\PaymentLinks::ready() && (bool) \App\Support\PaymentLinks::provider($tenant)?->simulated(),
                'current'    => $sale && \App\Support\PaymentLinks::ready() ? \App\Support\PaymentLinks::present(\App\Support\PaymentLinks::latestForSale($sale->id)) : null,
            ],
            'qr'               => PaymentController::qrCodes($tenant->id, $branchId),
        ];
    }

    public function link(Request $request, string $appointment)
    {
        $this->assertReady();
        abort_unless(\App\Support\PaymentLinks::ready(), 503, \App\Support\PaymentLinks::NOT_READY);
        $appointment = $this->find($request, $appointment);
        $tenant = $this->tenant($request);
        $user = $request->user();
        $input = $request->validate(['coupon_code' => 'nullable|string|max:40', 'deposit' => 'nullable|boolean']);
        $coupon = $input['coupon_code'] ?? null;
        $wantsDeposit = (bool) ($input['deposit'] ?? false);

        DB::transaction(function () use ($tenant, $appointment, $user, $coupon, $wantsDeposit) {
            Appointment::where('id', $appointment->id)->lockForUpdate()->first();
            $sale = Sales::ofAppointment($tenant->id, $appointment->id);

            if (!$sale) {
                abort_if($reason = $this->blocked($tenant, $appointment), 422, $reason ?? '');
                $sale = Sales::createForAppointment($tenant, $appointment, $user, $coupon);
            }

            $locked = DB::table('sales')->where('id', $sale->id)->lockForUpdate()->first();
            $deposit = $wantsDeposit ? \App\Support\PaymentLinks::staffDeposit($tenant, $appointment, $locked) : null;

            if ($wantsDeposit && $deposit === null) {
                throw \Illuminate\Validation\ValidationException::withMessages(['link' => 'Esta cita no lleva adelanto: crea el link por el total.']);
            }

            \App\Support\PaymentLinks::forSale($tenant, $locked, $user, $deposit);
        });

        return response()->json($this->payload($tenant, $appointment), 201);
    }

    public function forAppointment(Request $request, string $appointment)
    {
        $this->assertReady();
        $appointment = $this->find($request, $appointment);

        $coupon = $request->validate(['coupon' => 'nullable|string|max:40'])['coupon'] ?? null;

        return response()->json($this->payload($this->tenant($request), $appointment, $coupon));
    }

    public function charge(Request $request, string $appointment)
    {
        $this->assertReady();
        $appointment = $this->find($request, $appointment);
        $tenant = $this->tenant($request);
        $user = $request->user();

        $validated = $request->validate([
            'method'          => ['required', Rule::in([...array_keys(Sales::METHODS), ...Sales::LOYALTY_METHODS])],
            'amount'          => 'required|numeric|min:0.01|max:9999999',
            'received'        => 'nullable|numeric|min:0|max:9999999',
            'reference'       => 'nullable|string|max:190',
            'cash_session_id' => 'nullable|uuid',
            'idempotency_key' => 'nullable|string|max:190',
            'coupon_code'     => 'nullable|string|max:40',
            'doc_type'        => 'nullable|string|max:20',
            'ruc'             => 'nullable|string|max:11',
            'business_name'   => 'nullable|string|max:255',
            'address'         => 'nullable|string|max:255',
        ], [
            'method.required' => 'Elige el medio de pago.',
            'method.in'       => 'Ese medio de pago no está disponible.',
            'amount.required' => 'Escribe el monto a cobrar.',
            'amount.numeric'  => 'Escribe el monto como un número.',
            'amount.min'      => 'El monto debe ser mayor que cero.',
            'received.numeric' => 'Escribe lo recibido como un número.',
        ]);

        $doc = Invoicing::autoIssues($tenant) ? Invoicing::validated($tenant, $validated) + ['strict' => true] : [];

        $result = DB::transaction(function () use ($tenant, $appointment, $validated, $doc, $user) {
            Appointment::where('id', $appointment->id)->lockForUpdate()->first();
            $sale = Sales::ofAppointment($tenant->id, $appointment->id);

            if (!$sale) {
                abort_if($reason = $this->blocked($tenant, $appointment), 422, $reason ?? '');
                $sale = Sales::createForAppointment($tenant, $appointment, $user, $validated['coupon_code'] ?? null);
            }

            return Sales::pay($tenant, $sale->id, $validated, $doc, $user);
        });

        return response()->json($this->payload($tenant, $appointment) + ['change' => $result['change'], 'duplicate' => $result['duplicate']]);
    }

    public function issueInvoice(Request $request, string $appointment)
    {
        $this->assertReady();
        $appointment = $this->find($request, $appointment);
        $tenant = $this->tenant($request);

        $sale = Sales::ofAppointment($tenant->id, $appointment->id);
        abort_unless($sale, 404);
        abort_unless($sale->status === 'paid', 422, 'El comprobante se emite cuando la venta está pagada.');

        $doc = Invoicing::validated($tenant, $request->only(['doc_type', 'ruc', 'business_name', 'address'])) + ['strict' => true];
        DB::transaction(fn () => Invoicing::issue($tenant, $sale, $doc, $request->user()));

        return response()->json($this->payload($tenant, $appointment));
    }
}
