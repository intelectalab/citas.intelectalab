<?php

use App\Models\Subscription;
use App\Support\Addons;
use App\Support\Messaging;
use App\Support\MessageWallet;
use App\Support\PlanBilling;
use App\Support\Subscriptions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__ . '/helpers.php';

const CRE_INDIVIDUAL = '44444444-4444-4444-4444-444444444444';

function creSub(string $tenantId): Subscription
{
    Subscriptions::forget($tenantId);

    return Subscriptions::latest($tenantId);
}

function crePaid(object $co, int $days = 15): void
{
    creSub($co->tenant->id)->update([
        'status' => 'active', 'trial_ends_at' => null, 'starts_at' => now()->subDays(30 - $days), 'ends_at' => now()->addDays($days), 'billing_cycle' => 'monthly',
        'external_provider' => 'simulated', 'external_subscription_id' => 'sim_card', 'card_status' => 'authorized', 'card_brand' => 'visa', 'card_last4' => '4242', 'card_authorized_at' => now(),
    ]);
    Subscriptions::forget($co->tenant->id);
}

function creTrial(object $co): void
{
    creSub($co->tenant->id)->update(['status' => 'trialing', 'trial_ends_at' => now()->addDays(10), 'ends_at' => now()->addDays(10), 'billing_cycle' => 'monthly']);
    Subscriptions::forget($co->tenant->id);
}

function creAddon(string $code = 'crece'): object
{
    DB::table('saas_addons')->where('code', $code)->update(['status' => 'active']);

    return DB::table('saas_addons')->where('code', $code)->first();
}

function creCampaign(string $tenantId): string
{
    $id = (string) Str::uuid();
    DB::table('marketing_campaigns')->insert(['id' => $id, 'tenant_id' => $tenantId, 'name' => 'Vuelve', 'channel' => 'email', 'status' => 'scheduled', 'scheduled_at' => now()->addMinutes(5)]);

    return $id;
}

function creRule(string $tenantId): string
{
    $id = (string) Str::uuid();
    DB::table('automation_rules')->insert(['id' => $id, 'tenant_id' => $tenantId, 'name' => 'Cumpleaños', 'trigger_event' => 'birthday', 'channel' => 'email', 'body' => 'Feliz día de mi parte', 'is_active' => true, 'enabled_at' => now()]);

    return $id;
}

it('Esencial con el complemento usa campañas y automatizaciones; sin él la API lo dice', function () {
    $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
    crePaid($co);
    $this->as($co->owner)->getJson('/api/campaigns')->assertForbidden()->assertJsonPath('code', 'MODULE_DISABLED');
    $addon = creAddon();
    $this->as($co->owner)->postJson('/api/billing/addons', ['addon_id' => $addon->id, 'quantity' => 1])->assertOk();

    $tenant = saldoFresh($co->tenant->id);
    expect($tenant->hasModule('marketing'))->toBeTrue()->and($tenant->hasModule('automations'))->toBeTrue()
        ->and(Subscriptions::charge(creSub($tenant->id)))->toBe(198.0)
        ->and(MessageWallet::includedLimit($tenant))->toBe(500);
    $this->as($co->owner)->getJson('/api/campaigns')->assertOk();
    $this->as($co->owner)->getJson('/api/automations')->assertOk();
});

it('al subir a Profesional el complemento se retira y el siguiente cobro es solo el plan', function () {
    $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
    crePaid($co);
    $addon = creAddon();
    Addons::contract(creSub($co->tenant->id), $addon->id, 1, $co->owner);
    $campaign = creCampaign($co->tenant->id);
    $rule = creRule($co->tenant->id);
    $this->as($co->owner)->postJson('/api/billing/plan', ['plan_id' => self::PLAN_PROFESIONAL, 'billing_cycle' => 'monthly'])->assertOk();

    $row = DB::table('tenant_addons')->where('tenant_id', $co->tenant->id)->first();
    expect($row->status)->toBe('removed')->and($row->removed_reason)->toBe('included')
        ->and(creSub($co->tenant->id)->plan_id)->toBe(self::PLAN_PROFESIONAL)
        ->and(Subscriptions::charge(creSub($co->tenant->id)))->toBe(299.0)
        ->and(DB::table('marketing_campaigns')->where('id', $campaign)->value('status'))->toBe('scheduled')
        ->and((bool) DB::table('automation_rules')->where('id', $rule)->value('is_active'))->toBeTrue();
});

