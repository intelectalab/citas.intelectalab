<?php

namespace App\Support;

use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SaleReceipts
{
    public static function fileName(object $sale): string
    {
        $invoice = Invoicing::ofSale($sale->id);

        return 'Comprobante ' . ($invoice ? sprintf('%s-%08d', $invoice->serie, $invoice->number) : $sale->code) . '.pdf';
    }

    public static function attachment(object $message): ?array
    {
        if ($message->kind !== 'receipt' || ($message->entity_type ?? null) !== 'sale' || !$message->entity_id) {
            return null;
        }

        try {
            $sale = DB::table('sales')->where('tenant_id', $message->tenant_id)->where('id', $message->entity_id)->first();
            $tenant = $sale ? Tenant::with(['settings', 'businessType'])->find($sale->tenant_id) : null;

            return $sale && $tenant ? ['data' => self::pdf($tenant, $sale), 'name' => self::fileName($sale), 'mime' => 'application/pdf'] : null;
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    public static function pdf(Tenant $tenant, object $sale): string
    {
        $look = Documents::forPdf($tenant);
        $zone = $tenant->zone();
        $currency = $sale->currency ?? Currency::of($tenant);
        $money = fn (float $value) => e(Currency::format($value, $currency));
        $company = DB::table('companies')->where('tenant_id', $tenant->id)->orderBy('created_at')->first();
        $customer = $sale->customer_id ? DB::table('customers')->where('id', $sale->customer_id)->first() : null;
        $branch = DB::table('branches')->where('id', $sale->branch_id)->value('name');
        $invoice = Invoicing::ofSale($sale->id);
        $coupon = Coupons::ofSale($sale->id, $currency);
        $items = DB::table('sale_items')->where('sale_id', $sale->id)->when(Schema::hasColumn('sale_items', 'position'), fn ($q) => $q->orderBy('position'))->get();
        $payments = DB::table('payments')->where('sale_id', $sale->id)->where('status', 'confirmed')->where('amount', '>', 0)->orderBy('created_at')->get(['method', 'amount']);
        $labels = Sales::METHODS + Sales::OTHER_METHODS;
        $date = Carbon::parse($sale->paid_at ?? $sale->created_at)->setTimezone($zone)->locale('es')->isoFormat('D [de] MMMM [de] YYYY, HH:mm');
        $issuer = $company->legal_name ?? $company->trade_name ?? $tenant->name;
        $free = Invoicing::nothingBilled($sale);

        $title = match (true) {
            (bool) $invoice => e(Invoicing::LABELS[$invoice->doc_type] ?? 'Comprobante') . ' ' . e(sprintf('%s-%08d', $invoice->serie, $invoice->number)),
            $free           => 'Venta sin cobro ' . e($sale->code),
            default         => 'Nota de venta ' . e($sale->code),
        };

        $rows = $items->map(fn ($i) => '<tr><td>' . e($i->description) . '</td><td class="n">' . e(rtrim(rtrim(number_format((float) $i->quantity, 2, '.', ''), '0'), '.')) . '</td><td class="n">' . $money((float) $i->unit_price) . '</td><td class="n">' . $money((float) $i->total) . '</td></tr>')->implode('');

        $totals = collect([
            ['Subtotal', (float) $sale->subtotal],
            (float) $sale->discount > 0 ? ['Descuento' . ($coupon ? ' (cupón ' . $coupon['code'] . ')' : ''), -(float) $sale->discount] : null,
            (float) $sale->tax > 0 ? ['IGV' . ((bool) $sale->prices_include_tax ? ' incluido' : ''), (float) $sale->tax] : null,
            (float) ($sale->tip ?? 0) > 0 ? ['Propina', (float) $sale->tip] : null,
        ])->filter()->map(fn ($r) => '<tr><td>' . e($r[0]) . '</td><td class="n">' . ($r[1] < 0 ? '− ' . $money(abs($r[1])) : $money($r[1])) . '</td></tr>')->implode('');

        $paid = $payments->map(fn ($p) => e($labels[$p->method] ?? $p->method) . ' ' . $money((float) $p->amount))->implode(' · ');

        $note = match (true) {
            $invoice && $invoice->simulated => 'Comprobante de prueba: no se envió a SUNAT y no tiene validez tributaria.',
            (bool) $invoice                 => 'Representación impresa del comprobante electrónico.',
            $free                           => 'Venta sin cobro: no lleva boleta ni factura electrónica.',
            default                         => 'Este documento no es una boleta ni una factura electrónica.',
        };

        $head = $look['logo'] ? '<img src="' . $look['logo'] . '" style="max-height:48px;max-width:190px">' : '<span class="brand">' . e($issuer) . '</span>';

        $html = '<html><head><meta charset="utf-8"><style>
            body{font-family:"DejaVu Sans",sans-serif;color:#0f172a;font-size:11px;margin:28px}
            .top{border-bottom:3px solid ' . e($look['color']) . ';padding-bottom:12px;margin-bottom:16px}
            .brand{font-size:18px;font-weight:bold;color:' . e(Contrast::readable($look['color'])) . '}
            h1{font-size:16px;margin:0 0 4px}
            .muted{color:#475569}
            table{width:100%;border-collapse:collapse}
            .items th{text-align:left;color:#475569;font-weight:normal;padding:6px 0;border-bottom:1px solid #cbd5e1}
            .items td{padding:6px 0;border-bottom:1px solid #e2e8f0}
            .n{text-align:right}
            .totals{width:55%;margin-left:45%;margin-top:10px}
            .totals td{padding:4px 0}
            .grand td{font-size:14px;font-weight:bold;border-top:2px solid #0f172a;padding-top:6px}
            .note{margin-top:22px;font-size:9px;color:#475569}
        </style></head><body>
            <div class="top"><table><tr><td>' . $head . '</td><td class="n muted">' . collect([e($issuer), $company->tax_id ?? null ? 'RUC ' . e($company->tax_id) : null, $company->address ?? null ? e($company->address) : null])->filter()->implode('<br>') . '</td></tr></table></div>
            <h1>' . $title . '</h1>
            <div class="muted">' . e($date) . ($branch ? ' · ' . e($branch) : '') . '</div>
            <div class="muted" style="margin:6px 0 14px">Cliente: ' . e($customer ? Person::name($customer) : 'Sin cliente') . ($customer->document_number ?? null ? ' · ' . e($customer->document_number) : '') . '</div>
            <table class="items"><tr><th>Detalle</th><th class="n">Cant.</th><th class="n">Precio</th><th class="n">Importe</th></tr>' . $rows . '</table>
            <table class="totals">' . $totals . '<tr class="grand"><td>Total</td><td class="n">' . $money((float) $sale->total) . '</td></tr></table>
            ' . ($paid ? '<p class="muted">Pagado con: ' . $paid . '</p>' : '') . '
            <p class="note">' . e($note) . ($look['footer'] ? '<br>' . e($look['footer']) : '') . '</p>
        </body></html>';

        return Documents::pdf($html);
    }
}
