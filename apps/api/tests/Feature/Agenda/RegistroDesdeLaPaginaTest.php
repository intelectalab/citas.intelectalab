<?php

use App\Http\Controllers\Auth\RegisterCustomerController;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->co = $this->company();
    $this->slug = DB::table('tenants')->where('id', $this->co->tenant->id)->value('slug');

    $this->registrar = fn (array $extra = []) => $this->postJson('/api/register-customer', $extra + [
        'tenant_slug'    => $this->slug,
        'first_name'     => 'Rosa',
        'last_name'      => 'Quispe',
        'email'          => 'rosa.quispe@cliente.test',
        'password'       => 'Clave-Segura-2026',
        'accept_privacy' => true,
    ]);
});

it('desde la página de la empresa se ve a quién se registra, sin código', function () {
    $this->getJson("/api/signup-info/site/{$this->slug}")
        ->assertOk()
        ->assertJsonPath('name', $this->co->tenant->name);
});

it('crea la cuenta con la dirección de la empresa, sin el código', function () {
    ($this->registrar)()->assertCreated()->assertJsonStructure(['access_token']);

    $clienta = DB::table('customers')->where('tenant_id', $this->co->tenant->id)->where('email', 'rosa.quispe@cliente.test')->first();
    expect($clienta)->not->toBeNull()
        ->and($clienta->password_hash)->not->toBeNull();
});

it('si la empresa apagó el registro, lo dice y no crea la cuenta', function () {
    DB::table('tenant_settings')->updateOrInsert(['tenant_id' => $this->co->tenant->id], ['allow_customer_signup' => false]);

    $this->getJson("/api/signup-info/site/{$this->slug}")->assertNotFound();
    ($this->registrar)()->assertStatus(422)->assertJsonPath('errors.tenant_slug.0', RegisterCustomerController::CLOSED);

    expect(DB::table('customers')->where('email', 'rosa.quispe@cliente.test')->exists())->toBeFalse();
});

it('una empresa que no existe no recibe registros', function () {
    $this->getJson('/api/signup-info/site/no-existe-esta-empresa')->assertNotFound();
    ($this->registrar)(['tenant_slug' => 'no-existe-esta-empresa'])->assertStatus(422);
});

it('sin código ni empresa pide uno de los dos', function () {
    ($this->registrar)(['tenant_slug' => null])->assertStatus(422)->assertJsonValidationErrors(['tenant_code', 'tenant_slug']);
});

it('con el código sigue funcionando como antes', function () {
    $codigo = DB::table('tenants')->where('id', $this->co->tenant->id)->value('code');

    ($this->registrar)(['tenant_slug' => null, 'tenant_code' => $codigo])->assertCreated();
});
