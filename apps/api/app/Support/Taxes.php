<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class Taxes
{
    public const MODES = ['exonerated', 'unaffected', 'custom'];

    public const TAXED = 'taxed';

    public const LABELS = [
        'company'    => 'Como la empresa',
        'exonerated' => 'Exonerado',
        'unaffected' => 'Inafecto',
        'custom'     => 'Otra tasa',
    ];

    private static ?bool $ready = null;

    private static ?bool $itemsReady = null;

    private static array $tables = [];

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasColumn('services', 'tax_mode') && Schema::hasColumn('products', 'tax_mode');
    }

    public static function tableReady(string $table): bool
    {
        return self::$tables[$table] ??= Schema::hasColumn($table, 'tax_mode');
    }

    public static function itemsReady(): bool
    {
        return self::$itemsReady ??= Schema::hasColumn('sale_items', 'tax_kind') && Schema::hasColumn('sales', 'tax_detail');
    }

    public static function resolve(?string $mode, $rate, float $companyRate): array
    {
        return match ($mode) {
            'exonerated' => ['kind' => 'exonerated', 'rate' => 0.0],
            'unaffected' => ['kind' => 'unaffected', 'rate' => 0.0],
            'custom'     => ['kind' => self::TAXED, 'rate' => max(0, min(100, round((float) $rate, 2)))],
            default      => ['kind' => self::TAXED, 'rate' => $companyRate],
        };
    }

    public static function forLine(string $tenantId, ?string $itemType, ?string $referenceId, float $companyRate): array
    {
        $table = match ($itemType) {
            'service', 'deposit' => 'services',
            'product' => 'products',
            'package' => 'package_plans',
            'membership' => 'membership_plans',
            default   => null,
        };

        if (!$table || !$referenceId || !self::ready() || !self::tableReady($table)) {
            return self::resolve(null, null, $companyRate);
        }

        $row = DB::table($table)->where('tenant_id', $tenantId)->where('id', $referenceId)->first(['tax_mode', 'tax_rate']);

        return self::resolve($row->tax_mode ?? null, $row->tax_rate ?? null, $companyRate);
    }

    public static function present(object $row, float $companyRate): array
    {
        $mode = self::ready() && property_exists($row, 'tax_mode') ? ($row->tax_mode ?? null) : null;
        $resolved = self::resolve($mode, $row->tax_rate ?? null, $companyRate);

        return [
            'tax_mode'  => $mode ?? 'company',
            'tax_rate'  => $mode === 'custom' ? (float) $row->tax_rate : null,
            'tax_label' => self::label($resolved, $mode === null),
        ];
    }

    public static function label(array $resolved, bool $followsCompany = false): string
    {
        return match ($resolved['kind']) {
            'exonerated' => 'Exonerado',
            'unaffected' => 'Inafecto',
            default      => ($followsCompany ? 'Como la empresa · ' : '') . 'IGV ' . self::percent($resolved['rate']) . ' %',
        };
    }

    public static function percent(float $rate): string
    {
        return rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.');
    }

    public static function rules(array $input): array
    {
        return [
            'tax_mode' => 'nullable|in:company,' . implode(',', self::MODES),
            'tax_rate' => 'nullable|required_if:tax_mode,custom|numeric|min:0|max:100',
        ];
    }

    public static function messages(): array
    {
        return [
            'tax_mode.in'          => 'Elige cómo le toca el IGV: como la empresa, exonerado, inafecto u otra tasa.',
            'tax_rate.required_if' => 'Escribe la tasa de IGV de este servicio.',
            'tax_rate.*'           => 'Escribe la tasa de IGV como un porcentaje entre 0 y 100.',
        ];
    }

    public static function values(array $validated, ?string $table = null): array
    {
        if (!self::ready() || ($table && !self::tableReady($table)) || !array_key_exists('tax_mode', $validated)) {
            return [];
        }

        $mode = in_array($validated['tax_mode'] ?? null, self::MODES, true) ? $validated['tax_mode'] : null;

        return ['tax_mode' => $mode, 'tax_rate' => $mode === 'custom' ? round((float) ($validated['tax_rate'] ?? 0), 2) : null];
    }

    public static function totals(array $rules, array $lines, float $discount = 0, float $tip = 0): array
    {
        $companyRate = (float) $rules['tax_rate'];
        $included = (bool) $rules['prices_include_tax'];
        $gross = round(array_sum(array_map(fn ($line) => (float) $line['amount'], $lines)), 2);
        $net = max(0, round($gross - $discount, 2));
        $tip = max(0, round($tip, 2));
        $groups = [];
        $rest = $net;
        $count = count($lines);

        foreach (array_values($lines) as $index => $line) {
            $share = $index === $count - 1 ? $rest : ($gross > 0 ? round((float) $line['amount'] * $net / $gross, 2) : 0.0);
            $rest = round($rest - $share, 2);
            $kind = $line['kind'] ?? self::TAXED;
            $rate = $kind === self::TAXED ? (float) ($line['rate'] ?? $companyRate) : 0.0;
            $key = $kind . ':' . self::percent($rate);
            $groups[$key] ??= ['kind' => $kind, 'rate' => $rate, 'amount' => 0.0];
            $groups[$key]['amount'] = round($groups[$key]['amount'] + $share, 2);
        }

        $tax = 0.0;
        $exonerated = 0.0;
        $unaffected = 0.0;
        $rates = [];

        foreach ($groups as $group) {
            if ($group['kind'] === 'exonerated') {
                $exonerated = round($exonerated + $group['amount'], 2);
                continue;
            }

            if ($group['kind'] === 'unaffected') {
                $unaffected = round($unaffected + $group['amount'], 2);
                continue;
            }

            $r = $group['rate'] / 100;
            $groupTax = $included ? round($group['amount'] - $group['amount'] / (1 + $r), 2) : round($group['amount'] * $r, 2);
            $tax = round($tax + $groupTax, 2);
            $rates[] = ['rate' => $group['rate'], 'base' => round($included ? $group['amount'] - $groupTax : $group['amount'], 2), 'tax' => $groupTax];
        }

        $plain = $exonerated == 0.0 && $unaffected == 0.0 && count($rates) <= 1 && (!$rates || abs($rates[0]['rate'] - $companyRate) < 0.001);

        return [
            'subtotal'   => $gross,
            'discount'   => round($discount, 2),
            'tax'        => $tax,
            'tip'        => $tip,
            'total'      => round(($included ? $net : $net + $tax) + $tip, 2),
            'tax_detail' => $plain ? null : ['exonerated' => $exonerated, 'unaffected' => $unaffected, 'rates' => $rates],
        ];
    }

    public static function lineFor(string $tenantId, array $line, float $companyRate): array
    {
        $tax = self::forLine($tenantId, $line['item_type'] ?? null, $line['reference_id'] ?? null, $companyRate);

        return ['amount' => (float) $line['total'], 'kind' => $tax['kind'], 'rate' => $tax['rate']];
    }

    public static function itemColumns(array $tax): array
    {
        return self::itemsReady() ? ['tax_kind' => $tax['kind'], 'tax_rate' => $tax['rate']] : [];
    }

    public static function saleColumns(array $totals): array
    {
        return self::itemsReady() ? ['tax_detail' => $totals['tax_detail'] === null ? null : json_encode($totals['tax_detail'])] : [];
    }

    public static function decode($detail): ?array
    {
        if ($detail === null || $detail === '') {
            return null;
        }

        $value = is_string($detail) ? json_decode($detail, true) : (array) $detail;

        return is_array($value) ? $value : null;
    }
}
