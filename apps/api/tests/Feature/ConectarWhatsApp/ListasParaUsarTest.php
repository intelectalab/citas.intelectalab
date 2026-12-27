<?php

require_once __DIR__ . '/helpers.php';

use App\Models\BusinessType;
use App\Models\PlatformSetting;
use App\Support\Flows\FlowEngine;
use App\Support\Flows\FlowSteps;
use App\Support\WhatsApp\Recipes;
use App\Support\WhatsApp\StarterTemplates;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function cwCoupon(object $co): string
{
    $id = (string) Str::uuid();
    DB::table('coupons')->insert(['id' => $id, 'tenant_id' => $co->tenant->id, 'code' => 'VUELVE10', 'description' => '10 %', 'discount_type' => 'percent', 'discount_value' => 10, 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

beforeEach(function () {
    cwFake($this);
    cwApp();
    $this->encender = function (bool $on = true) {
        PlatformSetting::put([FlowEngine::SWITCH => $on]);
        \Tests\TestCase::forgetCaches();
    };
    ($this->encender)();
    $this->co = $this->company(['modules_off' => []]);
});

it('en cada rubro los pasos y textos son válidos para el motor', function () {
    $cupon = cwCoupon($this->co);

    foreach (BusinessType::all() as $rubro) {
        DB::table('tenants')->where('id', $this->co->tenant->id)->update(['business_type_id' => $rubro->id]);
        DB::table('automation_rules')->where('tenant_id', $this->co->tenant->id)->delete();
        \Tests\TestCase::forgetCaches();
        $tenant = \App\Models\Tenant::find($this->co->tenant->id);

        foreach (array_keys(StarterTemplates::FOR_RECIPES) as $key) {
            $body = StarterTemplates::body($tenant, $key);
            $listo = StarterTemplates::compile($key, $body);
            expect(preg_match('/^\s*\{\{|\}\}\s*$|\}\}\s*\{\{/', $listo['body']))->toBe(0, "{$rubro->slug}/{$key}: {$body}");
        }

        foreach (array_keys(Recipes::all($tenant)) as $key) {
            $regla = Recipes::create($tenant, $this->co->owner, $key, $cupon);
            expect((bool) $regla->is_active)->toBeFalse("{$rubro->slug}/{$key}")->and(FlowSteps::of($regla))->not->toBeEmpty();
        }
    }
});

it('nacen apagadas y con plantilla propia, que el negocio revisa antes de enviar', function () {
    cwFinish($this, $this->co)->assertOk();
    $cupon = cwCoupon($this->co);
    $lista = $this->as($this->co->owner)->getJson('/api/automations/recipes')->assertOk()->json();
    $this->assertContrato($lista, 'canales', 'AutomationRecipes');
    expect(collect($lista['items'])->pluck('created')->filter())->toBeEmpty()->and(collect($lista['items'])->firstWhere('key', 'confirm')['template_state'])->toBe('missing');

    foreach (collect($lista['items'])->pluck('key') as $key) {
        $this->postJson("/api/automations/recipes/{$key}", ['coupon_id' => $cupon])->assertCreated()->assertJsonPath('active', false);
    }

    $envios = DB::table('automation_rules')->where('tenant_id', $this->co->tenant->id)->whereNotNull('steps')->get()->flatMap(fn ($r) => FlowSteps::of($r))->where('type', 'send');
    expect($envios->pluck('template.name')->filter())->toHaveCount($envios->count())
        ->and($envios->pluck('template.name')->unique())->toHaveCount($envios->count())
        ->and(collect($this->calls)->filter(fn ($c) => $c['method'] === 'POST' && str_ends_with($c['path'], '/message_templates')))->toBeEmpty()
        ->and(DB::table('automation_rules')->where('tenant_id', $this->co->tenant->id)->where('is_active', true)->whereNotNull('steps')->count())->toBe(0);
});

it('no se enciende hasta que Meta aprueba, y usa el texto y los datos que el negocio revisó', function () {
    cwFinish($this, $this->co)->assertOk();
    $regla = $this->as($this->co->owner)->postJson('/api/automations/recipes/deposit')->assertCreated()->json('id');
    $this->putJson("/api/automations/{$regla}/steps", ['active' => true])->assertUnprocessable();

    $this->postJson('/api/messaging/whatsapp/templates/starters', ['key' => 'deposit', 'name' => 'mi_adelanto', 'body' => 'Hola, [Nombre]. Falta tu adelanto de [Monto]. Págalo en [Link] cuando puedas.'])->assertOk()->assertJsonPath('item.template.status', 'PENDING');
    $envio = collect(FlowSteps::of(DB::table('automation_rules')->where('id', $regla)->first()))->firstWhere('type', 'send');
    expect($envio['template'])->toBe(['name' => 'mi_adelanto', 'params' => ['Nombre', 'Monto', 'Link'], 'language' => 'es']);
    $this->putJson("/api/automations/{$regla}/steps", ['active' => true])->assertUnprocessable();

    cwEvent($this, ['event' => 'APPROVED', 'message_template_id' => 55, 'message_template_name' => 'mi_adelanto', 'message_template_language' => 'es'], 'message_template_status_update')->assertOk();
    $this->as($this->co->owner)->putJson("/api/automations/{$regla}/steps", ['active' => true])->assertOk()->assertJsonPath('active', true);
});

it('sin WhatsApp van por correo, no se repiten y el cupón es obligatorio donde se regala', function () {
    $this->as($this->co->owner)->postJson('/api/automations/recipes/confirm')->assertCreated()->assertJsonPath('steps.1.channel', 'email')->assertJsonPath('steps.1.template', null);
    $this->postJson('/api/automations/recipes/confirm')->assertStatus(409);
    $this->postJson('/api/automations/recipes/no_show')->assertCreated();
    $this->postJson('/api/automations/recipes/no_show')->assertStatus(409);
    $this->postJson('/api/automations/recipes/come_back')->assertUnprocessable()->assertJsonValidationErrors('coupon_id');
    $this->postJson('/api/automations/recipes/inventada')->assertNotFound();
    expect(DB::table('customer_tags')->where('tenant_id', $this->co->tenant->id)->where('name', 'No vino')->count())->toBe(1);
});

it('cambia con el rubro, respeta permisos y se apaga con el interruptor de la plataforma', function () {
    $barberia = $this->company(['business' => 'barber', 'modules_off' => []]);
    $dental = $this->company(['business' => 'dental', 'modules_off' => []]);
    expect(Recipes::all($barberia->tenant)['come_back']['conditions']['days'])->toBe(35)->and(Recipes::all($dental->tenant)['come_back']['conditions']['days'])->toBe(180);

    $this->as($this->staff($this->co, 'professional'))->postJson('/api/automations/recipes/confirm')->assertForbidden();
    ($this->encender)(false);
    $this->as($this->co->owner)->getJson('/api/automations/recipes')->assertNotFound();
});
