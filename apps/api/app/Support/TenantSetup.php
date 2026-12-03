<?php

namespace App\Support;

use App\Models\Tenant;
use App\Models\TenantSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class TenantSetup
{
    public const DEFAULT_DAYS = [1, 2, 3, 4, 5, 6];

    public static function rules(): array
    {
        return [
            'hours'           => 'sometimes|array',
            'hours.days'      => 'required_with:hours|array|min:1',
            'hours.days.*'    => 'integer|between:0,6|distinct',
            'hours.opens'     => ['required_with:hours', 'date_format:H:i'],
            'hours.closes'    => ['required_with:hours', 'date_format:H:i', 'after:hours.opens'],
            'setup'           => 'sometimes|array',
            'setup.cash'      => 'sometimes|boolean',
            'setup.warehouse' => 'sometimes|boolean',
            'setup.series'    => 'sometimes|boolean',
            'setup.booking'   => 'sometimes|boolean',
        ];
    }

    public static function messages(): array
    {
        return [
            'hours.closes.after'      => 'La hora de cierre debe ser después de la de apertura.',
            'hours.days.min'          => 'Elige al menos un día de atención.',
            'hours.opens.date_format' => 'Escribe la hora de apertura como 09:00.',
            'hours.closes.date_format' => 'Escribe la hora de cierre como 19:00.',
        ];
    }

    public static function apply(Tenant $tenant, string $branchId, array $values): array
    {
        $done = [];
        $setup = $values['setup'] ?? [];

        if (!empty($values['hours']) && BranchHours::available()) {
            $days = collect($values['hours']['days'] ?? self::DEFAULT_DAYS)->map(fn ($d) => (int) $d)->unique()->sort()->values();
            BranchHours::replace($tenant->id, $branchId, $days->map(fn ($day) => ['weekday' => $day, 'opens' => $values['hours']['opens'], 'closes' => $values['hours']['closes']])->all());
            $done['hours'] = $days->count();
        }

        if (($setup['cash'] ?? true) && Schema::hasTable('cash_registers')
            && !DB::table('cash_registers')->where('tenant_id', $tenant->id)->where('branch_id', $branchId)->exists()) {
            DB::table('cash_registers')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'branch_id' => $branchId,
                'name' => Cash::DEFAULT_NAME, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $done['cash'] = true;
        }

        if (($setup['warehouse'] ?? true) && Schema::hasTable('warehouses')
            && !DB::table('warehouses')->where('tenant_id', $tenant->id)->where('branch_id', $branchId)->exists()) {
            $branch = DB::table('branches')->where('id', $branchId)->value('name');
            DB::table('warehouses')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'branch_id' => $branchId,
                'name' => 'Almacén ' . $branch, 'is_default' => true, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $done['warehouse'] = true;
        }

        if (($setup['series'] ?? true) && Schema::hasTable('invoice_series')) {
            $series = [
                ['boleta', Invoicing::DEFAULT_SERIES['boleta']],
                ['factura', Invoicing::DEFAULT_SERIES['factura']],
                ['nota_credito', Invoicing::DEFAULT_SERIES['nota_boleta']],
                ['nota_credito', Invoicing::DEFAULT_SERIES['nota_factura']],
            ];

            foreach ($series as [$type, $serie]) {
                DB::table('invoice_series')->insertOrIgnore([
                    'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'doc_type' => $type, 'serie' => $serie, 'next_number' => 1, 'created_at' => now(),
                ]);
            }

            $done['series'] = array_column($series, 1);
        }

        if (array_key_exists('booking', $setup)) {
            $settings = TenantSetting::firstOrNew(['tenant_id' => $tenant->id]);
            $settings->rules = array_merge($settings->rules ?? [], ['booking.enabled' => (bool) $setup['booking']]);

            if (PublicBooking::pageReady()) {
                $settings->booking_page = array_merge($settings->booking_page ?? [], ['published' => (bool) $setup['booking']]);
            }

            $settings->save();
            $done['booking'] = (bool) $setup['booking'];
        }

        return $done;
    }
}
