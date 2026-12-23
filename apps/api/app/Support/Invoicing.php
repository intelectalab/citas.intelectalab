<?php

namespace App\Support;

use App\Enums\InvoiceType;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Billing\InvoiceProvider;
use App\Support\Billing\NubefactInvoiceProvider;
use App\Support\Billing\SimulatedInvoiceProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class Invoicing
{
    public const TICKET = InvoiceType::Ticket->value;
    public const BOLETA = InvoiceType::Boleta->value;

    public const BOLETA_DOCUMENT_FROM = 700;
    public const FACTURA = InvoiceType::Factura->value;
    public const CREDIT_NOTE = InvoiceType::NotaCredito->value;

    public const LABELS = [
        self::TICKET  => 'Comprobante interno',
        self::BOLETA  => 'Boleta',
        self::FACTURA => 'Factura',
        self::CREDIT_NOTE => 'Nota de crédito',
    ];

    public const DEFAULT_SERIES = [self::BOLETA => 'B001', self::FACTURA => 'F001', 'nota_boleta' => 'BC01', 'nota_factura' => 'FC01'];

    public const SERIES_PATTERNS = [self::BOLETA => '/^B[A-Z0-9]{3}$/', self::FACTURA => '/^F[A-Z0-9]{3}$/', 'nota_boleta' => '/^B[A-Z0-9]{3}$/', 'nota_factura' => '/^F[A-Z0-9]{3}$/'];

    public const PROVIDERS = [
        'simulated' => ['label' => 'Simulación', 'class' => null],
        'nubefact'  => ['label' => 'Nubefact', 'class' => NubefactInvoiceProvider::class],
    ];

    public const VOID_DAYS = 7;

    public const MAX_ATTEMPTS = 12;

    private const TICKET_SERIE = 'T001';

    private const TICKET_CREDIT_SERIE = 'TC01';

    public static function types(Tenant $tenant): array
    {
        return $tenant->hasModule('invoicing') ? [self::BOLETA, self::FACTURA] : [self::TICKET];
    }

    public static function defaultType(Tenant $tenant): string
    {
        $types = self::types($tenant);
        $preferred = (string) AppointmentFlow::rule($tenant, 'invoice.default_type');

        return in_array($preferred, $types, true) ? $preferred : $types[0];
    }

    public static function integration(string $tenantId): ?object
    {
        return DB::table('tenant_integrations')->where('tenant_id', $tenantId)->where('kind', 'invoicing')->first();
    }

    public static function settingsOf(?object $integration): array
    {
        if (!$integration || !$integration->settings) {
            return [];
        }

        return is_string($integration->settings) ? (json_decode($integration->settings, true) ?: []) : (array) $integration->settings;
    }

    public static function companySeries(string $tenantId): array
    {
        $saved = self::settingsOf(self::integration($tenantId))['series'] ?? [];

        return collect(self::DEFAULT_SERIES)->map(fn ($default, $key) => !empty($saved[$key]) ? $saved[$key] : $default)->all();
    }

    public static function branchSeries(?string $branchId): array
    {
        if (!$branchId) {
            return [];
        }

        $raw = DB::table('branches')->where('id', $branchId)->value('invoice_series');
        $saved = is_string($raw) ? (json_decode($raw, true) ?: []) : (array) $raw;

        return array_filter(array_intersect_key($saved, self::DEFAULT_SERIES));
    }

    public static function seriesFor(string $tenantId, ?string $branchId, string $key): string
    {
        return self::branchSeries($branchId)[$key] ?? self::companySeries($tenantId)[$key];
    }

    public static function provider(Tenant $tenant): InvoiceProvider
    {
        $integration = DB::table('tenant_integrations')
            ->where('tenant_id', $tenant->id)
            ->where('kind', 'invoicing')
            ->where('status', 'active')
            ->first();

        $class = $integration && $integration->mode !== 'simulated' ? (self::PROVIDERS[$integration->provider]['class'] ?? null) : null;

        return $class ? new $class($integration) : new SimulatedInvoiceProvider();
    }

    public static function validated(Tenant $tenant, array $input): array
    {
        $type = $input['doc_type'] ?? self::defaultType($tenant);

        if (!in_array($type, self::types($tenant), true)) {
            throw ValidationException::withMessages(['doc_type' => 'Tu empresa no emite ese tipo de comprobante.']);
        }

        $ruc = trim((string) ($input['ruc'] ?? ''));
        $name = trim((string) ($input['business_name'] ?? ''));

        if ($type === self::FACTURA) {
            if (!preg_match('/^(10|15|17|20)\d{9}$/', $ruc)) {
                throw ValidationException::withMessages(['ruc' => 'La factura necesita un RUC válido de 11 dígitos.']);
            }
            if ($name === '') {
                throw ValidationException::withMessages(['business_name' => 'Escribe la razón social para la factura.']);
            }

            RucLookup::assertUsable($ruc);
        }

        return [
            'doc_type'      => $type,
            'ruc'           => $type === self::FACTURA ? $ruc : null,
            'business_name' => $type === self::FACTURA ? $name : null,
            'address'       => $type === self::FACTURA ? (trim((string) ($input['address'] ?? '')) ?: null) : null,
        ];
    }

    private static function nextNumber(string $tenantId, string $type, string $serie): int
    {
        DB::table('invoice_series')->insertOrIgnore([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'doc_type' => $type, 'serie' => $serie, 'next_number' => 1, 'created_at' => now(),
        ]);

        return (int) DB::selectOne(
            'UPDATE invoice_series SET next_number = next_number + 1 WHERE tenant_id = ? AND doc_type = ? AND serie = ? RETURNING next_number - 1 AS number',
            [$tenantId, $type, $serie],
        )->number;
    }

    public static function numberingType(string $key): string
    {
        return str_starts_with($key, 'nota_') ? self::CREDIT_NOTE : $key;
    }

    public static function lastNumber(string $tenantId, string $type, string $serie): int
    {
        return (int) DB::table('invoices')->where('tenant_id', $tenantId)->where('doc_type', $type)->where('serie', $serie)->max('number');
    }

    public static function numbering(string $tenantId, string $key, string $serie): array
    {
        $type = self::numberingType($key);
        $next = (int) (DB::table('invoice_series')->where('tenant_id', $tenantId)->where('doc_type', $type)->where('serie', $serie)->value('next_number') ?? 1);
        $last = self::lastNumber($tenantId, $type, $serie);

        return ['key' => $key, 'serie' => $serie, 'next_number' => max($next, $last + 1), 'last_number' => $last ?: null];
    }

    public static function startNumber(string $tenantId, string $key, string $serie, int $next): ?array
    {
        $type = self::numberingType($key);
        DB::table('invoice_series')->insertOrIgnore([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'doc_type' => $type, 'serie' => $serie, 'next_number' => 1, 'created_at' => now(),
        ]);
        $row = DB::table('invoice_series')->where('tenant_id', $tenantId)->where('doc_type', $type)->where('serie', $serie)->lockForUpdate()->first();
        $last = self::lastNumber($tenantId, $type, $serie);
        $minimum = $last + 1;

        if ($next < $minimum) {
            throw ValidationException::withMessages(['next_number' => "La serie {$serie} ya emitió el número {$last}. El próximo tiene que ser {$minimum} o más."]);
        }

        if ($next === (int) $row->next_number) {
            return null;
        }

        DB::table('invoice_series')->where('id', $row->id)->update(['next_number' => $next]);

        return ['before' => (int) $row->next_number, 'after' => $next];
    }

    private static function internal(): array
    {
        return ['provider' => 'internal', 'simulated' => false, 'sunat_status' => 'not_applicable', 'sunat_message' => null, 'external_id' => null];
    }

    private static function waiting(InvoiceProvider $provider): array
    {
        return [
            'provider'      => $provider->key(),
            'simulated'     => !$provider->real(),
            'sunat_status'  => 'pending',
            'sunat_message' => 'Pendiente de envío.',
            'external_id'   => null,
        ];
    }

    public static function boletaDocumentFrom(Tenant $tenant): float
    {
        return max(0, (float) (AppointmentFlow::rule($tenant, 'invoice.boleta_dni_from') ?? self::BOLETA_DOCUMENT_FROM));
    }

    public static function assertBoletaDocument(Tenant $tenant, object $sale, array $doc): void
    {
        if (($doc['doc_type'] ?? null) !== self::BOLETA) {
            return;
        }

        $from = self::boletaDocumentFrom($tenant);
        $billed = round((float) $sale->total - (float) ($sale->tip ?? 0), 2);

        if ($from <= 0 || $billed + 0.001 < $from) {
            return;
        }

        $document = $sale->customer_id ? trim((string) DB::table('customers')->where('id', $sale->customer_id)->value('document_number')) : '';

        if ($document === '') {
            throw ValidationException::withMessages([
                'doc_type' => 'Una boleta desde ' . Currency::format($from, $sale->currency ?? Currency::of($tenant)) . ' necesita el DNI del cliente. ' . ($sale->customer_id ? 'Agrega su documento en la ficha del cliente y vuelve a intentar.' : 'Elige al cliente en la venta y agrega su documento.'),
            ]);
        }
    }

    public static function autoIssues(Tenant $tenant): bool
    {
        return (bool) AppointmentFlow::rule($tenant, 'invoice.auto_issue');
    }

    public static function issueOnPayment(Tenant $tenant, object $sale, array $doc, ?User $user): ?object
    {
        return self::autoIssues($tenant) && !self::nothingBilled($sale) ? self::issue($tenant, $sale, $doc, $user) : null;
    }

    public static function nothingBilled(object $sale): bool
    {
        return round((float) $sale->total - (float) ($sale->tip ?? 0), 2) <= 0;
    }

    public static function issue(Tenant $tenant, object $sale, array $doc, ?User $user): object
    {
        $existing = self::ofSale($sale->id);

        if ($existing) {
            return $existing;
        }

        if (self::nothingBilled($sale)) {
            throw ValidationException::withMessages(['doc_type' => 'Esta venta no cobró nada por lo vendido: queda como venta sin cobro y no lleva boleta ni factura electrónica.']);
        }

        if (!empty($doc['strict'])) {
            self::assertBoletaDocument($tenant, $sale, $doc);
        }

        $type = $doc['doc_type'];
        $serie = $type === self::TICKET ? self::TICKET_SERIE : self::seriesFor($tenant->id, $sale->branch_id, $type);
        $customer = $sale->customer_id ? DB::table('customers')->where('id', $sale->customer_id)->first() : null;
        $customerDocType = $customer && $customer->type_document_id
            ? DB::table('type_documents')->where('id', $customer->type_document_id)->value('name')
            : null;

        $number = self::nextNumber($tenant->id, $type, $serie);
        $billed = round((float) $sale->total - (float) ($sale->tip ?? 0), 2);
        $taxable = round($billed - (float) $sale->tax, 2);

        $id = (string) Str::uuid();
        $row = [
            'id'                  => $id,
            'tenant_id'           => $tenant->id,
            'branch_id'           => $sale->branch_id,
            'sale_id'             => $sale->id,
            'customer_id'         => $sale->customer_id,
            'doc_type'            => $type,
            'serie'               => $serie,
            'number'              => $number,
            'customer_doc_type'   => $type === self::FACTURA ? 'RUC' : $customerDocType,
            'customer_doc_number' => $type === self::FACTURA ? $doc['ruc'] : ($customer->document_number ?? null),
            'customer_name'       => $type === self::FACTURA ? $doc['business_name'] : ($customer ? Person::name($customer) : null),
            'customer_address'    => $doc['address'] ?? null,
            'taxable'             => $taxable,
            'tax'                 => $sale->tax,
            'total'               => $billed,
            'status'              => 'issued',
        ] + Currency::column($sale->currency ?? Currency::of($tenant)) + [
            'issued_by'           => $user?->id,
            'issued_at'           => now(),
            'created_at'          => now(),
        ];

        $provider = self::provider($tenant);
        $row += $type === self::TICKET ? self::internal() : self::waiting($provider);

        DB::table('invoices')->insert($row);

        if ($type !== self::TICKET) {
            self::schedule($tenant, $id, $provider);
        }

        Messaging::receipt($tenant, DB::table('sales')->where('id', $sale->id)->first() ?? $sale, $user);

        return DB::table('invoices')->where('id', $id)->first();
    }

    public static function ofSale(string $saleId): ?object
    {
        return DB::table('invoices')->where('sale_id', $saleId)->where('status', 'issued')->where('doc_type', '!=', self::CREDIT_NOTE)->first();
    }

    public static function creditLeft(object $origin): float
    {
        $noted = (float) DB::table('invoices')->where('reference_invoice_id', $origin->id)->where('doc_type', self::CREDIT_NOTE)->where('status', 'issued')->sum('total');

        return round(max(0, (float) $origin->total - $noted), 2);
    }

    public static function creditNote(Tenant $tenant, object $sale, float $amount, string $reason, ?User $user, ?string $noteType = null, ?object $origin = null): ?object
    {
        $origin ??= self::ofSale($sale->id);

        if (!$origin) {
            return null;
        }

        $amount = round(min($amount, self::creditLeft($origin)), 2);

        if ($amount <= 0.001) {
            return null;
        }

        $noteType ??= abs($amount - (float) $origin->total) < 0.005 ? 'devolucion_total' : 'disminucion';
        $serie = match ($origin->doc_type) {
            self::BOLETA  => self::seriesFor($tenant->id, $origin->branch_id, 'nota_boleta'),
            self::FACTURA => self::seriesFor($tenant->id, $origin->branch_id, 'nota_factura'),
            default       => self::TICKET_CREDIT_SERIE,
        };

        $number = self::nextNumber($tenant->id, self::CREDIT_NOTE, $serie);
        $tax = (float) $origin->total > 0 ? round((float) $origin->tax * $amount / (float) $origin->total, 2) : 0;

        if (abs($amount - self::creditLeft($origin)) < 0.005) {
            $taxNoted = (float) DB::table('invoices')->where('reference_invoice_id', $origin->id)->where('doc_type', self::CREDIT_NOTE)->where('status', 'issued')->sum('tax');
            $tax = round(max(0, (float) $origin->tax - $taxNoted), 2);
        }

        $id = (string) Str::uuid();
        $row = [
            'id'                   => $id,
            'tenant_id'            => $tenant->id,
            'branch_id'            => $origin->branch_id,
            'sale_id'              => $sale->id,
            'customer_id'          => $sale->customer_id,
            'doc_type'             => self::CREDIT_NOTE,
            'serie'                => $serie,
            'number'               => $number,
            'customer_doc_type'    => $origin->customer_doc_type,
            'customer_doc_number'  => $origin->customer_doc_number,
            'customer_name'        => $origin->customer_name,
            'customer_address'     => $origin->customer_address,
            'taxable'              => round($amount - $tax, 2),
            'tax'                  => $tax,
            'total'                => round($amount, 2),
            'status'               => 'issued',
        ] + Currency::column($origin->currency ?? $sale->currency ?? Currency::of($tenant)) + [
            'reference_invoice_id' => $origin->id,
            'reason'               => mb_substr($reason, 0, 255),
            'issued_by'            => $user?->id,
            'issued_at'            => now(),
            'created_at'           => now(),
            'note_type'            => $noteType,
        ];

        $electronic = $origin->doc_type !== self::TICKET;
        $provider = self::provider($tenant);

        if ($origin->simulated) {
            $provider = new SimulatedInvoiceProvider();
        }

        $row += !$electronic ? self::internal() : self::waiting($provider);

        DB::table('invoices')->insert($row);

        if ($electronic) {
            self::schedule($tenant, $id, $provider);
        }

        return DB::table('invoices')->where('id', $id)->first();
    }

    private static function schedule(Tenant $tenant, string $id, InvoiceProvider $provider): void
    {
        if ($provider->real()) {
            DB::afterCommit(fn () => Queues::onHigh(new \App\Jobs\DeliverInvoiceJob($tenant->id, $id), fn () => self::deliver($tenant, $id)));
        } else {
            self::deliver($tenant, $id);
        }
    }

    public static function lines(object $invoice): array
    {
        $total = round((float) $invoice->total, 2);
        $tax = round((float) $invoice->tax, 2);
        $columns = ['item_type', 'description', 'quantity', 'total', 'tax_kind', 'tax_rate'];
        $items = DB::table('sale_items')->where('sale_id', $invoice->sale_id)->orderBy('position')->get($columns);
        $gross = round((float) $items->sum('total'), 2);
        $partial = $invoice->doc_type === self::CREDIT_NOTE && ($invoice->note_type ?? null) === 'disminucion';
        $saleRate = (float) (DB::table('sales')->where('id', $invoice->sale_id)->value('tax_rate') ?? 18);
        $kindOf = fn ($item) => $item->tax_kind ?? Taxes::TAXED;
        $rateOf = fn ($item) => $kindOf($item) === Taxes::TAXED ? (float) ($item->tax_rate ?? $saleRate) : 0.0;

        if ($partial || $items->isEmpty() || $gross <= 0) {
            $kind = $tax > 0 || $items->isEmpty() ? Taxes::TAXED : ($items->every(fn ($item) => $kindOf($item) === 'unaffected') ? 'unaffected' : ($items->contains(fn ($item) => $kindOf($item) === Taxes::TAXED) ? Taxes::TAXED : 'exonerated'));

            return [[
                'unit' => 'ZZ', 'code' => 'AJUSTE', 'quantity' => 1,
                'description' => $invoice->doc_type === self::CREDIT_NOTE ? 'Devolución: ' . ($invoice->reason ?? 'ajuste') : 'Venta',
                'total' => $total, 'tax' => $tax, 'taxable' => round($total - $tax, 2),
                'kind' => $kind, 'rate' => $kind === Taxes::TAXED ? $saleRate : 0.0,
            ]];
        }

        $plain = $items->every(fn ($item) => $kindOf($item) === Taxes::TAXED && abs($rateOf($item) - $saleRate) < 0.001);
        $lines = [];
        $restTotal = $total;
        $restTax = $tax;
        $last = $items->count() - 1;
        $lastTaxed = null;

        foreach ($items->values() as $index => $item) {
            $lineTotal = $index === $last ? $restTotal : round((float) $item->total * $total / $gross, 2);
            $restTotal = round($restTotal - $lineTotal, 2);
            $kind = $kindOf($item);
            $rate = $rateOf($item);

            if ($plain) {
                $lineTax = $index === $last ? $restTax : ($total > 0 ? round($lineTotal * $tax / $total, 2) : 0);
                $restTax = round($restTax - $lineTax, 2);
            } else {
                $lineTax = $kind === Taxes::TAXED && $rate > 0 ? round($lineTotal - $lineTotal / (1 + $rate / 100), 2) : 0.0;
            }

            if ($kind === Taxes::TAXED) {
                $lastTaxed = $index;
            }

            $quantity = (float) $item->quantity > 0 ? (float) $item->quantity : 1;

            $lines[] = [
                'unit'        => $item->item_type === 'product' ? 'NIU' : 'ZZ',
                'code'        => mb_strtoupper((string) $item->item_type),
                'description' => $item->description,
                'quantity'    => $quantity,
                'total'       => $lineTotal,
                'tax'         => $lineTax,
                'taxable'     => round($lineTotal - $lineTax, 2),
                'kind'        => $kind,
                'rate'        => $rate,
            ];
        }

        if (!$plain && $lastTaxed !== null) {
            $diff = round($tax - array_sum(array_column($lines, 'tax')), 2);
            $lines[$lastTaxed]['tax'] = round($lines[$lastTaxed]['tax'] + $diff, 2);
            $lines[$lastTaxed]['taxable'] = round($lines[$lastTaxed]['total'] - $lines[$lastTaxed]['tax'], 2);
        }

        return $lines;
    }

    public static function document(Tenant $tenant, object $invoice): array
    {
        $company = DB::table('companies')->where('tenant_id', $tenant->id)->orderBy('created_at')->first();
        $sale = DB::table('sales')->where('id', $invoice->sale_id)->first();
        $origin = $invoice->reference_invoice_id ? DB::table('invoices')->where('id', $invoice->reference_invoice_id)->first() : null;
        $email = $invoice->customer_id ? DB::table('customers')->where('id', $invoice->customer_id)->value('email') : null;

        return (array) $invoice + [
            'tax_rate'       => (float) ($sale->tax_rate ?? 18),
            'customer_email' => $email,
            'issuer'         => ['ruc' => $company->tax_id ?? null, 'legal_name' => $company->legal_name ?? $company->trade_name ?? $tenant->name, 'address' => $company->address ?? null],
            'items'          => DB::table('sale_items')->where('sale_id', $invoice->sale_id)->get(['description', 'quantity', 'unit_price', 'discount', 'total'])->all(),
            'lines'          => self::lines($invoice),
            'reference'      => $origin ? ['doc_type' => $origin->doc_type, 'serie' => $origin->serie, 'number' => $origin->number] : null,
            'note_type'      => $invoice->note_type ?? null,
        ];
    }

    private static function backoff(int $attempts): Carbon
    {
        return now()->addMinutes(min(5 * (2 ** max(0, $attempts - 1)), 360));
    }

    public static function deliver(Tenant $tenant, string $invoiceId): ?object
    {
        $invoice = DB::table('invoices')->where('tenant_id', $tenant->id)->where('id', $invoiceId)->first();

        if (!$invoice || $invoice->doc_type === self::TICKET || $invoice->status !== 'issued' || in_array($invoice->sunat_status, ['accepted', 'observed'], true)) {
            return $invoice;
        }

        $provider = $invoice->provider === 'simulated' ? new SimulatedInvoiceProvider() : self::provider($tenant);

        if ($provider->key() !== $invoice->provider) {
            DB::table('invoices')->where('id', $invoice->id)->update(['sunat_message' => 'Pendiente de envío: vuelve a conectar ' . (self::PROVIDERS[$invoice->provider]['label'] ?? 'tu proveedor de facturación') . ' en Configuración → Integraciones.'] + ['next_attempt_at' => null]);

            return DB::table('invoices')->where('id', $invoice->id)->first();
        }

        $received = $invoice->external_id !== null && $provider->key() === $invoice->provider;
        $attempts = (int) ($invoice->send_attempts ?? 0) + 1;
        $stop = false;

        try {
            $document = self::document($tenant, $invoice);
            $answer = $received ? $provider->status($document) : $provider->send($document);
            if (!empty($answer['not_found'])) {
                $answer = $provider->send($document);
            }
        } catch (\DomainException $e) {
            $answer = ['status' => 'pending', 'received' => false, 'message' => $e->getMessage()];
            $stop = true;
        } catch (\Throwable $e) {
            report($e);
            $answer = ['status' => 'pending', 'received' => false, 'message' => 'No se pudo conectar con ' . (self::PROVIDERS[$provider->key()]['label'] ?? 'el proveedor') . '. Se volverá a intentar solo.'];
        }

        $status = in_array($answer['status'] ?? '', ['accepted', 'observed', 'rejected', 'pending'], true) ? $answer['status'] : 'pending';
        $values = [
            'provider'      => $provider->key(),
            'simulated'     => (bool) ($answer['simulated'] ?? !$provider->real()),
            'sunat_status'  => $status,
            'sunat_message' => isset($answer['message']) ? mb_substr((string) $answer['message'], 0, 255) : null,
            'external_id'   => $answer['external_id'] ?? ($received ? $invoice->external_id : null),
        ];

        $values['sent_at'] = now();
        $values += array_filter([
            'pdf_url' => isset($answer['pdf_url']) ? mb_substr((string) $answer['pdf_url'], 0, 500) : null,
            'xml_url' => isset($answer['xml_url']) ? mb_substr((string) $answer['xml_url'], 0, 500) : null,
            'cdr_url' => isset($answer['cdr_url']) ? mb_substr((string) $answer['cdr_url'], 0, 500) : null,
        ]);
        $values['send_attempts'] = $status === 'pending' ? $attempts : 0;
        $values['next_attempt_at'] = $status === 'pending' && !$stop && $attempts < self::MAX_ATTEMPTS ? self::backoff($attempts) : null;

        DB::table('invoices')->where('id', $invoice->id)->update($values);

        $fresh = DB::table('invoices')->where('id', $invoice->id)->first();
        InvoiceFiles::queue($fresh);

        if (in_array($status, ['accepted', 'observed'], true)) {
            Webhooks::invoiceAccepted($fresh);
        }

        return $fresh;
    }

    public static function voidWindowOpen(object $invoice): bool
    {
        $issued = Carbon::parse($invoice->issued_at)->timezone('America/Lima')->startOfDay();

        return now('America/Lima')->startOfDay()->lte($issued->addDays(self::VOID_DAYS));
    }

    public static function void(Tenant $tenant, object $invoice, string $reason, User $user): array
    {
        $base = ['status' => 'voided', 'voided_at' => now(), 'voided_by' => $user->id, 'void_reason' => $reason];
        $local = fn (string $message, string $method = 'local') => $base + ['sunat_message' => $message] + ['void_method' => $method, 'void_status' => null, 'next_attempt_at' => null];

        if ($invoice->doc_type === self::TICKET) {
            return $local('Anulado. Ticket interno.');
        }

        $provider = self::provider($tenant);

        if ($invoice->simulated || !$provider->real() || $invoice->provider !== $provider->key()) {
            return $local($invoice->simulated ? 'Anulado. Simulación: la baja no se envió a SUNAT.' : 'Anulado: falta comunicar la baja a SUNAT desde tu proveedor.');
        }

        if ($invoice->sunat_status === 'rejected') {
            return $local('Anulado. SUNAT lo había rechazado: no tiene validez y no hace falta darlo de baja.');
        }

        if ($invoice->sunat_status === 'pending' && $invoice->external_id === null) {
            try {
                $check = $provider->status(self::document($tenant, $invoice));
            } catch (\Throwable $e) {
                throw ValidationException::withMessages(['invoice' => 'No se pudo consultar a Nubefact si este comprobante llegó. Inténtalo en unos minutos.']);
            }

            if (!empty($check['not_found'])) {
                return $local('Anulado. Nunca llegó a SUNAT: no hace falta darlo de baja.');
            }

            if (!$check['received']) {
                throw ValidationException::withMessages(['invoice' => $check['message']]);
            }
        }

        if (self::voidWindowOpen($invoice)) {
            try {
                $answer = $provider->void(self::document($tenant, $invoice), $reason);
            } catch (\Throwable $e) {
                report($e);
                throw ValidationException::withMessages(['invoice' => 'Nubefact no respondió. El comprobante sigue vigente: inténtalo en unos minutos.']);
            }

            if (in_array($answer['status'], ['error', 'rejected'], true)) {
                throw ValidationException::withMessages(['invoice' => $answer['message'] . ' El comprobante sigue vigente.']);
            }

            return $base + [
                'sunat_message'   => $answer['message'],
                'void_method'     => 'baja',
                'void_status'     => $answer['status'],
                'void_ticket'     => $answer['ticket'] ?? null,
                'send_attempts'   => 0,
                'next_attempt_at' => $answer['status'] === 'pending' ? self::backoff(1) : null,
            ];
        }

        $sale = DB::table('sales')->where('id', $invoice->sale_id)->first();
        $note = self::creditNote($tenant, $sale, (float) $invoice->total, 'Anulación de la operación: ' . $reason, $user, 'anulacion', $invoice);

        return $base + [
            'sunat_message' => 'Anulado con la nota de crédito ' . sprintf('%s-%08d', $note->serie, $note->number) . ': pasaron más de ' . self::VOID_DAYS . ' días para comunicar la baja.',
            'void_method'   => 'credit_note',
            'void_status'   => null,
            'void_note_id'  => $note->id,
        ];
    }

    public static function checkVoid(Tenant $tenant, object $invoice): void
    {
        $provider = self::provider($tenant);
        $attempts = (int) $invoice->send_attempts + 1;

        try {
            $answer = $provider->voidStatus(self::document($tenant, $invoice));
        } catch (\Throwable $e) {
            report($e);
            $answer = ['status' => 'pending', 'message' => 'Baja enviada. No se pudo consultar a Nubefact; se volverá a intentar solo.'];
        }

        $status = $answer['status'] === 'error' ? 'pending' : $answer['status'];

        DB::table('invoices')->where('id', $invoice->id)->update([
            'void_status'     => $status,
            'sunat_message'   => mb_substr((string) $answer['message'], 0, 255),
            'send_attempts'   => $status === 'pending' ? $attempts : 0,
            'next_attempt_at' => $status === 'pending' && $attempts < self::MAX_ATTEMPTS ? self::backoff($attempts) : null,
        ]);
    }

    public static function retryPending(int $limit = 100): array
    {
        $due = fn ($q) => $q->where(fn ($w) => $w->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))->where('send_attempts', '<', self::MAX_ATTEMPTS);
        $tenants = [];
        $tenantOf = function (string $id) use (&$tenants) {
            return $tenants[$id] ??= Tenant::with('settings')->find($id);
        };

        $pending = DB::table('invoices')
            ->where('status', 'issued')
            ->where('sunat_status', 'pending')
            ->where('doc_type', '!=', self::TICKET)
            ->where(fn ($q) => $q->whereNotNull('next_attempt_at')->orWhere('send_attempts', 0))
            ->where($due)
            ->orderBy('issued_at')
            ->limit($limit)
            ->get(['id', 'tenant_id']);

        foreach ($pending as $row) {
            if ($tenant = $tenantOf($row->tenant_id)) {
                Rls::asTenant($tenant->id, fn () => self::deliver($tenant, $row->id));
            }
        }

        $voids = DB::table('invoices')->where('status', 'voided')->where('void_status', 'pending')->where($due)->limit($limit)->get();

        foreach ($voids as $row) {
            if ($tenant = $tenantOf($row->tenant_id)) {
                Rls::asTenant($tenant->id, fn () => self::checkVoid($tenant, $row));
            }
        }

        return ['sent' => $pending->count(), 'voids' => $voids->count()];
    }

    public const FILE_KINDS = ['pdf' => 'application/pdf', 'xml' => 'application/xml', 'cdr' => 'application/zip'];

    public const LINK_MINUTES = 30;

    public static function fileLink(object $invoice, string $kind): ?string
    {
        if (!isset(self::FILE_KINDS[$kind]) || (empty($invoice->{$kind . '_url'}) && empty($invoice->{$kind . '_path'}))) {
            return null;
        }

        return url(URL::temporarySignedRoute('invoices.file', now()->addMinutes(self::LINK_MINUTES), ['invoice' => $invoice->id, 'kind' => $kind], false));
    }

    public static function serveFile(string $id, string $kind, string $table = InvoiceFiles::SALES)
    {
        $invoice = DB::table($table)->where('id', $id)->first();
        $stored = $invoice && isset(self::FILE_KINDS[$kind]) ? InvoiceFiles::stored($invoice, $kind, $table) : null;

        if ($stored) {
            $extension = pathinfo($stored, PATHINFO_EXTENSION);

            return Files::serve($stored, [
                'Content-Type'        => $extension === 'xml' ? 'application/xml' : self::FILE_KINDS[$kind],
                'Content-Disposition' => ($kind === 'pdf' ? 'inline' : 'attachment') . '; filename="' . sprintf('%s-%08d.%s', $invoice->serie, $invoice->number, $extension) . '"',
                'Cache-Control'       => 'private, no-store',
            ]);
        }

        $source = $invoice && isset(self::FILE_KINDS[$kind]) ? ($invoice->{($table === InvoiceFiles::PLANS ? 'doc_' : '') . $kind . '_url'} ?? null) : null;
        abort_unless($source, 404, 'Este archivo ya no está disponible.');

        try {
            $response = Http::timeout(20)->get($source);
        } catch (\Throwable) {
            abort(502, 'No pudimos traer el archivo de tu proveedor de facturación. Intenta de nuevo en unos minutos.');
        }

        abort_unless($response->successful(), 502, 'No pudimos traer el archivo de tu proveedor de facturación. Intenta de nuevo en unos minutos.');

        $name = sprintf('%s-%08d.%s', $invoice->serie, $invoice->number, $kind === 'cdr' ? 'zip' : $kind);

        return response($response->body(), 200, [
            'Content-Type'        => $response->header('Content-Type') ?: self::FILE_KINDS[$kind],
            'Content-Disposition' => ($kind === 'pdf' ? 'inline' : 'attachment') . '; filename="' . $name . '"',
            'Cache-Control'       => 'private, no-store',
        ]);
    }

    public static function stateLabel(object $invoice): string
    {
        if ($invoice->status === 'voided') {
            return match ($invoice->void_status ?? null) {
                'pending' => 'Anulado: esperando que SUNAT confirme la baja',
                'accepted' => 'Anulado: SUNAT aceptó la baja',
                default   => ($invoice->void_method ?? null) === 'credit_note' ? 'Anulado con nota de crédito' : 'Anulado',
            };
        }

        return match ($invoice->sunat_status) {
            'not_applicable' => 'Interno: no va a SUNAT',
            'accepted'       => $invoice->simulated ? 'Comprobante de prueba (simulado): no se envió a SUNAT' : 'Aceptado por SUNAT',
            'observed'       => 'Aceptado por SUNAT con observaciones',
            'rejected'       => 'Rechazado por SUNAT',
            default          => $invoice->external_id ? 'Esperando respuesta de SUNAT' : 'Pendiente de envío',
        };
    }

    public static function present(?object $invoice): ?array
    {
        if (!$invoice) {
            return null;
        }

        $next = $invoice->next_attempt_at ?? null;

        return [
            'id'             => $invoice->id,
            'doc_type'       => $invoice->doc_type,
            'doc_type_label' => self::LABELS[$invoice->doc_type] ?? $invoice->doc_type,
            'number'         => sprintf('%s-%08d', $invoice->serie, $invoice->number),
            'customer_doc_type'   => $invoice->customer_doc_type,
            'customer_doc_number' => $invoice->customer_doc_number,
            'customer_name'  => $invoice->customer_name,
            'customer_address' => $invoice->customer_address,
            'taxable'        => $invoice->taxable,
            'tax'            => $invoice->tax,
            'total'          => $invoice->total,
            'currency'       => $invoice->currency ?? Currency::DEFAULT,
            'status'         => $invoice->status,
            'simulated'      => (bool) $invoice->simulated,
            'provider'       => $invoice->provider,
            'sunat_status'   => $invoice->sunat_status,
            'sunat_message'  => $invoice->sunat_message,
            'state_label'    => self::stateLabel($invoice),
            'received'       => $invoice->external_id !== null,
            'next_attempt_at' => $next ? Carbon::parse($next)->toIso8601String() : null,
            'gave_up'        => $invoice->status === 'issued' && $invoice->sunat_status === 'pending' && !$next && (int) ($invoice->send_attempts ?? 0) > 0,
            'pdf_url'        => self::fileLink($invoice, 'pdf'),
            'xml_url'        => self::fileLink($invoice, 'xml'),
            'cdr_url'        => self::fileLink($invoice, 'cdr'),
            'links_expire_minutes' => self::LINK_MINUTES,
            'void_method'    => $invoice->void_method ?? null,
            'void_status'    => $invoice->void_status ?? null,
            'reason'         => $invoice->reason ?? null,
            'issued_at'      => Carbon::parse($invoice->issued_at)->toIso8601String(),
        ];
    }
}
