<?php

use App\Models\Subscription;
use App\Models\User;
use App\Support\Addons;
use App\Support\Cancellations;
use App\Support\PlanBilling;
use App\Support\Subscriptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function cdpSub(string $tenantId): Subscription
{
    Subscriptions::forget($tenantId);

    return Subscriptions::latest($tenantId);
}

function cdpTenant(string $tenantId): \App\Models\Tenant
{
    Subscriptions::forget($tenantId);

    return \App\Models\Tenant::find($tenantId);
}

function cdpPaid(object $co, int $daysLeft = 15, string $cycle = 'monthly'): Subscription
{
    $sub = cdpSub($co->tenant->id);
    $sub->update([
        'status' => 'active', 'trial_ends_at' => null, 'billing_cycle' => $cycle,
        'starts_at' => now()->subDays(30 - $daysLeft), 'ends_at' => now()->addDays($daysLeft),
        'external_provider' => 'simulated', 'external_subscription_id' => 'sim_card',
        'card_status' => 'authorized', 'card_brand' => 'visa', 'card_last4' => '4242', 'card_authorized_at' => now(),
    ]);

    return cdpSub($co->tenant->id);
}

function cdpAddon(string $code): object
{
    DB::table('saas_addons')->where('code', $code)->update(['status' => 'active']);

    return DB::table('saas_addons')->where('code', $code)->first();
}

