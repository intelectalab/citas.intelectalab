<?php

use App\Models\SaaSPlan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Addons;
use App\Support\PlanTransfers;
use App\Support\Subscriptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

const PDT_INDIVIDUAL = '44444444-4444-4444-4444-444444444444';

function pdtSub(string $tenantId): Subscription
{
    Subscriptions::forget($tenantId);

    return Subscriptions::latest($tenantId);
}

function pdtTenant(string $tenantId): Tenant
{
    Subscriptions::forget($tenantId);

    return Tenant::find($tenantId);
}

function pdtPaid(object $co, int $daysLeft = 15, bool $card = false): Subscription
{
    pdtSub($co->tenant->id)->update([
        'status' => 'active', 'trial_ends_at' => null, 'billing_cycle' => 'monthly',
        'starts_at' => now()->subDays(30 - $daysLeft), 'ends_at' => now()->addDays($daysLeft),
    ] + ($card ? ['external_provider' => 'simulated', 'external_subscription_id' => 'sim_card', 'card_status' => 'authorized', 'card_brand' => 'visa', 'card_last4' => '4242', 'card_authorized_at' => now()] : []));

    return pdtSub($co->tenant->id);
}

function pdtTransfers(): void
{
    PlanTransfers::save(['enabled' => true, 'review_text' => '1 día hábil', 'accounts' => [['id' => 'bcp', 'type' => 'bank', 'bank' => 'BCP', 'holder' => 'Plataforma', 'account_number' => '123', 'currency' => 'PEN']]]);
}

