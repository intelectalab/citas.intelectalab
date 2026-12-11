<?php

use App\Models\User;
use App\Support\ExchangeRates;
use App\Support\Notifier;
use App\Support\PlatformMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
});

afterEach(function () {
    PlatformMail::$outbox = null;
    ExchangeRates::forget();
    config(['services.exchange_rates.provider' => null, 'services.exchange_rates.key' => null, 'services.exchange_rates.url' => null]);
});

it('permite apagar el registro de clientes y cambiar el código de empresa', function () {
    $tenant = $this->co->tenant;
    $viejo = $tenant->code;

    $this->as($this->co->owner)->getJson('/api/tenant-settings')->assertOk()->assertJsonPath('tenant.allow_customer_signup', true);

    $this->putJson('/api/tenant-settings/signup', ['allow' => false])->assertOk()->assertJsonPath('allow_customer_signup', false);
    expect(DB::table('tenant_settings')->where('tenant_id', $tenant->id)->value('allow_customer_signup'))->toBeFalse();

    $this->postJson('/api/register-customer', [
        'tenant_code' => $viejo, 'first_name' => 'Rosa', 'last_name' => 'Quispe', 'email' => 'rosa@cliente.test',
        'password' => 'Clave-Segura-2026', 'accept_privacy' => true,
    ])->assertStatus(422);

    $this->as($this->co->owner)->putJson('/api/tenant-settings/signup', ['allow' => true])->assertOk();

    $this->postJson('/api/tenant-settings/code', [])->assertStatus(422);
    $nuevo = $this->postJson('/api/tenant-settings/code', ['confirm' => true])->assertOk()->json('code');

    expect($nuevo)->not->toBe($viejo)->and(strlen($nuevo))->toBe(8);
    expect(DB::table('tenants')->where('id', $tenant->id)->value('code'))->toBe($nuevo);
    expect(DB::table('audit_events')->where('tenant_id', $tenant->id)->where('entity_label', 'Código de empresa')->exists())->toBeTrue();

    $this->getJson('/api/signup-info/' . $viejo)->assertNotFound();
});

it('quien solo ve la configuración no cambia el código ni el registro', function () {
    $recepcion = $this->staff($this->co, 'reception');

    $this->as($recepcion)->postJson('/api/tenant-settings/code', ['confirm' => true])->assertForbidden();
    $this->putJson('/api/tenant-settings/signup', ['allow' => false])->assertForbidden();
});

