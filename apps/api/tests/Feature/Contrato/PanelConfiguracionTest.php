<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->ana = $this->professional($this->co, 'Ana Torres');
    $this->as($this->co->owner);
});

it('la configuración, guardarla y el catálogo de reglas siguen el contrato', function () {
    $config = $this->getJson('/api/tenant-settings')->assertOk()->json();
    $this->assertContrato($config, 'configuracion', 'TenantSettings');
    $this->assertContrato($this->putJson('/api/tenant-settings', ['help_enabled' => false])->assertOk()->json(), 'configuracion', 'TenantSettings');

    $reglas = $this->getJson('/api/settings/rules')->assertOk()->json();
    expect($reglas['rules'])->not->toBeEmpty();
    $this->assertContrato($reglas, 'configuracion', 'CatalogRules');
    $this->assertContrato($this->putJson('/api/settings/rules/agenda.slot_interval', ['value' => 30])->assertOk()->json(), 'configuracion', 'CatalogRuleSaved');
    $this->assertContrato($this->postJson('/api/settings/rules/agenda.slot_interval/reset')->assertOk()->json(), 'configuracion', 'CatalogRuleSaved');
});

it('la moneda, su vista previa y su cambio siguen el contrato', function () {
    $this->assertContrato($this->getJson('/api/currency')->assertOk()->json(), 'configuracion', 'CurrencyData');
    $servicio = $this->servicePriced($this->co->tenant, 80, 'Corte');
    $this->book($this->co, $this->customer($this->co->tenant), $servicio, $this->ana, $this->at($this->co->tenant))->assertCreated();

    $this->assertContrato($this->putJson('/api/currency', ['code' => 'USD'])->assertOk()->json(), 'configuracion', 'CurrencyData');
    $vista = $this->postJson('/api/currency/records/preview', ['from' => 'PEN', 'kind' => 'relabel'])->assertOk()->json();
    $this->assertContrato($vista, 'configuracion', 'CurrencyPreview');
    $aplicado = $this->postJson('/api/currency/records', ['from' => 'PEN', 'kind' => 'relabel'])->assertOk()->json();
    $this->assertContrato($aplicado, 'configuracion', 'CurrencyApplied');
    $this->assertContrato($this->getJson('/api/currency')->assertOk()->json(), 'configuracion', 'CurrencyData');
});

it('los datos de la empresa, los catálogos y las descargas siguen el contrato', function () {
    $this->assertContrato($this->getJson('/api/company')->assertOk()->json(), 'configuracion', 'CompanyProfileData');
    $this->assertContrato($this->putJson('/api/company', ['name' => 'Salón Rosa', 'legal_name' => 'Salón Rosa SAC', 'tax_id' => '20123456789'])->assertOk()->json(), 'configuracion', 'CompanyProfileData');

    foreach ($this->getJson('/api/statuses')->assertOk()->json() as $estado) {
        $this->assertContrato($estado, 'configuracion', 'Status');
    }
    $deServicios = $this->getJson('/api/statuses?module=services')->assertOk()->json();
    expect($deServicios)->not->toBeEmpty()->and($deServicios[0]['module']['name'])->toBe('services');

    $tipos = $this->getJson('/api/type-documents')->assertOk()->json();
    expect($tipos)->not->toBeEmpty();
    foreach ($tipos as $tipo) {
        $this->assertContrato($tipo, 'configuracion', 'TypeDocument');
    }

    $this->assertContrato($this->postJson('/api/specialties', ['name' => 'Colorimetría'])->assertCreated()->json(), 'configuracion', 'Specialty');
    $especialidades = $this->getJson('/api/specialties')->assertOk()->json();
    expect($especialidades)->toHaveCount(1);
    $this->assertContrato($especialidades[0], 'configuracion', 'Specialty');

    $this->postJson('/api/data-exports', ['screen' => 'customers', 'title' => 'Clientes', 'format' => 'xlsx', 'scope' => 'filtered', 'rows' => 12, 'columns' => ['Nombre'], 'filters' => []])->assertCreated();
    $descargas = $this->getJson('/api/data-exports')->assertOk()->json();
    expect($descargas['exports'])->toHaveCount(1);
    $this->assertContrato($descargas, 'configuracion', 'DataExports');
});