it('un plan que trae solo campañas no cuenta el complemento como incluido', function () {
    $plan = DB::table('saas_plans')->where('id', self::PLAN_ESENCIAL)->first();
    $modules = json_decode($plan->modules, true);
    $modules['marketing'][] = 'marketing';
    DB::table('saas_plans')->where('id', $plan->id)->update(['modules' => json_encode($modules)]);
    $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
    crePaid($co);
    $addon = creAddon();
    $sub = creSub($co->tenant->id);
    expect(Addons::included($addon, $sub->plan))->toBeFalse();
    Addons::contract($sub, $addon->id, 1, $co->owner);
    expect(Addons::includedBy($co->tenant->id, $sub->plan))->toHaveCount(0)
        ->and(Addons::total($co->tenant->id, 'monthly', $sub->plan))->toBe(49.0)
        ->and(Addons::total($co->tenant->id, 'yearly', $sub->plan))->toBe(490.0);
});

it('al terminar el periodo no sale la campaña programada, los recordatorios siguen y al volver las automatizaciones están apagadas con su texto', function () {
    saldoOn();
    $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
    $id = $co->tenant->id;
    crePaid($co);
    $addon = creAddon();
    Addons::contract(creSub($id), $addon->id, 1, $co->owner);
    $campaign = creCampaign($id);
    $rule = creRule($id);
    saldoPlanEmails(self::PLAN_ESENCIAL, 0);
    saldoCredit($id, '5');
    MessageWallet::reserve(saldoFresh($id), 'email', 'marketing', 10, ['campaign_id' => $campaign]);
    expect((string) saldoWallet($id)->reserved)->toBe('0.2000');

    $this->as($co->owner)->deleteJson("/api/billing/addons/{$addon->id}")->assertOk();
    expect(saldoFresh($id)->hasModule('marketing'))->toBeTrue()->and(DB::table('marketing_campaigns')->where('id', $campaign)->value('status'))->toBe('scheduled');
    DB::table('tenant_addons')->where('tenant_id', $id)->update(['ends_at' => now()->subMinute()]);
    expect(Addons::expireDue())->toBe(1);

    $saved = DB::table('automation_rules')->where('id', $rule)->first();
    expect(DB::table('marketing_campaigns')->where('id', $campaign)->value('status'))->toBe('cancelled')
        ->and((bool) $saved->is_active)->toBeFalse()->and($saved->enabled_at)->toBeNull()->and($saved->body)->toBe('Feliz día de mi parte')
        ->and((string) saldoWallet($id)->reserved)->toBe('0.0000')->and((string) saldoWallet($id)->balance)->toBe('5.0000')
        ->and(MessageWallet::includedLimit(saldoFresh($id)))->toBe(0);
    saldoCuadra($id);

    $this->travel(10)->minutes();
    $this->artisan('messages:send')->assertSuccessful();
    expect(DB::table('marketing_campaigns')->where('id', $campaign)->value('status'))->toBe('cancelled');

    $clienta = $this->customer($co->tenant, 'Lucía', 'Paredes');
    $clienta->update(['email' => 'lucia@correo.test']);
    $recordatorio = Messaging::store(saldoFresh($id), ['kind' => 'reminder', 'customer' => $clienta->fresh(), 'subject' => 'Recordatorio de tu cita', 'body' => '<p>Te esperamos.</p>', 'dedupe_key' => 'prueba:' . Str::random(6), 'user' => null]);
    expect($recordatorio)->not->toBeNull()->and(DB::table('messages')->where('tenant_id', $id)->where('kind', 'reminder')->count())->toBe(1);

    Addons::contract(creSub($id), $addon->id, 1, $co->owner);
    expect(saldoFresh($id)->hasModule('automations'))->toBeTrue()
        ->and((bool) DB::table('automation_rules')->where('id', $rule)->value('is_active'))->toBeFalse();
});

