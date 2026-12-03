<?php

use App\Support\Assistant;
use App\Support\Subscriptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function modOff(object $co, string $module): void
{
    DB::table('tenants')->where('id', $co->tenant->id)->update(['modules_off' => json_encode([$module])]);
    Subscriptions::forget($co->tenant->id);
}

function modOn(object $co): void
{
    DB::table('tenants')->where('id', $co->tenant->id)->update(['modules_off' => json_encode([])]);
    Subscriptions::forget($co->tenant->id);
}

it('existen como módulos propios: Encuestas desde Esencial y la recepcionista solo en Empresarial', function () {
    expect(DB::table('saas_modules')->whereIn('key', ['ai_assistant', 'surveys'])->where('is_core', false)->count())->toBe(2);
    $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
    expect($co->tenant->fresh()->hasModule('ai_assistant'))->toBeFalse()->and($co->tenant->fresh()->hasModule('surveys'))->toBeTrue();
    $top = $this->company(['plan' => self::PLAN_EMPRESARIAL]);
    expect($top->tenant->fresh()->hasModule('ai_assistant'))->toBeTrue()->and($top->tenant->fresh()->hasModule('surveys'))->toBeTrue();
});

it('con la recepcionista apagada su tablero no responde, deja de contestar y no se borra nada', function () {
    $co = $this->company();
    $this->as($co->owner)->getJson('/api/assistant/board')->assertOk();
    $this->app['auth']->forgetGuards();

    modOff($co, 'ai_assistant');
    $this->as($co->owner)->getJson('/api/assistant/board')->assertStatus(403)->assertJsonPath('code', 'MODULE_DISABLED');
    $this->as($co->owner)->postJson('/api/assistant/simulate', ['text' => 'hola'])->assertStatus(403);
    $this->as($co->owner)->putJson('/api/messaging/assistant', [])->assertStatus(403);
    expect(Assistant::enabled(\App\Models\Tenant::find($co->tenant->id)))->toBeFalse()
        ->and(DB::table('saas_modules')->where('key', 'ai_assistant')->exists())->toBeTrue();
    $this->app['auth']->forgetGuards();

    modOn($co);
    $this->as($co->owner)->getJson('/api/assistant/board')->assertOk();
});

it('apagar la recepcionista no cambia su configuración guardada', function () {
    $co = $this->company();
    $settings = \App\Models\TenantSetting::firstOrNew(['tenant_id' => $co->tenant->id]);
    $settings->rules = array_merge($settings->rules ?? [], ['assistant.enabled' => true]);
    $settings->save();
    modOff($co, 'ai_assistant');

    $rules = $this->as($co->owner)->getJson('/api/messaging/whatsapp')->assertOk()->json('rules');
    expect($rules['assistant_module'])->toBeFalse()->and($rules['assistant_enabled'])->toBeTrue();
    expect(Assistant::enabled(\App\Models\Tenant::find($co->tenant->id)))->toBeFalse();
});

it('con Encuestas apagado sus pantallas no responden, el enlace público deja de abrir y no se borran', function () {
    $co = $this->company();
    $this->as($co->owner)->getJson('/api/surveys')->assertOk();
    $this->app['auth']->forgetGuards();

    modOff($co, 'surveys');
    $this->as($co->owner)->getJson('/api/surveys')->assertStatus(403)->assertJsonPath('code', 'MODULE_DISABLED');
    $this->as($co->owner)->getJson('/api/surveys/settings')->assertStatus(403);
    expect(\App\Support\Surveys::enabled(\App\Models\Tenant::find($co->tenant->id)))->toBeFalse();
    $this->app['auth']->forgetGuards();

    modOn($co);
    $this->as($co->owner)->getJson('/api/surveys')->assertOk();
});

it('el panel de inicio muestra los indicadores de la recepcionista solo con el módulo encendido', function () {
    $co = $this->company();
    $panel = $this->as($co->owner)->getJson('/api/dashboard')->assertOk()->json('assistant');
    expect($panel)->toHaveKeys(['conversations', 'booked', 'handoff', 'enabled']);
    $this->app['auth']->forgetGuards();

    modOff($co, 'ai_assistant');
    expect($this->as($co->owner)->getJson('/api/dashboard')->assertOk()->json('assistant'))->toBeNull();
});

it('bajar a un plan sin la recepcionista avisa que se apaga', function () {
    $co = $this->company(['plan' => self::PLAN_EMPRESARIAL]);

    $preview = $this->as($co->owner)->postJson('/api/billing/plan/preview', ['plan_id' => self::PLAN_ESENCIAL, 'billing_cycle' => 'monthly'])->assertOk()->json();
    expect(collect($preview['modules_off'])->pluck('name')->all())->toContain('Recepcionista con IA');
});
