<?php

use App\Support\Addons;
use App\Support\Subscriptions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__ . '/helpers.php';

it('sin el complemento muestra el precio de los datos y cuántos no vuelven; solo quien administra la suscripción puede sumarlo', function () {
    $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
    $this->as($co->owner)->getJson('/api/campaigns')->assertForbidden();
    $apagado = $this->as($co->owner)->getJson('/api/growth/offer')->assertOk()->json();
    $this->assertContrato($apagado, 'campanas', 'GrowthOffer');
    expect($apagado['addon'])->toBeNull()->and($apagado['missing'])->toBe(['marketing', 'automations']);

    DB::table('saas_addons')->where('code', 'crece')->update(['status' => 'active', 'monthly_price' => 57]);
    $clienta = $this->customer($co->tenant, 'Rosa');
    $this->professional($co);
    pasosAtendida($co, $clienta, now()->subDays(200));
    Cache::flush();
    $oferta = $this->as($co->owner)->getJson('/api/growth/offer')->assertOk()->json();
    $this->assertContrato($oferta, 'campanas', 'GrowthOffer');
    expect($oferta['addon']['price'])->toBe('57.00')->and($oferta['manages'])->toBeTrue()->and($oferta['count'])->toBe(1);

    $gerente = $this->staff($co, 'manager', $co->branch, 'Gerente Prueba');
    $this->as($gerente)->getJson('/api/growth/offer')->assertOk()->assertJsonPath('manages', false);
    expect((string) DB::table('saas_addons')->where('code', 'crece')->value('description'))->toContain('Meta');
});

it('al terminar el complemento se cancelan las programadas y se detiene a quienes estaban dentro', function () {
    $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
    $clienta = $this->customer($co->tenant, 'Rosa');
    $regla = (string) Str::uuid();
    $campana = (string) Str::uuid();
    DB::table('automation_rules')->insert(['id' => $regla, 'tenant_id' => $co->tenant->id, 'name' => 'Volver', 'trigger_event' => 'appointment_done', 'channel' => 'email', 'is_active' => true, 'is_custom' => true, 'enabled_at' => now(), 'steps' => json_encode([])]);
    DB::table('marketing_campaigns')->insert(['id' => $campana, 'tenant_id' => $co->tenant->id, 'name' => 'Vuelve', 'channel' => 'email', 'status' => 'scheduled', 'scheduled_at' => now()->addHour()]);
    DB::table('automation_runs')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $co->tenant->id, 'automation_rule_id' => $regla, 'customer_id' => $clienta->id, 'event_key' => 'prueba', 'steps' => json_encode([]), 'context' => '{}', 'status' => 'waiting', 'next_at' => now()->addDay(), 'entered_at' => now()]);

    Addons::stopLost($co->tenant->id);
    Subscriptions::forget($co->tenant->id);

    expect(DB::table('marketing_campaigns')->where('id', $campana)->value('status'))->toBe('cancelled')
        ->and((bool) DB::table('automation_rules')->where('id', $regla)->value('is_active'))->toBeFalse()
        ->and(DB::table('automation_runs')->where('automation_rule_id', $regla)->value('status'))->toBe('stopped')
        ->and(DB::table('automation_rules')->where('id', $regla)->whereNull('deleted_at')->exists())->toBeTrue();
});
