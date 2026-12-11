<?php

namespace App\Support;

use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CurrencyUndo
{
    private const GROUP = ['setting' => 'setting', 'relabel' => 'records', 'convert' => 'records', 'catalog' => 'catalog'];

    private const NAMES = [
        'sales'                 => ['venta', 'ventas'],
        'sale_items'            => ['línea de venta', 'líneas de venta'],
        'sale_refunds'          => ['devolución', 'devoluciones'],
        'payments'              => ['pago', 'pagos'],
        'appointments'          => ['cita', 'citas'],
        'cash_sessions'         => ['turno de caja', 'turnos de caja'],
        'cash_movements'        => ['movimiento de caja', 'movimientos de caja'],
        'services'              => ['servicio', 'servicios'],
        'service_branch_prices' => ['precio por sede', 'precios por sede'],
        'products'              => ['producto', 'productos'],
        'package_plans'         => ['paquete', 'paquetes'],
        'membership_plans'      => ['membresía', 'membresías'],
        'coupons'               => ['cupón', 'cupones'],
    ];

    public static function describe(array $drift): string
    {
        return collect($drift)->map(fn ($n, $table) => $n . ' ' . (self::NAMES[$table][$n === 1 ? 0 : 1] ?? $table))->implode(', ');
    }

    private static function latest(Tenant $tenant, object $change): bool
    {
        $kinds = array_keys(array_filter(self::GROUP, fn ($g) => $g === self::GROUP[$change->kind]));

        return !DB::table('currency_changes')->where('tenant_id', $tenant->id)->whereIn('kind', $kinds)
            ->whereNull('reverted_at')->where('created_at', '>', $change->created_at)->exists();
    }

    public static function check(Tenant $tenant, object $change): array
    {
        if (!CurrencySnapshots::ready()) {
            return ['can' => false, 'reason' => Currency::NOT_READY, 'skipped' => []];
        }

        if ($change->reverted_at) {
            return ['can' => false, 'reason' => 'Este cambio ya se deshizo.', 'skipped' => []];
        }

        if (!self::latest($tenant, $change)) {
            return ['can' => false, 'reason' => 'Hay un cambio más reciente del mismo tipo: deshaz ese primero.', 'skipped' => []];
        }

        if ($change->kind === 'setting') {
            if (Currency::of($tenant) !== trim($change->to_currency)) {
                return ['can' => false, 'reason' => 'Tu empresa ya no cobra en esa moneda.', 'skipped' => []];
            }

            if (!Currency::find(trim($change->from_currency))?->is_active) {
                return ['can' => false, 'reason' => 'La moneda anterior ya no está disponible.', 'skipped' => []];
            }

            if ($blockers = Currency::blockers($tenant)) {
                return ['can' => false, 'reason' => implode(' ', $blockers), 'skipped' => []];
            }

            return ['can' => true, 'reason' => null, 'skipped' => []];
        }

        if (!CurrencySnapshots::has($change->id)) {
            return ['can' => false, 'reason' => 'Este cambio se hizo antes de que se guardara cómo estaban los montos: corrígelo a mano.', 'skipped' => []];
        }

        $drift = CurrencySnapshots::drift($change->id);

        if ($change->kind === 'catalog') {
            return ['can' => true, 'reason' => null, 'skipped' => $drift];
        }

        if ($drift) {
            return ['can' => false, 'reason' => 'Después del cambio se movieron ' . self::describe($drift) . ' (por ejemplo, se cobraron o se anularon): deshacerlo borraría eso.', 'skipped' => []];
        }

        $invoiced = DB::table('invoices')->where('tenant_id', $tenant->id)->where('status', 'issued')->where('created_at', '>', $change->created_at)
            ->whereIn('sale_id', DB::table('currency_change_rows')->where('currency_change_id', $change->id)->where('table_name', 'sales')->select('row_id'))
            ->count();

        if ($invoiced > 0) {
            return ['can' => false, 'reason' => ($invoiced === 1 ? 'Una venta tiene' : "{$invoiced} ventas tienen") . ' comprobante emitido después del cambio: una boleta o factura no cambia de moneda.', 'skipped' => []];
        }

        return ['can' => true, 'reason' => null, 'skipped' => []];
    }

    public static function undo(Tenant $tenant, object $change, User $user): array
    {
        return DB::transaction(function () use ($tenant, $change, $user) {
            $locked = DB::table('currency_changes')->where('id', $change->id)->lockForUpdate()->first();
            $check = self::check($tenant, $locked);
            abort_unless($check['can'], 422, $check['reason'] ?? 'No se puede deshacer.');

            $restored = [];

            if ($locked->kind === 'setting') {
                $setting = TenantSetting::firstOrCreate(['tenant_id' => $tenant->id]);
                $setting->rules = array_merge($setting->rules ?? [], ['currency.code' => trim($locked->from_currency)]);
                $setting->save();
                $tenant->unsetRelation('settings');
            } else {
                $restored = array_filter(CurrencySnapshots::restore($locked->id));
            }

            DB::table('currency_changes')->where('id', $locked->id)->update(['reverted_at' => now(), 'reverted_by' => $user->id]);

            return ['restored' => $restored, 'skipped' => $check['skipped']];
        });
    }
}