it('al bajar de plan avisa lo que pierde y permite sumar el complemento en el mismo paso, que se cobra con el plan nuevo', function () {
    $co = $this->company(['plan' => self::PLAN_PROFESIONAL]);
    $id = $co->tenant->id;
    crePaid($co);
    $addon = creAddon();
    $rule = creRule($id);
    $body = ['plan_id' => self::PLAN_ESENCIAL, 'billing_cycle' => 'monthly'];
    $preview = $this->as($co->owner)->postJson('/api/billing/plan/preview', $body)->assertOk()->json();
    expect($preview['kind'])->toBe('scheduled')->and($preview['addon_offers'][0]['id'])->toBe($addon->id)->and((float) $preview['addon_offers'][0]['price'])->toBe(49.0)
        ->and(implode(' ', $preview['warnings']))->toContain('se detienen las automatizaciones');

    $this->as($co->owner)->postJson('/api/billing/plan', $body + ['addons' => [creAddon('encuestas')->id]])->assertStatus(422);
    $this->as($co->owner)->postJson('/api/billing/plan', $body + ['addons' => [$addon->id]])->assertOk();
    $sub = creSub($id);
    $esencial = \App\Models\SaaSPlan::find(self::PLAN_ESENCIAL);
    expect(DB::table('tenant_addons')->where('tenant_id', $id)->value('status'))->toBe('pending')
        ->and(Subscriptions::charge($sub, $esencial, 'monthly'))->toBe(198.0)
        ->and(Subscriptions::charge($sub))->toBe(299.0);

    $sub->update(['plan_id' => self::PLAN_ESENCIAL, 'pending_plan_id' => null, 'pending_billing_cycle' => null]);
    expect(DB::table('tenant_addons')->where('tenant_id', $id)->value('status'))->toBe('active')
        ->and(saldoFresh($id)->hasModule('marketing'))->toBeTrue()
        ->and((bool) DB::table('automation_rules')->where('id', $rule)->value('is_active'))->toBeTrue()
        ->and(Subscriptions::charge(creSub($id)))->toBe(198.0);
});

it('anular el cambio de plan quita el complemento que esperaba, y bajar sin él detiene todo', function () {
    $co = $this->company(['plan' => self::PLAN_PROFESIONAL]);
    $id = $co->tenant->id;
    crePaid($co);
    $addon = creAddon();
    $rule = creRule($id);
    $campaign = creCampaign($id);
    $body = ['plan_id' => self::PLAN_ESENCIAL, 'billing_cycle' => 'monthly'];
    $this->as($co->owner)->postJson('/api/billing/plan', $body + ['addons' => [$addon->id]])->assertOk();
    $this->as($co->owner)->postJson('/api/billing/plan/cancel')->assertOk();
    expect(DB::table('tenant_addons')->where('tenant_id', $id)->value('status'))->toBe('removed');
    $this->as($co->owner)->postJson('/api/billing/plan', $body)->assertOk();
    creSub($id)->update(['plan_id' => self::PLAN_ESENCIAL, 'pending_plan_id' => null]);
    expect((bool) DB::table('automation_rules')->where('id', $rule)->value('is_active'))->toBeFalse()
        ->and(DB::table('marketing_campaigns')->where('id', $campaign)->value('status'))->toBe('cancelled');
});

it('durante la prueba se suma sin costo al bajar de plan', function () {
    $co = $this->company(['plan' => self::PLAN_PROFESIONAL]);
    creTrial($co);
    $addon = creAddon();
    $rule = creRule($co->tenant->id);
    $this->as($co->owner)->postJson('/api/billing/plan', ['plan_id' => self::PLAN_ESENCIAL, 'billing_cycle' => 'monthly', 'addons' => [$addon->id]])->assertOk();
    expect(saldoFresh($co->tenant->id)->hasModule('automations'))->toBeTrue()
        ->and((bool) DB::table('automation_rules')->where('id', $rule)->value('is_active'))->toBeTrue()
        ->and(DB::table('plan_payments')->count())->toBe(0);
});

