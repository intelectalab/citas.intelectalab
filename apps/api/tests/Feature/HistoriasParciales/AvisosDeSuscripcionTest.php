<?php

use App\Support\Subscriptions;
use Illuminate\Support\Facades\DB;

function avsSub(string $tenantId): \App\Models\Subscription
{
    Subscriptions::forget($tenantId);

    return Subscriptions::latest($tenantId);
}

it('la prueba por vencer se arma en el servidor: el administrador ve la acción y los demás un aviso sin montos', function () {
    $co = $this->company(['plan' => self::PLAN_ESENCIAL, 'trial' => true]);
    avsSub($co->tenant->id)->update(['trial_ends_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)]);
    $recepcion = $this->staff($co, 'reception');

    $admin = $this->as($co->owner)->getJson('/api/user')->assertOk()->json('tenant.billing.banners');
    $trial = collect($admin)->firstWhere('kind', 'trial');
    expect($trial['text'])->toContain('Tu prueba gratis termina en 3 días')
        ->and($trial['tone'])->toBe('info')
        ->and($trial['note'])->toBeNull();

    $this->app['auth']->forgetGuards();
    $otro = collect($this->as($recepcion)->getJson('/api/user')->assertOk()->json('tenant.billing.banners'))->firstWhere('kind', 'trial');
    expect($otro['action'])->toBeNull()->and($otro['note'])->toBe('Avísale al administrador de tu empresa.');
});

it('la gracia dice cuánto se debe solo al administrador y cuándo queda en solo lectura', function () {
    $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
    avsSub($co->tenant->id)->update(['status' => 'active', 'trial_ends_at' => null, 'starts_at' => now()->subDays(31), 'ends_at' => now()->subDay()]);
    $recepcion = $this->staff($co, 'reception');

    $billing = $this->as($co->owner)->getJson('/api/billing')->assertOk()->json('billing');
    $grace = collect($billing['banners'])->firstWhere('kind', 'grace');
    expect($billing['state'])->toBe('grace')
        ->and($grace['tone'])->toBe('warning')
        ->and($grace['text'])->toContain('Tu plan de S/')->toContain('para que tu empresa no quede en solo lectura');

    $this->app['auth']->forgetGuards();
    $otro = collect($this->as($recepcion)->getJson('/api/user')->assertOk()->json('tenant.billing.banners'))->firstWhere('kind', 'grace');
    expect($otro['text'])->not->toContain('S/')->and($otro['action'])->toBeNull();
});

it('solo lectura y uso sobre el 80 % llegan como avisos listos para mostrar', function () {
    $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
    avsSub($co->tenant->id)->update(['status' => 'active', 'trial_ends_at' => null, 'starts_at' => now()->subDays(60), 'ends_at' => now()->subDays(30)]);

    $banners = collect($this->as($co->owner)->getJson('/api/user')->assertOk()->json('tenant.billing.banners'));
    $locked = $banners->firstWhere('tone', 'danger');
    expect($locked)->not->toBeNull()->and($locked['icon'])->toBe('lock')->and($locked['text'])->toContain('Solo lectura');
});

it('sin nada que avisar no manda avisos', function () {
    $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
    avsSub($co->tenant->id)->update(['status' => 'active', 'trial_ends_at' => null, 'starts_at' => now()->subDays(5), 'ends_at' => now()->addDays(25)]);

    expect($this->as($co->owner)->getJson('/api/user')->assertOk()->json('tenant.billing.banners'))->toBe([]);
});