it('aplica solo el vocabulario del rubro sin tocar las reglas', function () {
    $admin = User::forceCreate([
        'id' => (string) Str::uuid(), 'first_name' => 'Admin', 'last_name' => 'Plataforma', 'email' => 'admin.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
    $tipo = $this->co->tenant->business_type_id;
    $antes = DB::table('tenants')->where('id', $this->co->tenant->id)->value('business_profile');
    $reglasAntes = json_decode($antes, true)['default_rules'] ?? [];

    DB::table('business_types')->where('id', $tipo)->update([
        'vocabulary'    => json_encode(['customer' => 'Paciente']),
        'default_rules' => json_encode(['pos.refund_days' => 77]),
    ]);

    $this->as($admin)->postJson("/api/admin/business-types/{$tipo}/apply", ['tenant_ids' => [$this->co->tenant->id], 'parts' => ['vocabulary']])->assertOk();

    $perfil = json_decode(DB::table('tenants')->where('id', $this->co->tenant->id)->value('business_profile'), true);
    expect($perfil['vocabulary']['customer'] ?? null)->toBe('Paciente')
        ->and($perfil['default_rules'] ?? [])->toEqual($reglasAntes);
});

it('guarda el tema en la cuenta del personal y del cliente', function () {
    $this->as($this->co->owner)->getJson('/api/user')->assertOk()->assertJsonPath('theme', null);
    $this->putJson('/api/account/theme', ['theme' => 'dark'])->assertOk();
    $this->putJson('/api/account/theme', ['theme' => 'rosado'])->assertStatus(422);
    expect(DB::table('users')->where('id', $this->co->owner->id)->value('theme'))->toBe('dark');
    $this->getJson('/api/user')->assertJsonPath('theme', 'dark');

    $clienta = $this->customer($this->co->tenant);
    $this->as($clienta)->putJson('/api/account/theme', ['theme' => 'dark'])->assertOk();
    expect(DB::table('customers')->where('id', $clienta->id)->value('theme'))->toBe('dark');
    $this->getJson('/api/user')->assertJsonPath('theme', 'dark');
});

it('en el primer ingreso habla del número de documento y no de la contraseña actual', function () {
    $clienta = $this->customer($this->co->tenant);
    $clienta->forceFill(['password_hash' => Hash::make('44556677'), 'must_change_password' => true, 'document_number' => '44556677'])->save();

    $this->as($clienta)->putJson('/api/portal/password', ['current_password' => '11112222', 'password' => 'Nueva-Clave-2026', 'password_confirmation' => 'Nueva-Clave-2026'])
        ->assertStatus(422)
        ->assertJsonPath('errors.current_password.0', 'El número de documento no coincide con el que tiene registrado la empresa.');

    $clienta->forceFill(['must_change_password' => false])->save();
    $this->putJson('/api/portal/password', ['current_password' => '11112222', 'password' => 'Nueva-Clave-2026', 'password_confirmation' => 'Nueva-Clave-2026'])
        ->assertStatus(422)
        ->assertJsonPath('errors.current_password.0', 'Tu contraseña actual no es correcta.');
});

it('manda por correo los avisos que la persona eligió', function () {
    PlatformMail::$outbox = [];
    $ana = $this->professional($this->co, 'Ana Torres');
    $usuario = User::find($ana->user_id ?? DB::table('professionals')->where('id', $ana->id)->value('user_id'));

    Notifier::send($this->co->tenant->id, $usuario->id, 'appointment.booked', 'Reserva nueva', 'Lucía reservó para el lunes a las 10:00.', '/appointments');
    expect(PlatformMail::$outbox)->toBeEmpty();

    $this->as($usuario)->putJson('/api/notifications/settings', ['emails' => ['appointments' => true]])->assertOk()
        ->assertJsonPath('categories.0.email', true);

    Notifier::send($this->co->tenant->id, $usuario->id, 'appointment.booked', 'Reserva nueva 2', 'Pedro reservó.', '/appointments', null, null, 'dedupe-uno');
    Notifier::send($this->co->tenant->id, $usuario->id, 'appointment.booked', 'Reserva nueva 2', 'Pedro reservó.', '/appointments', null, null, 'dedupe-uno');
    Notifier::send($this->co->tenant->id, $usuario->id, 'inventory.low', 'Se acaba el shampoo', null, '/inventory');

    expect(PlatformMail::$outbox)->toHaveCount(1)
        ->and(PlatformMail::$outbox[0]['to'])->toBe($usuario->email)
        ->and(PlatformMail::$outbox[0]['subject'])->toBe('Reserva nueva 2')
        ->and(PlatformMail::$outbox[0]['body'])->toContain('/appointments');

    $this->setRules($this->co->tenant, ['notices.email' => true]);
    Notifier::send($this->co->tenant->id, $usuario->id, 'inventory.low', 'Se acaba el tinte', null, '/inventory');
    expect(collect(PlatformMail::$outbox)->pluck('subject')->all())->toBe(['Se acaba el tinte']);

    $this->putJson('/api/notifications/settings', ['emails' => ['appointments' => false]])->assertOk();
    Notifier::send($this->co->tenant->id, $usuario->id, 'appointment.booked', 'Reserva nueva 3', null, null);
    expect(collect(PlatformMail::$outbox)->pluck('subject')->all())->toBe(['Se acaba el tinte']);
    expect(DB::table('user_notifications')->where('user_id', $usuario->id)->where('title', 'Reserva nueva 3')->exists())->toBeTrue();
});

it('guarda a mano el tipo de cambio del día y lo usa para las equivalencias', function () {
    $tenant = $this->co->tenant;
    $hoy = ExchangeRates::today($tenant);

    $datos = $this->as($this->co->owner)->getJson('/api/currency/rates')->assertOk()->json();
    expect($datos['provider'])->toBeNull()
        ->and(collect($datos['current'])->pluck('currency.code'))->toContain('USD');

    $this->postJson('/api/currency/rates', ['currency' => 'PEN', 'rate' => 1, 'date' => $hoy])->assertStatus(422);
    $this->postJson('/api/currency/rates', ['currency' => 'USD', 'rate' => 3.7, 'date' => now()->addDays(3)->toDateString()])->assertStatus(422);
    $this->postJson('/api/currency/rates', ['currency' => 'USD', 'rate' => 3.68, 'date' => now($tenant->zone())->subDay()->toDateString()])->assertOk();
    $guardado = $this->postJson('/api/currency/rates', ['currency' => 'USD', 'rate' => 3.75, 'date' => $hoy])->assertOk()->json();

    $usd = collect($guardado['current'])->firstWhere('currency.code', 'USD');
    expect($usd['rate'])->toEqual(3.75)->and($usd['is_today'])->toBeTrue()->and($usd['manual'])->toBeTrue();
    expect(\App\Support\Currency::rateBetween($tenant, 'USD', 'PEN'))->toEqual(3.75);
    expect(round(\App\Support\Currency::rateBetween($tenant, 'PEN', 'USD'), 4))->toEqual(round(1 / 3.75, 4));

    $this->postJson('/api/currency/rates/refresh')->assertStatus(422);

    $id = collect($guardado['recent'])->firstWhere('rate', 3.75)['id'];
    $this->deleteJson("/api/currency/rates/{$id}")->assertOk();
    expect(\App\Support\Currency::rateBetween($tenant, 'USD', 'PEN'))->toEqual(3.68);
});

it('trae el tipo de cambio del proveedor cuando hay claves y respeta el escrito a mano', function () {
    config(['services.exchange_rates.provider' => 'sunat', 'services.exchange_rates.key' => 'token-de-prueba', 'services.exchange_rates.url' => 'https://tc.prueba.test/sunat']);
    Http::fake(['tc.prueba.test/*' => Http::response(['precioCompra' => 3.71, 'precioVenta' => 3.74, 'moneda' => 'USD'])]);
    $tenant = $this->co->tenant;

    $this->artisan('exchange-rates:fetch')->assertSuccessful();

    $fila = DB::table('exchange_rates')->where('tenant_id', $tenant->id)->where('currency', 'USD')->first();
    expect((float) $fila->rate)->toEqual(3.74)->and($fila->source)->toBe('sunat');

    $datos = $this->as($this->co->owner)->getJson('/api/currency/rates')->assertOk()->json();
    expect($datos['provider'])->toBe('SUNAT (apis.net.pe)');

    $this->postJson('/api/currency/rates', ['currency' => 'USD', 'rate' => 3.8, 'date' => ExchangeRates::today($tenant)])->assertOk();
    expect(\App\Support\Currency::rateBetween($tenant, 'USD', 'PEN'))->toEqual(3.8);
});