it('la consola elige varios módulos y no deja activar el paquete de WhatsApp', function () {
    $admin = saldoAdmin();
    $datos = ['name' => 'Combo', 'monthly_price' => 30, 'max_quantity' => 1, 'status' => 'active'];
    $this->as($admin)->postJson('/api/admin/addons', $datos + ['module_keys' => ['marketing', 'no-existe']])->assertStatus(422);
    $this->as($admin)->postJson('/api/admin/addons', $datos + ['module_keys' => ['marketing', 'loyalty']])->assertCreated()->assertJsonPath('module_keys', ['marketing', 'loyalty'])->assertJsonPath('module_key', null);
    $this->as($admin)->postJson('/api/admin/addons', $datos + ['name' => 'Uno', 'module_keys' => ['loyalty']])->assertCreated()->assertJsonPath('module_key', 'loyalty');
    $wa = DB::table('saas_addons')->where('code', 'whatsapp-500')->first();
    $this->as($admin)->putJson("/api/admin/addons/{$wa->id}", ['name' => $wa->name, 'code' => $wa->code, 'monthly_price' => 29, 'max_quantity' => 10, 'status' => 'active', 'limit_key' => 'whatsapp_month', 'limit_amount' => 500])->assertStatus(422)->assertJsonValidationErrors('status');
});

it('quien tenía el paquete de WhatsApp lo conserva hasta el fin de su periodo y recibe un aviso', function () {
    $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
    crePaid($co);
    Addons::contract(creSub($co->tenant->id), creAddon('whatsapp-500')->id, 1, $co->owner);
    DB::table('saas_addons')->where('code', 'whatsapp-500')->update(['status' => 'inactive']);
    expect(Addons::retire())->toBe(1)->and(Addons::retire())->toBe(0);
    $row = DB::table('tenant_addons')->where('tenant_id', $co->tenant->id)->first();
    expect($row->status)->toBe('active')->and($row->ends_at)->not->toBeNull()
        ->and(Subscriptions::charge(creSub($co->tenant->id)))->toBe(149.0)
        ->and(DB::table('user_notifications')->where('type', 'subscription.addon_retired')->count())->toBe(1);
    $this->as($co->owner)->postJson("/api/billing/addons/{$row->addon_id}/keep")->assertStatus(422);
});

it('muestra todos los planes juntos y pide confirmar cuántos negocios pierden una herramienta', function () {
    $admin = saldoAdmin();
    $con = $this->company(['plan' => self::PLAN_ESENCIAL]);
    $sin = $this->company(['plan' => self::PLAN_ESENCIAL]);
    crePaid($con);
    crePaid($sin);
    $this->as($con->owner)->getJson('/api/admin/plan-modules')->assertForbidden();
    $vista = $this->as($admin)->getJson('/api/admin/plan-modules')->assertOk()->json();
    $plan = collect($vista['plans'])->firstWhere('id', self::PLAN_ESENCIAL);
    expect($plan['tenants'])->toBe(2)->and($plan['modules'])->toContain('packages')
        ->and(collect($vista['modules'])->firstWhere('key', 'marketing')['addons'])->toBe(['Campañas y automatizaciones'])
        ->and(collect($vista['modules'])->pluck('key'))->not->toContain('agenda');

    $cambio = ['plan_id' => self::PLAN_ESENCIAL, 'module' => 'marketing', 'enabled' => true];
    $this->as($admin)->putJson('/api/admin/plan-modules', $cambio)->assertOk();
    $rule = creRule($sin->tenant->id);
    $campaign = creCampaign($sin->tenant->id);
    $addon = creAddon();
    DB::table('tenant_addons')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $con->tenant->id, 'addon_id' => $addon->id, 'monthly_price' => 49, 'status' => 'active']);

    $this->as($admin)->putJson('/api/admin/plan-modules', ['enabled' => false] + $cambio)->assertStatus(409)
        ->assertJsonPath('code', 'PLAN_MODULE_AFFECTS')->assertJsonPath('affected', 1)->assertJsonPath('kept', 1);
    expect(saldoFresh($sin->tenant->id)->hasModule('marketing'))->toBeTrue();
    $this->as($admin)->putJson('/api/admin/plan-modules', ['enabled' => false, 'confirm' => true] + $cambio)->assertOk();
    expect(saldoFresh($sin->tenant->id)->hasModule('marketing'))->toBeFalse()->and(saldoFresh($con->tenant->id)->hasModule('marketing'))->toBeTrue()
        ->and(DB::table('marketing_campaigns')->where('id', $campaign)->value('status'))->toBe('cancelled');
    $this->as($admin)->putJson('/api/admin/plan-modules', ['plan_id' => self::PLAN_ESENCIAL, 'module' => 'agenda', 'enabled' => false])->assertStatus(422);
});