it('la personalización sigue el contrato al leerla y guardar cada parte', function () {
    $marca = $this->getJson('/api/branding')->assertOk()->json();
    $this->assertContrato($marca, 'configuracion', 'BrandPayload');
    $this->assertContrato($marca, 'configuracion', 'BrandData');

    $this->assertContrato($this->putJson('/api/branding', ['primary' => '#1D4F91', 'accent' => '#D97706', 'menu' => '#111827', 'short_name' => 'Rosa'])->assertOk()->json(), 'configuracion', 'BrandData');
    $this->assertContrato($this->putJson('/api/branding/portal', ['subtitle' => 'Tu salón', 'show_contact' => false])->assertOk()->json(), 'configuracion', 'BrandPayload');
    $this->assertContrato($this->putJson('/api/branding/privacy', ['body' => null, 'email' => 'datos@rosa.test'])->assertOk()->json(), 'configuracion', 'BrandPayload');
    $this->assertContrato($this->putJson('/api/branding/documents', ['show_logo' => true, 'footer' => 'Gracias por tu visita', 'footer_auto' => false, 'quote_terms' => 'Válido 15 días', 'signature_name' => 'Rosa', 'signature_role' => 'Gerente'])->assertOk()->json(), 'configuracion', 'BrandPayload');
    $codigos = $marca['codes'];
    expect($codigos)->not->toBeEmpty();
    $this->assertContrato($this->putJson('/api/branding/codes', ['prefixes' => [$codigos[0]['type'] => 'XYZ-']])->assertOk()->json(), 'configuracion', 'BrandPayload');
});

it('primeros pasos y datos de ejemplo siguen el contrato', function () {
    $co = $this->company();
    $this->as($co->owner);
    $this->assertContrato($this->getJson('/api/tenant/onboarding')->assertOk()->json(), 'configuracion', 'OnboardingData');
    $this->assertContrato($this->getJson('/api/tenant/sample-data')->assertOk()->json(), 'configuracion', 'SampleStatus');

    $cargado = $this->postJson('/api/tenant/sample-data')->assertCreated()->json();
    $this->assertContrato($cargado, 'configuracion', 'SampleLoaded');
    $this->assertContrato($this->getJson('/api/tenant/onboarding')->assertOk()->json(), 'configuracion', 'OnboardingData');
    $this->assertContrato($this->deleteJson('/api/tenant/sample-data')->assertOk()->json(), 'configuracion', 'SampleRemoved');
    $this->assertContrato($this->postJson('/api/tenant/onboarding/hide')->assertOk()->json(), 'configuracion', 'OnboardingHidden');
});

it('el resumen de inicio sigue el contrato para la dueña y para quien atiende', function () {
    $this->travelTo($this->workday($this->co->tenant, 0)->setTime(7, 0));
    $servicio = $this->servicePriced($this->co->tenant, 80, 'Corte');
    $cliente = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    $this->book($this->co, $cliente, $servicio, $this->ana, $this->at($this->co->tenant, '10:00', 0))->assertCreated();
    $this->book($this->co, $cliente, $servicio, $this->ana, $this->at($this->co->tenant, '11:00', 2))->assertCreated();

    $resumen = $this->getJson('/api/dashboard')->assertOk()->json();
    $this->assertContrato($resumen, 'configuracion', 'DashboardData');

    $this->as($this->ana->user);
    $propio = $this->getJson('/api/dashboard')->assertOk()->json();
    expect($propio['scope'])->toBe('own');
    $this->assertContrato($propio, 'configuracion', 'DashboardData');
    if ($propio['my_day'] ?? null) {
        $this->assertContrato($propio['my_day'], 'configuracion', 'MyDayData');
    }
});

it('los contactos de las empresas siguen el contrato', function () {
    $admin = User::forceCreate([
        'id' => (string) Str::uuid(), 'first_name' => 'Ana', 'last_name' => 'Plataforma', 'email' => 'ct.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
    DB::table('tenant_contacts')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'first_name' => 'Rosa', 'last_name' => 'Quispe', 'email' => 'rosa@empresa.test', 'created_at' => now(), 'updated_at' => now()]);
    $this->as($admin);

    $contactos = $this->getJson('/api/tenant-contacts')->assertOk()->json();
    expect($contactos)->not->toBeEmpty();
    foreach ($contactos as $contacto) {
        $this->assertContrato($contacto, 'configuracion', 'TenantContact');
    }
});

it('el contrato de configuración está completo y sus rutas existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/configuracion.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});
