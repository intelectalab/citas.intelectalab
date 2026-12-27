<?php

use App\Support\Files;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/ayudas.php';

beforeEach(function () {
    Storage::fake(Files::name());
    $this->co = $this->company(['name' => 'Peluquería La Esquina de Ana']);
    $this->slug = DB::table('tenants')->where('id', $this->co->tenant->id)->value('slug');
    $this->verApp = fn () => $this->getJson("/api/public/booking/{$this->slug}/app");
});

it('da el nombre, el color y las iniciales del negocio, sin nada de la plataforma', function () {
    $this->as($this->co->owner)->getJson('/api/branding')->assertOk();
    $datos = ($this->verApp)()->assertOk()->assertJsonPath('name', 'Peluquería La Esquina de Ana')->assertJsonPath('icon', null)->json();
    $this->assertContrato($datos, 'micrositio', 'BusinessAppIdentity');
    expect($datos['color'])->toMatch('/^#[0-9a-f]{6}$/i')->and($datos['initials'])->not->toBe('')->and(mb_strlen($datos['short_name']))->toBeLessThanOrEqual(12);
    expect(json_encode($datos))->not->toContain('CitasPro360');
});

it('el dueño la apaga y la enciende; las reservas siguen', function () {
    $this->as($this->co->owner)->putJson('/api/microsite/app', ['on' => false])->assertOk()->assertJsonPath('app.on', false);
    ($this->verApp)()->assertNotFound();
    $this->getJson("/api/public/booking/{$this->slug}")->assertOk()->assertJsonPath('open', true);
    $this->as($this->co->owner)->putJson('/api/microsite/app', ['on' => true])->assertOk()->assertJsonPath('app.on', true);
    ($this->verApp)()->assertOk();
});

it('si el plan no la incluye no se ofrece, salvo que la tenga como complemento', function () {
    $plan = negocio($this->co)->activeSubscription->plan_id;
    $modulos = collect(\App\Models\SaaSPlan::find($plan)->moduleKeys())->reject(fn ($clave) => $clave === 'business_app')->values()->all();
    \App\Models\SaaSPlan::find($plan)->forceFill(['modules' => $modulos])->save();
    ($this->verApp)()->assertNotFound();
    $this->as($this->co->owner)->putJson('/api/microsite/app', ['on' => true])->assertJsonValidationErrors('on');

    $complemento = (string) \Illuminate\Support\Str::uuid();
    DB::table('saas_addons')->insert(['id' => $complemento, 'code' => 'cortesia-app', 'name' => 'App de tu negocio', 'module_key' => 'business_app', 'monthly_price' => 0]);
    DB::table('tenant_addons')->insert(['tenant_id' => $this->co->tenant->id, 'addon_id' => $complemento]);
    ($this->verApp)()->assertOk();
});

it('una página sin publicar o inexistente no tiene app', function () {
    $this->as($this->co->owner)->putJson('/api/booking-page/publish', ['published' => false])->assertOk();
    ($this->verApp)()->assertNotFound();
    $this->getJson('/api/public/booking/no-existe-aqui/app')->assertNotFound();
});

it('el ícono propio se sube y se puede volver al original', function () {
    $this->as($this->co->owner)->post('/api/microsite/app/icon', ['icon' => fotoConDatos('chico.jpg', 100, 100)], ['Accept' => 'application/json'])->assertJsonValidationErrors('icon');
    $this->as($this->co->owner)->post('/api/microsite/app/icon', ['icon' => fotoConDatos()], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('app.identity.own_icon', true);
    $icono = $this->get("/api/public/booking/{$this->slug}/app-icon")->assertOk()->streamedContent();
    expect(getimagesizefromstring($icono))->toMatchArray([0 => 512, 1 => 512, 'mime' => 'image/png']);
    $this->as($this->co->owner)->deleteJson('/api/microsite/app/icon')->assertOk()->assertJsonPath('app.identity.own_icon', false);
    $this->get("/api/public/booking/{$this->slug}/app-icon")->assertNotFound();
});