function pdtPlatform(): User
{
    return User::forceCreate([
        'id' => (string) Str::uuid(),
        'first_name' => 'Ana', 'last_name' => 'Consola', 'email' => 'pdt.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
}

function pdtOn(): void
{
    DB::table('saas_addons')->whereIn('code', ['encuestas', 'recepcionista-ia'])->update(['status' => 'active']);
}

function pdtModules(string $planId): array
{
    return SaaSPlan::find($planId)->moduleKeys();
}

describe('encuestas e IA según el plan, como en el kit', function () {
    it('la base nueva trae Encuestas desde Esencial e IA solo en Empresarial', function () {
        expect(pdtModules(PDT_INDIVIDUAL))->not->toContain('surveys')->not->toContain('ai_assistant')
            ->and(pdtModules(self::PLAN_ESENCIAL))->toContain('surveys')->not->toContain('ai_assistant')
            ->and(pdtModules(self::PLAN_PROFESIONAL))->toContain('surveys')->not->toContain('ai_assistant')
            ->and(pdtModules(self::PLAN_EMPRESARIAL))->toContain('surveys')->toContain('ai_assistant');
    });

    it('existen los complementos de IA a S/ 99 y de Encuestas a S/ 19, apagados como los demás hasta que la plataforma los encienda', function () {
        $ia = DB::table('saas_addons')->where('code', 'recepcionista-ia')->first();
        $encuestas = DB::table('saas_addons')->where('code', 'encuestas')->first();

        expect($ia->module_key)->toBe('ai_assistant')->and((float) $ia->monthly_price)->toBe(99.0)->and($ia->status)->toBe('inactive')
            ->and($encuestas->module_key)->toBe('surveys')->and((float) $encuestas->monthly_price)->toBe(19.0);
    });

    it('en Individual se pueden sumar Encuestas e IA como complementos y se encienden', function () {
        pdtOn();
        $co = $this->company(['plan' => PDT_INDIVIDUAL]);
        expect(pdtTenant($co->tenant->id)->hasModule('surveys'))->toBeFalse();

        $available = collect($this->as($co->owner)->getJson('/api/billing')->assertOk()->json('billing.addons.available'))->pluck('name')->all();
        expect($available)->toContain('Encuestas y reseñas')->toContain('Recepcionista con IA por WhatsApp');

        pdtPaid($co, 20, true);
        $encuestas = DB::table('saas_addons')->where('code', 'encuestas')->value('id');
        $this->as($co->owner)->postJson('/api/billing/addons', ['addon_id' => $encuestas])->assertOk();

        expect(pdtTenant($co->tenant->id)->hasModule('surveys'))->toBeTrue()
            ->and(pdtTenant($co->tenant->id)->hasModule('ai_assistant'))->toBeFalse();
    });

    it('no deja comprar un complemento que el plan ya incluye y no lo muestra', function () {
        pdtOn();
        $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
        $encuestas = DB::table('saas_addons')->where('code', 'encuestas')->value('id');

        $this->as($co->owner)->postJson('/api/billing/addons/preview', ['addon_id' => $encuestas, 'quantity' => 1])
            ->assertOk()->assertJsonPath('blocked', true);

        $available = collect($this->as($co->owner)->getJson('/api/billing')->json('billing.addons.available'))->pluck('name')->all();
        expect($available)->not->toContain('Encuestas y reseñas')->toContain('Recepcionista con IA por WhatsApp');
    });

    it('la migración no le quita la IA a una empresa de Esencial que ya la usaba: se la deja como complemento sin costo', function () {
        $usa = $this->company(['plan' => self::PLAN_ESENCIAL]);
        $noUsa = $this->company(['plan' => self::PLAN_ESENCIAL]);
        $plan = SaaSPlan::find(self::PLAN_ESENCIAL);
        $modules = $plan->modules;
        $modules['marketing'] = ['surveys', 'ai_assistant'];
        $plan->update(['modules' => $modules]);
        $settings = $usa->tenant->settings ?? new \App\Models\TenantSetting(['tenant_id' => $usa->tenant->id]);
        $settings->rules = array_merge($settings->rules ?? [], ['assistant.enabled' => true]);
        $settings->save();

        $migration = require database_path('migrations/2026_12_02_000801_encuestas_e_ia_segun_el_plan.php');
        $migration->up();

        $ia = DB::table('saas_addons')->where('code', 'recepcionista-ia')->value('id');
        $row = DB::table('tenant_addons')->where('tenant_id', $usa->tenant->id)->where('addon_id', $ia)->first();

        expect(pdtModules(self::PLAN_ESENCIAL))->not->toContain('ai_assistant')->toContain('surveys')
            ->and($row)->not->toBeNull()
            ->and((float) $row->monthly_price)->toBe(0.0)
            ->and(pdtTenant($usa->tenant->id)->hasModule('ai_assistant'))->toBeTrue()
            ->and(pdtTenant($noUsa->tenant->id)->hasModule('ai_assistant'))->toBeFalse()
            ->and(Addons::total($usa->tenant->id, 'monthly'))->toBe(0.0);
    });
});

describe('bajar de plan solo se frena por usuarios, sedes o profesionales', function () {
    it('las citas del mes ya no bloquean bajar de plan; solo avisan', function () {
        $co = $this->company(['plan' => self::PLAN_PROFESIONAL]);
        DB::table('saas_plans')->where('id', self::PLAN_ESENCIAL)->update(['limits' => json_encode(['users' => 5, 'branches' => 1, 'professionals' => 5, 'appointments_month' => 0, 'whatsapp_month' => 300])]);
        $pro = $this->professional($co);
        $this->book($co, $this->customer($co->tenant), $this->service($co->tenant), $pro, $this->at($co->tenant))->assertSuccessful();
        DB::table('appointments')->where('tenant_id', $co->tenant->id)->update(['starts_at' => now(), 'ends_at' => now()->addHour()]);
        expect(pdtTenant($co->tenant->id)->usage()['appointments_month'])->toBeGreaterThan(0);

        $preview = $this->as($co->owner)->postJson('/api/billing/plan/preview', ['plan_id' => self::PLAN_ESENCIAL, 'billing_cycle' => 'monthly'])->assertOk()->json();

        expect($preview['blocked'])->toBeFalse()
            ->and(collect($preview['exceeded'])->pluck('key')->all())->not->toContain('appointments_month')
            ->and(implode(' ', $preview['warnings']))->toContain('citas');

        $this->as($co->owner)->postJson('/api/billing/plan', ['plan_id' => self::PLAN_ESENCIAL, 'billing_cycle' => 'monthly'])->assertOk();
        $after = pdtSub($co->tenant->id);
        expect($after->pending_plan_id ?? $after->plan_id)->toBe(self::PLAN_ESENCIAL);
    });

    it('las sedes activas de más sí siguen bloqueando', function () {
        $co = $this->company(['plan' => self::PLAN_PROFESIONAL]);
        DB::table('branches')->insert(array_intersect_key((array) DB::table('branches')->where('id', $co->branch->id)->first(), array_flip(['company_id', 'timezone'])) + [
            'id' => (string) Str::uuid(), 'tenant_id' => $co->tenant->id, 'name' => 'Sede extra', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $preview = $this->as($co->owner)->postJson('/api/billing/plan/preview', ['plan_id' => self::PLAN_ESENCIAL, 'billing_cycle' => 'monthly'])->assertOk()->json();
        expect($preview['blocked'])->toBeTrue()->and(collect($preview['exceeded'])->pluck('key')->all())->toContain('branches');
    });
});

describe('pasar hoy al pago anual por transferencia', function () {
    beforeEach(function () {
        pdtTransfers();
        $this->voucher = 'data:image/png;base64,' . base64_encode("\x89PNG\r\n\x1a\n" . 'imagen');
    });

    it('sin tarjeta, la vista previa ofrece pagar por transferencia el año menos lo que queda del mes', function () {
        $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
        pdtPaid($co, 15);

        $preview = $this->as($co->owner)->postJson('/api/billing/plan/preview', ['plan_id' => self::PLAN_ESENCIAL, 'billing_cycle' => 'yearly'])->assertOk()->json();

        expect($preview['kind'])->toBe('yearly_now')
            ->and($preview['immediate'])->toBeFalse()
            ->and($preview['transfer']['intent'])->toBe('yearly_now')
            ->and((float) $preview['transfer']['amount'])->toBe((float) $preview['credit']['total'])
            ->and((float) $preview['transfer']['amount'])->toBeLessThan(1490.0)
            ->and($preview['message'])->toContain('transferencia');
    });

    it('envía el comprobante con el monto con descuento y, al aprobarlo, el año empieza ese día', function () {
        $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
        $sub = pdtPaid($co, 15);
        $preview = $this->as($co->owner)->postJson('/api/billing/plan/preview', ['plan_id' => self::PLAN_ESENCIAL, 'billing_cycle' => 'yearly'])->json();

        $this->as($co->owner)->postJson('/api/billing/transfer', ['plan_id' => self::PLAN_ESENCIAL, 'billing_cycle' => 'yearly', 'intent' => 'yearly_now', 'method_id' => 'bcp', 'operation_number' => '777', 'paid_on' => now()->toDateString(), 'voucher' => $this->voucher])
            ->assertOk();

        $row = DB::table('plan_payments')->where('subscription_id', $sub->id)->where('kind', 'transfer')->first();
        expect($row->intent)->toBe('yearly_now')->and((float) $row->amount)->toBe((float) $preview['transfer']['amount']);

        PlanTransfers::approve($row->id, pdtPlatform());

        $after = pdtSub($co->tenant->id);
        expect($after->billing_cycle)->toBe('yearly')
            ->and($after->ends_at->gt(now()->addMonths(11)))->toBeTrue()
            ->and($after->ends_at->lt(now()->addYear()->addDay()))->toBeTrue()
            ->and(DB::table('subscription_invoices')->where('tenant_id', $co->tenant->id)->where('billing_reason', 'cycle_change')->value('amount'))->toEqual($row->amount);
    });

    it('sin la opción, la transferencia del plan anual sigue cobrando el año completo desde el próximo periodo', function () {
        $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
        $sub = pdtPaid($co, 15);

        $this->as($co->owner)->postJson('/api/billing/transfer', ['plan_id' => self::PLAN_ESENCIAL, 'billing_cycle' => 'yearly', 'method_id' => 'bcp', 'operation_number' => '778', 'paid_on' => now()->toDateString(), 'voucher' => $this->voucher])
            ->assertOk();

        $row = DB::table('plan_payments')->where('subscription_id', $sub->id)->where('kind', 'transfer')->first();
        expect($row->intent)->toBeNull()->and((float) $row->amount)->toBe(1490.0);
    });

    it('con tarjeta guardada no ofrece la transferencia porque el cambio ya es inmediato', function () {
        $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
        pdtPaid($co, 15, true);

        $preview = $this->as($co->owner)->postJson('/api/billing/plan/preview', ['plan_id' => self::PLAN_ESENCIAL, 'billing_cycle' => 'yearly'])->json();
        expect($preview['immediate'])->toBeTrue()->and($preview['transfer'])->toBeNull();
    });
});
