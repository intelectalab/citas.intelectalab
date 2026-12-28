<?php

use App\Models\Tenant;
use App\Support\Addons;
use App\Support\Courtesies;
use App\Support\Subscriptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__ . '/../Contrato/plataforma-helpers.php';

function cortesiaNueva(string $tenantId): Tenant
{
    Subscriptions::forget($tenantId);

    return Tenant::find($tenantId);
}

beforeEach(function () {
    $this->co = $this->company(['plan' => self::PLAN_ESENCIAL]);
    $this->id = $this->co->tenant->id;
    $this->as(ctAdminPlataforma());
});

it('una cortesía enciende el módulo, no se cobra y se apaga sola', function () {
    $antes = Subscriptions::charge(Subscriptions::latest($this->id));
    $mrr = Subscriptions::mrr(Subscriptions::latest($this->id));
    expect(cortesiaNueva($this->id)->hasModule('marketing'))->toBeFalse();

    $dada = $this->postJson("/api/admin/tenants/{$this->id}/courtesy", ['module' => 'marketing', 'days' => 10, 'note' => 'Prueba del dueño'])->assertCreated()->json();
    $this->assertContrato($dada, 'empresas-consola', 'CourtesyGiven');
    expect(cortesiaNueva($this->id)->hasModule('marketing'))->toBeTrue()
        ->and(Subscriptions::charge(Subscriptions::latest($this->id)))->toBe($antes)
        ->and(Subscriptions::mrr(Subscriptions::latest($this->id)))->toBe($mrr)
        ->and(Addons::total($this->id, 'monthly', null, true))->toBe(0.0)
        ->and(Addons::active($this->id))->toHaveCount(0)
        ->and(DB::table('audit_events')->where('action', 'tenant.courtesy_given')->where('tenant_id', $this->id)->count())->toBe(1);

    $ficha = $this->getJson("/api/tenants/{$this->id}")->assertOk()->json();
    $this->assertContrato($ficha, 'empresas-consola', 'TenantDetail');
    $modulo = collect($ficha['modules'])->firstWhere('key', 'marketing');
    expect($modulo['source'])->toBe('courtesy')->and($modulo['courtesy_until'])->not->toBeNull()->and($modulo['enabled'])->toBeTrue();

    $this->postJson("/api/admin/tenants/{$this->id}/courtesy", ['module' => 'marketing'])->assertStatus(409);

    $this->travel(11)->days();
    DB::table('subscriptions')->where('tenant_id', $this->id)->update(['ends_at' => now()->addMonth()]);
    expect(cortesiaNueva($this->id)->hasModule('marketing'))->toBeFalse();
    Addons::expireDue();
    expect(DB::table('tenant_addons')->where('tenant_id', $this->id)->value('status'))->toBe('removed');
    $this->postJson("/api/admin/tenants/{$this->id}/courtesy", ['module' => 'marketing'])->assertCreated();
});

it('comprar el complemento durante la cortesía se cobra normal y sigue al terminar', function () {
    $this->postJson("/api/admin/tenants/{$this->id}/courtesy", ['module' => 'marketing', 'days' => 5])->assertCreated();
    $addon = DB::table('saas_addons')->where('code', 'crece')->first();
    DB::table('tenant_addons')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->id, 'addon_id' => $addon->id, 'quantity' => 1, 'monthly_price' => $addon->monthly_price, 'status' => 'active', 'since' => now(), 'created_at' => now(), 'updated_at' => now()]);
    expect(Addons::total($this->id, 'monthly'))->toBe(round((float) $addon->monthly_price, 2));
    $this->travel(6)->days();
    Addons::expireDue();
    expect(DB::table('tenant_addons')->where('addon_id', $addon->id)->value('status'))->toBe('active')
        ->and(Addons::moduleKeys($this->id))->toContain('marketing');
});

it('avisa una sola vez tres días antes', function () {
    $this->postJson("/api/admin/tenants/{$this->id}/courtesy", ['module' => 'marketing', 'days' => 10])->assertCreated();
    expect(Courtesies::warn())->toBe(0);
    $this->travel(8)->days();
    expect(Courtesies::warn())->toBe(1)->and(Courtesies::warn())->toBe(0)
        ->and(DB::table('user_notifications')->where('type', 'subscription.courtesy_ending')->count())->toBe(1);
});

it('un cambio de plan no la vuelve permanente ni la cobra', function () {
    $this->postJson("/api/admin/tenants/{$this->id}/courtesy", ['module' => 'marketing', 'days' => 10])->assertCreated();
    $this->putJson("/api/tenants/{$this->id}/plan", ['plan_id' => self::PLAN_PROFESIONAL])->assertOk();
    $fila = DB::table('tenant_addons')->where('tenant_id', $this->id)->first();
    expect($fila->ends_at)->not->toBeNull()->and((float) $fila->monthly_price)->toBe(0.0)->and(Addons::total($this->id, 'monthly'))->toBe(0.0);
});

it('rechaza lo que no corresponde', function () {
    $this->postJson("/api/admin/tenants/{$this->id}/courtesy", ['module' => 'marketing', 'days' => 31])->assertStatus(422);
    $this->postJson("/api/admin/tenants/{$this->id}/courtesy", ['module' => 'no-existe'])->assertStatus(422);
    $incluido = cortesiaNueva($this->id)->subscription->plan->moduleKeys()[0];
    $this->postJson("/api/admin/tenants/{$this->id}/courtesy", ['module' => $incluido])->assertStatus(409);
    $this->deleteJson("/api/admin/tenants/{$this->id}/courtesy/marketing")->assertNotFound();
    DB::table('subscriptions')->where('tenant_id', $this->id)->update(['ends_at' => now()->subYear()]);
    Subscriptions::forget();
    $this->postJson("/api/admin/tenants/{$this->id}/courtesy", ['module' => 'marketing'])->assertStatus(409);
    $this->as(ctAdminPlataforma('soporte'));
    $this->postJson("/api/admin/tenants/{$this->id}/courtesy", ['module' => 'marketing'])->assertForbidden();
});

it('quitarla antes la apaga y queda en la bitácora', function () {
    $this->postJson("/api/admin/tenants/{$this->id}/courtesy", ['module' => 'marketing'])->assertCreated();
    $this->deleteJson("/api/admin/tenants/{$this->id}/courtesy/marketing")->assertOk();
    expect(cortesiaNueva($this->id)->hasModule('marketing'))->toBeFalse()
        ->and(DB::table('audit_events')->where('action', 'tenant.courtesy_ended')->count())->toBe(1);
});
