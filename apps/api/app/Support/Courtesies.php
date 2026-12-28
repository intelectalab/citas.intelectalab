<?php

namespace App\Support;

use App\Models\PlatformSetting;
use App\Models\SaasModule;
use App\Models\SaaSPlan;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Courtesies
{
    public const SETTING = 'courtesies';

    public const DEFAULTS = ['max_days' => 30, 'warn_days' => 3];

    public static function config(): array
    {
        $stored = PlatformSetting::value(self::SETTING);
        $stored = is_array($stored) ? $stored : [];

        return [
            'max_days'  => max(1, min(365, (int) ($stored['max_days'] ?? self::DEFAULTS['max_days']))),
            'warn_days' => max(1, min(30, (int) ($stored['warn_days'] ?? self::DEFAULTS['warn_days']))),
        ];
    }

    public static function active(string $tenantId): Collection
    {
        return Rls::bypass(fn () => DB::table('tenant_addons')->where('tenant_id', $tenantId)->whereNotNull('courtesy_module')
            ->where('status', 'active')->where('ends_at', '>', now())->orderBy('ends_at')->orderBy('id')->get());
    }

    public static function moduleKeys(string $tenantId): array
    {
        return self::active($tenantId)->pluck('courtesy_module')->all();
    }

    public static function present(Tenant $tenant): array
    {
        $rows = self::active($tenant->id);
        $names = $rows->isEmpty() ? collect() : SaasModule::whereIn('key', $rows->pluck('courtesy_module'))->pluck('name', 'key');

        return $rows->map(fn ($row) => [
            'module'  => $row->courtesy_module,
            'name'    => (string) ($names[$row->courtesy_module] ?? $row->courtesy_module),
            'ends_on' => Carbon::parse($row->ends_at)->setTimezone($tenant->zone())->format('Y-m-d'),
        ])->values()->all();
    }

    public static function covered(Tenant $tenant, string $module): ?string
    {
        $plan = Subscriptions::latest($tenant->id)?->plan;

        return match (true) {
            $plan instanceof SaaSPlan && in_array($module, $plan->moduleKeys(), true) => 'plan',
            in_array($module, Addons::paidKeys($tenant->id), true)                    => 'addon',
            default                                                                    => null,
        };
    }

    public static function give(Tenant $tenant, SaasModule $module, int $days, ?string $note, User $by): object
    {
        $subscription = Subscriptions::latest($tenant->id);

        abort_if($module->is_core, 422, 'Ese módulo ya lo tienen todas las empresas.');
        abort_if(!$tenant->isActive() || !$subscription?->isCurrent() || Subscriptions::lockedFor($tenant), 409, 'Esta empresa no tiene un plan vigente: primero tiene que estar en prueba o al día.');

        $covered = self::covered($tenant, $module->key);
        abort_if($covered === 'plan', 409, "«{$module->name}» ya viene en su plan.");
        abort_if($covered === 'addon', 409, "«{$module->name}» ya lo tiene como complemento.");

        abort_if(!PlatformRules::get('courtesy_repeat') && Rls::bypass(fn () => DB::table('tenant_addons')->where('tenant_id', $tenant->id)->where('courtesy_module', $module->key)->where(fn ($q) => $q->where('status', '<>', 'active')->orWhere('ends_at', '<=', now()))->exists()), 409, "«{$module->name}» ya se le dio de cortesía una vez.");

        $values = [
            'id'              => (string) Str::uuid(),
            'tenant_id'       => $tenant->id,
            'courtesy_module' => $module->key,
            'quantity'        => 1,
            'monthly_price'   => 0,
            'status'          => 'active',
            'requested_by'    => $by->id,
            'since'           => now(),
            'ends_at'         => now($tenant->zone())->addDays($days)->endOfDay()->utc()->toIso8601String(),
            'note'            => $note ?: null,
            'created_at'      => now(),
            'updated_at'      => now(),
        ];

        try {
            Rls::bypass(fn () => DB::transaction(function () use ($values, $tenant, $module) {
                DB::table('tenant_addons')->where('tenant_id', $tenant->id)->where('courtesy_module', $module->key)->where('status', 'active')->where('ends_at', '<=', now())
                    ->update(['status' => 'removed', 'removed_at' => now(), 'updated_at' => now()]);
                DB::table('tenant_addons')->insert($values);
            }));
        } catch (UniqueConstraintViolationException) {
            abort(409, "«{$module->name}» ya está de cortesía. Puedes quitarla o esperar a que termine.");
        }

        self::unblock($tenant, $module->key);
        self::refresh($tenant);
        PlanBilling::notify($tenant->id, 'subscription.courtesy', "Tienes «{$module->name}» de cortesía", "Puedes usar «{$module->name}» sin costo hasta el " . self::day($tenant, $values['ends_at']) . '. Ese día se apaga solo y no se cobra nada.', "courtesy:{$values['id']}");

        return (object) $values;
    }

    public static function end(Tenant $tenant, string $module): ?object
    {
        $row = Rls::bypass(fn () => DB::table('tenant_addons')->where('tenant_id', $tenant->id)->where('courtesy_module', $module)->where('status', 'active')->first());

        if (!$row) {
            return null;
        }

        Rls::bypass(fn () => DB::table('tenant_addons')->where('id', $row->id)->update(['status' => 'removed', 'removed_at' => now(), 'removed_reason' => 'console', 'updated_at' => now()]));
        self::refresh($tenant);
        Addons::stopLost($tenant->id);

        return $row;
    }

    public static function warn(): int
    {
        $rows = Rls::bypass(fn () => DB::table('tenant_addons')->whereNotNull('courtesy_module')->where('status', 'active')->whereNull('warned_at')
            ->where('ends_at', '>', now())->where('ends_at', '<=', now()->addDays(self::config()['warn_days']))->get());
        $names = $rows->isEmpty() ? collect() : SaasModule::whereIn('key', $rows->pluck('courtesy_module'))->pluck('name', 'key');
        $sent = 0;

        foreach ($rows as $row) {
            $tenant = Tenant::find($row->tenant_id);
            $taken = Rls::bypass(fn () => DB::table('tenant_addons')->where('id', $row->id)->whereNull('warned_at')->update(['warned_at' => now(), 'updated_at' => now()]));

            if (!$taken || !$tenant || self::covered($tenant, $row->courtesy_module)) {
                continue;
            }

            $name = $names[$row->courtesy_module] ?? $row->courtesy_module;
            PlanBilling::notify($tenant->id, 'subscription.courtesy_ending', "Tu cortesía de «{$name}» está por terminar", "Puedes usar «{$name}» hasta el " . self::day($tenant, $row->ends_at) . '. Después se apaga solo, no se cobra nada y no se borra lo que guardaste.', "courtesy-end:{$row->id}");
            $sent++;
        }

        return $sent;
    }

    private static function day(Tenant $tenant, string $value): string
    {
        return Carbon::parse($value)->setTimezone($tenant->zone())->locale('es')->isoFormat('D [de] MMMM');
    }

    private static function unblock(Tenant $tenant, string $module): void
    {
        $platform = $tenant->modules_off ?? [];

        if (in_array($module, $platform, true)) {
            $tenant->update(['modules_off' => array_values(array_diff($platform, [$module]))]);
        }

        $own = TenantSetting::where('tenant_id', $tenant->id)->first()->modules_off ?? [];

        if (in_array($module, $own, true)) {
            $tenant->settings()->update(['modules_off' => array_values(array_diff($own, [$module]))]);
            $tenant->unsetRelation('settings');
        }
    }

    private static function refresh(Tenant $tenant): void
    {
        Subscriptions::forget($tenant->id);
        $tenant->forgetModules();
    }
}