function cdpBranches(object $co, int $extra): void
{
    for ($i = 0; $i < $extra; $i++) {
        DB::table('branches')->insert(array_intersect_key((array) DB::table('branches')->where('id', $co->branch->id)->first(), array_flip(['company_id', 'timezone'])) + [
            'id' => (string) Str::uuid(), 'tenant_id' => $co->tenant->id, 'name' => "Sede extra {$i}", 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}

function cdpPlatform(): User
{
    return User::forceCreate([
        'id' => (string) Str::uuid(),
        'first_name' => 'Ana', 'last_name' => 'Consola', 'email' => 'cdp.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
}

describe('subir de plan', function () {
    it('con complementos: los conserva, su límite se suma al plan nuevo y el próximo cobro los incluye', function () {
        $usuario = cdpAddon('usuario-adicional');
        $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
        cdpPaid($co, 20);
        $this->as($co->owner)->postJson('/api/billing/addons', ['addon_id' => $usuario->id, 'quantity' => 2])->assertOk();
        expect(cdpTenant($co->tenant->id)->planLimits()['users'])->toBe(7);

        $preview = $this->as($co->owner)->postJson('/api/billing/plan/preview', ['plan_id' => self::PLAN_PROFESIONAL, 'billing_cycle' => 'monthly'])->assertOk()->json();
        expect($preview['kind'])->toBe('upgrade')->and($preview['blocked'])->toBeFalse()->and($preview['modules_off'])->toBe([]);

        $this->as($co->owner)->postJson('/api/billing/plan', ['plan_id' => self::PLAN_PROFESIONAL, 'billing_cycle' => 'monthly'])->assertOk();

        $sub = cdpSub($co->tenant->id);
        expect($sub->plan_id)->toBe(self::PLAN_PROFESIONAL)
            ->and(Addons::active($co->tenant->id)->first()->quantity)->toBe(2)
            ->and(cdpTenant($co->tenant->id)->planLimits()['users'])->toBe(20 + 2)
            ->and(Cancellations::chargeFor($sub, $sub->plan, 'monthly'))->toBe(299.0 + 2 * (float) $usuario->monthly_price);
    });
});

describe('bajar de plan', function () {
    it('un complemento que cubre lo que se usa evita el bloqueo y su módulo no figura entre los que se apagan', function () {
        $sede = cdpAddon('sede-adicional');
        $co = $this->company(['plan' => self::PLAN_PROFESIONAL]);
        cdpPaid($co, 20);
        cdpBranches($co, 2);

        $sin = $this->as($co->owner)->postJson('/api/billing/plan/preview', ['plan_id' => self::PLAN_ESENCIAL, 'billing_cycle' => 'monthly'])->assertOk()->json();
        expect($sin['blocked'])->toBeTrue()
            ->and(collect($sin['exceeded'])->firstWhere('key', 'branches'))->toMatchArray(['used' => 3, 'limit' => 1])
            ->and(collect($sin['modules_off'])->pluck('key')->all())->toContain('multi_branch');

        $this->as($co->owner)->postJson('/api/billing/addons', ['addon_id' => $sede->id, 'quantity' => 2])->assertOk();

        $con = $this->as($co->owner)->postJson('/api/billing/plan/preview', ['plan_id' => self::PLAN_ESENCIAL, 'billing_cycle' => 'monthly'])->assertOk()->json();
        expect($con['blocked'])->toBeFalse()
            ->and($con['kind'])->toBe('scheduled')
            ->and(collect($con['modules_off'])->pluck('key')->all())->not->toContain('multi_branch')->toContain('inventory');

        $this->as($co->owner)->postJson('/api/billing/plan', ['plan_id' => self::PLAN_ESENCIAL, 'billing_cycle' => 'monthly'])->assertOk();
        expect(cdpSub($co->tenant->id)->pending_plan_id)->toBe(self::PLAN_ESENCIAL);
    });

    it('al cobrar la renovación pasa al plan nuevo, apaga sus módulos y no borra los datos', function () {
        $co = $this->company(['plan' => self::PLAN_PROFESIONAL]);
        cdpPaid($co, 2);
        $customers = DB::table('customers')->where('tenant_id', $co->tenant->id)->count();
        $products = DB::table('products')->where('tenant_id', $co->tenant->id)->count();
        expect(cdpTenant($co->tenant->id)->hasModule('inventory'))->toBeTrue();

        $this->as($co->owner)->postJson('/api/billing/plan', ['plan_id' => self::PLAN_ESENCIAL, 'billing_cycle' => 'monthly'])->assertOk();
        expect(cdpSub($co->tenant->id)->plan_id)->toBe(self::PLAN_PROFESIONAL);

        $result = PlanBilling::chargeSaved(cdpSub($co->tenant->id));
        expect($result['ok'] ?? false)->toBeTrue();

        $sub = cdpSub($co->tenant->id);
        $tenant = cdpTenant($co->tenant->id);
        expect($sub->plan_id)->toBe(self::PLAN_ESENCIAL)
            ->and($sub->pending_plan_id)->toBeNull()
            ->and($tenant->hasModule('inventory'))->toBeFalse()
            ->and(DB::table('customers')->where('tenant_id', $co->tenant->id)->count())->toBe($customers)
            ->and(DB::table('products')->where('tenant_id', $co->tenant->id)->count())->toBe($products)
            ->and((float) DB::table('subscription_invoices')->where('tenant_id', $co->tenant->id)->orderByDesc('created_at')->value('amount'))->toBe(149.0);
    });
});

describe('cambiar el ciclo', function () {
    it('pasar de anual a mensual queda para el próximo periodo, sin cobrar hoy', function () {
        $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
        $sub = cdpPaid($co, 200, 'yearly');
        $sub->update(['starts_at' => now()->subDays(165)]);

        $preview = $this->as($co->owner)->postJson('/api/billing/plan/preview', ['plan_id' => self::PLAN_ESENCIAL, 'billing_cycle' => 'monthly'])->assertOk()->json();
        expect($preview['kind'])->toBe('scheduled')
            ->and((float) $preview['today'])->toBe(0.0)
            ->and((float) $preview['next_charge']['amount'])->toBe(149.0);

        $this->as($co->owner)->postJson('/api/billing/plan', ['plan_id' => self::PLAN_ESENCIAL, 'billing_cycle' => 'monthly'])->assertOk();
        $after = cdpSub($co->tenant->id);
        expect($after->billing_cycle)->toBe('yearly')
            ->and($after->pending_billing_cycle)->toBe('monthly')
            ->and(DB::table('subscription_invoices')->where('tenant_id', $co->tenant->id)->count())->toBe(0);
    });

    it('pasar de mensual a anual con tarjeta cobra hoy el año menos lo que quedaba del mes, con complementos incluidos', function () {
        $wa = cdpAddon('whatsapp-500');
        $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
        cdpPaid($co, 15);
        $this->as($co->owner)->postJson('/api/billing/addons', ['addon_id' => $wa->id])->assertOk();

        $preview = $this->as($co->owner)->postJson('/api/billing/plan/preview', ['plan_id' => self::PLAN_ESENCIAL, 'billing_cycle' => 'yearly'])->assertOk()->json();
        expect($preview['kind'])->toBe('yearly_now')
            ->and($preview['immediate'])->toBeTrue()
            ->and((float) $preview['credit']['amount'])->toBeGreaterThan(0.0)
            ->and((float) $preview['today'])->toBeLessThan((float) $preview['next_charge']['amount']);

        $this->as($co->owner)->postJson('/api/billing/plan', ['plan_id' => self::PLAN_ESENCIAL, 'billing_cycle' => 'yearly'])->assertOk();

        $after = cdpSub($co->tenant->id);
        expect($after->billing_cycle)->toBe('yearly')
            ->and($after->ends_at->gt(now()->addMonths(11)))->toBeTrue()
            ->and(Addons::active($co->tenant->id)->first()?->addon_id)->toBe($wa->id);
    });
});

describe('editar un plan desde la consola', function () {
    it('quitar un módulo y cambiar el precio no rompe a las empresas que lo usan ni borra sus datos', function () {
        $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
        cdpPaid($co, 15);
        $plan = DB::table('saas_plans')->where('id', self::PLAN_ESENCIAL)->first();
        $modules = json_decode($plan->modules, true);
        expect(cdpTenant($co->tenant->id)->hasModule('packages'))->toBeTrue();
        $this->as($co->owner)->getJson('/api/packages')->assertOk();
        $customers = DB::table('customers')->where('tenant_id', $co->tenant->id)->count();

        $sinPresupuestos = $modules;
        $sinPresupuestos['loyalty'] = array_values(array_diff($modules['loyalty'], ['packages']));
        $admin = cdpPlatform();
        $this->as($admin)->putJson('/api/saas-plans/' . self::PLAN_ESENCIAL, ['modules' => $sinPresupuestos, 'price_monthly' => 169])->assertStatus(409)->assertJsonPath('code', 'PLAN_MODULE_AFFECTS')->assertJsonPath('affected', 1);
        $this->as($admin)->putJson('/api/saas-plans/' . self::PLAN_ESENCIAL, ['modules' => $sinPresupuestos, 'price_monthly' => 169, 'confirm_modules' => true])->assertOk();
        $this->app['auth']->forgetGuards();

        $tenant = cdpTenant($co->tenant->id);
        expect(Subscriptions::state($tenant)['state'])->toBe('active')
            ->and($tenant->hasModule('packages'))->toBeFalse()
            ->and($tenant->hasModule('agenda'))->toBeTrue()
            ->and(DB::table('customers')->where('tenant_id', $co->tenant->id)->count())->toBe($customers);
        $this->as($co->owner)->getJson('/api/user')->assertOk();
        $this->as($co->owner)->getJson('/api/packages')->assertStatus(403)->assertJsonPath('code', 'MODULE_DISABLED');
        $this->as($co->owner)->getJson('/api/appointments')->assertOk();
        expect(cdpSub($co->tenant->id)->ends_at->isFuture())->toBeTrue();

        $this->as($admin)->putJson('/api/saas-plans/' . self::PLAN_ESENCIAL, ['modules' => $modules])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->as($co->owner)->getJson('/api/packages')->assertOk();
    });
});
