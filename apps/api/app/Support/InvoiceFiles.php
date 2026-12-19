<?php

namespace App\Support;

use App\Support\Billing\NubefactInvoiceProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class InvoiceFiles
{
    public const KINDS = ['pdf', 'xml', 'cdr'];

    public const MAX_ATTEMPTS = 12;

    public const MAX_BYTES = 10485760;

    public const SALES = 'invoices';

    public const PLANS = 'subscription_invoices';

    private const PREFIX = [self::SALES => '', self::PLANS => 'doc_'];

    private const FOLDER = [self::SALES => 'comprobantes', self::PLANS => 'comprobantes-del-plan'];

    private const FINAL = ['accepted', 'observed', 'rejected'];

    public static function missing(object $invoice, string $table = self::SALES): array
    {
        if ($invoice->simulated || !in_array($invoice->sunat_status, self::FINAL, true)) {
            return [];
        }

        return array_values(array_filter(self::KINDS, fn ($kind) => !empty($invoice->{self::PREFIX[$table] . $kind . '_url'}) && empty($invoice->{self::PREFIX[$table] . $kind . '_path'})));
    }

    public static function queue(object $invoice, string $table = self::SALES): void
    {
        if (self::missing($invoice, $table) && Queues::supervised()) {
            DB::afterCommit(fn () => dispatch(new \App\Jobs\StoreInvoiceFilesJob($invoice->tenant_id, $invoice->id, $table)));
        }
    }

    public static function store(string $tenantId, string $invoiceId, string $table = self::SALES): int
    {
        $prefix = self::PREFIX[$table];
        $invoice = DB::table($table)->where('tenant_id', $tenantId)->where('id', $invoiceId)->first();
        $missing = $invoice ? self::missing($invoice, $table) : [];

        if (!$missing) {
            return 0;
        }

        $saved = [];

        foreach ($missing as $kind) {
            $body = self::download((string) $invoice->{$prefix . $kind . '_url'}, $kind);

            if ($body === null) {
                continue;
            }

            $path = self::path($invoice, $kind, $body, $table);

            if (Files::disk()->put($path, $body)) {
                $saved[$prefix . $kind . '_path'] = $path;
            }
        }

        $complete = count($saved) === count($missing);
        $attempts = $complete ? 0 : (int) $invoice->files_attempts + 1;

        DB::table($table)->where('id', $invoice->id)->update($saved + [
            'files_attempts' => $attempts,
            'files_next_at'  => $complete || $attempts >= self::MAX_ATTEMPTS ? null : now()->addMinutes(min(10 * (2 ** ($attempts - 1)), 1440)),
        ]);

        return count($saved);
    }

    public static function sweep(int $limit = 100): int
    {
        return self::sweepTable(self::SALES, $limit) + self::sweepTable(self::PLANS, $limit);
    }

    private static function sweepTable(string $table, int $limit): int
    {
        $rows = DB::table($table)
            ->where('simulated', false)
            ->whereIn('sunat_status', self::FINAL)
            ->where('files_attempts', '<', self::MAX_ATTEMPTS)
            ->where(fn ($q) => $q->whereNull('files_next_at')->orWhere('files_next_at', '<=', now()))
            ->where(function ($q) use ($table) {
                foreach (self::KINDS as $kind) {
                    $q->orWhere(fn ($w) => $w->whereNotNull(self::PREFIX[$table] . $kind . '_url')->whereNull(self::PREFIX[$table] . $kind . '_path'));
                }
            })
            ->orderBy('issued_at')
            ->limit($limit)
            ->get(['id', 'tenant_id']);

        return (int) $rows->sum(fn ($row) => Rls::asTenant($row->tenant_id, fn () => self::store($row->tenant_id, $row->id, $table)));
    }

    public static function stored(object $invoice, string $kind, string $table = self::SALES): ?string
    {
        $path = $invoice->{self::PREFIX[$table] . $kind . '_path'} ?? null;

        return $path && Files::disk()->exists($path) ? $path : null;
    }

    private static function download(string $url, string $kind): ?string
    {
        if (!NubefactInvoiceProvider::validRoute($url)) {
            return null;
        }

        try {
            $response = Http::withOptions(['allow_redirects' => false])->connectTimeout(8)->timeout(20)->get($url);
        } catch (\Throwable) {
            return null;
        }

        $body = $response->successful() ? $response->body() : '';

        return strlen($body) <= self::MAX_BYTES && self::looksRight($body, $kind) ? $body : null;
    }

    private static function looksRight(string $body, string $kind): bool
    {
        $start = ltrim(substr($body, 0, 200), "\xEF\xBB\xBF \t\r\n");
        $xml = str_starts_with($start, '<') && !preg_match('/^<(!doctype\s+html|html)/i', $start);

        return match ($kind) {
            'pdf'   => str_starts_with($start, '%PDF'),
            'xml'   => $xml,
            default => $xml || str_starts_with($start, 'PK'),
        };
    }

    private static function path(object $invoice, string $kind, string $body, string $table): string
    {
        $extension = $kind === 'cdr' ? (str_starts_with($body, 'PK') ? 'zip' : 'xml') : $kind;
        $issued = Carbon::parse($invoice->issued_at)->timezone('America/Lima');
        $name = sprintf('%s-%s-%08d%s.%s', $invoice->doc_type, $invoice->serie, $invoice->number, $kind === 'cdr' ? '-constancia' : '', $extension);

        return "care-records/{$invoice->tenant_id}/" . self::FOLDER[$table] . "/{$issued->format('Y')}/{$issued->format('m')}/{$name}";
    }
}
