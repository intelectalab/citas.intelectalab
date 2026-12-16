<?php

use App\Support\Rls;
use App\Support\TenantSites;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    config(['tenancy.root_domain' => 'citaspro360.test', 'tenancy.scheme' => 'https', 'tenancy.port' => null, 'tenancy.cname_target' => '']);
    TenantSites::$resolver = fn () => [];
});

afterEach(function () {
    TenantSites::$resolver = null;
});

function encenderDominioPropio(object $co): void
{
    $addon = DB::table('saas_addons')->where('code', 'dominio-propio')->value('id');
    Rls::bypass(fn () => DB::table('tenant_addons')->insert(['tenant_id' => $co->tenant->id, 'addon_id' => $addon, 'quantity' => 1, 'monthly_price' => 0, 'status' => 'active']));
    \Tests\TestCase::forgetCaches();
    $co->tenant = \App\Models\Tenant::find($co->tenant->id);
}

it('cada empresa nueva recibe un subdominio sacado de su nombre, sin repetirse', function () {
    $a = $this->company(['name' => 'Barbería López']);
    $b = $this->company(['name' => 'Barbería López']);

    expect($a->tenant->subdomain)->toBe('barberia-lopez')
        ->and($b->tenant->subdomain)->toBe('barberia-lopez-2')
        ->and(TenantSites::validLabel($a->tenant->subdomain))->toBeTrue();
});

it('una empresa que se llama como una palabra del sistema no se queda con ella', function () {
    $co = $this->company(['name' => 'Admin']);

    expect($co->tenant->subdomain)->toBe('admin-2');
});

it('la configuración muestra el subdominio, la ruta y la forma principal, y sigue el contrato', function () {
    $co = $this->company(['name' => 'Salón Rosa']);
    $this->as($co->owner);

    $datos = $this->getJson('/api/site-address')->assertOk()->json();
    $this->assertContrato($datos, 'canales', 'SiteAddress');

    expect($datos['subdomain'])->toBe('salon-rosa')
        ->and($datos['subdomain_url'])->toBe('https://salon-rosa.citaspro360.test')
        ->and($datos['canonical_url'])->toBe($datos['route_url'])
        ->and($datos['subdomain_editable'])->toBeTrue()
        ->and($datos['domains_enabled'])->toBeFalse()
        ->and($datos['domains_offered'])->toBeFalse();
});

it('el subdominio se cambia una sola vez y rechaza palabras del sistema, formatos raros y los de otra empresa', function () {
    $otra = $this->company(['name' => 'Spa Luna']);
    $co = $this->company(['name' => 'Salón Rosa']);
    $this->as($co->owner);

    $this->putJson('/api/site-address/subdomain', ['subdomain' => 'www'])->assertStatus(422)->assertJsonPath('errors.subdomain.0', 'Esa palabra la usa el sistema. Prueba con el nombre de tu empresa.');
    $this->putJson('/api/site-address/subdomain', ['subdomain' => 'mi salon'])->assertStatus(422);
    $this->putJson('/api/site-address/subdomain', ['subdomain' => 'ab'])->assertStatus(422);
    $this->putJson('/api/site-address/subdomain', ['subdomain' => 'xn--salon'])->assertStatus(422);
    $this->putJson('/api/site-address/subdomain', ['subdomain' => $otra->tenant->subdomain])->assertStatus(422)->assertJsonPath('errors.subdomain.0', 'Ese subdominio ya lo usa otra empresa. Prueba con otro.');

    $hecho = $this->putJson('/api/site-address/subdomain', ['subdomain' => 'Rosa-Miraflores'])->assertOk()->json();
    $this->assertContrato($hecho, 'canales', 'SiteAddress');
    expect($hecho['subdomain'])->toBe('rosa-miraflores')->and($hecho['subdomain_editable'])->toBeFalse();

    $this->putJson('/api/site-address/subdomain', ['subdomain' => 'rosa-surco'])->assertStatus(422)->assertJsonPath('errors.subdomain.0', 'Ya cambiaste tu subdominio una vez. Si necesitas otro, escríbenos por soporte.');
    expect(DB::table('audit_events')->where('action', 'site.subdomain_changed')->where('tenant_id', $co->tenant->id)->exists())->toBeTrue();
});

it('quien recepciona no puede cambiar el subdominio', function () {
    $co = $this->company(['name' => 'Salón Rosa']);
    $recepcion = $this->staff($co, 'reception');
    $this->as($recepcion);

    $this->putJson('/api/site-address/subdomain', ['subdomain' => 'rosa-nueva'])->assertForbidden();
});

it('la web sabe qué empresa vive en cada subdominio y deja fuera los del sistema', function () {
    $co = $this->company(['name' => 'Salón Rosa']);

    $sitio = $this->getJson('/api/public/sites?host=salon-rosa.citaspro360.test')->assertOk()->json();
    $this->assertContrato($sitio, 'canales', 'SiteHost');
    expect($sitio['slug'])->toBe($co->tenant->slug)->and($sitio['kind'])->toBe('subdomain')
        ->and($sitio['canonical_url'])->toEndWith('/reservar/' . $co->tenant->slug);

    $this->getJson('/api/public/sites?host=SALON-ROSA.citaspro360.test:443')->assertOk();
    $this->getJson('/api/public/sites?host=www.citaspro360.test')->assertNotFound();
    $this->getJson('/api/public/sites?host=api.citaspro360.test')->assertNotFound();
    $this->getJson('/api/public/sites?host=nadie.citaspro360.test')->assertNotFound();
    $this->getJson('/api/public/sites?host=a.salon-rosa.citaspro360.test')->assertNotFound();
    $this->getJson('/api/public/sites?slug=' . $co->tenant->slug)->assertOk()->assertJsonPath('kind', 'route');
});

it('una empresa suspendida deja de abrir en su subdominio', function () {
    $co = $this->company(['name' => 'Salón Rosa']);
    Rls::bypass(fn () => DB::table('tenants')->where('id', $co->tenant->id)->update(['status' => 'suspended']));

    $this->getJson('/api/public/sites?host=salon-rosa.citaspro360.test')->assertNotFound();
});

it('el equipo de una empresa no puede usar la API desde el subdominio de otra', function () {
    $ajena = $this->company(['name' => 'Spa Luna']);
    $co = $this->company(['name' => 'Salón Rosa']);
    $this->as($co->owner);

    $this->getJson('/api/site-address', ['Origin' => 'https://spa-luna.citaspro360.test'])->assertForbidden()
        ->assertJsonPath('message', 'Esta dirección es de otra empresa. Entra desde la dirección de tu propia empresa.');
    $this->getJson('/api/site-address', ['Origin' => 'https://salon-rosa.citaspro360.test'])->assertOk();
    $this->getJson('/api/site-address', ['Origin' => 'https://citaspro360.test'])->assertOk();
    expect($ajena->tenant->subdomain)->toBe('spa-luna');
});

it('el dominio propio está apagado hasta que el plan o un complemento lo incluya', function () {
    $co = $this->company(['name' => 'Salón Rosa']);
    $this->as($co->owner);

    $this->postJson('/api/site-address/domains', ['host' => 'reservas.salonrosa.pe'])->assertForbidden();
    expect(DB::table('saas_addons')->where('code', 'dominio-propio')->value('status'))->toBe('inactive');
});

it('un dominio propio se verifica con el TXT, muestra por qué aún no resuelve y luego abre la página', function () {
    $co = $this->company(['name' => 'Salón Rosa']);
    encenderDominioPropio($co);
    $this->as($co->owner);

    $this->postJson('/api/site-address/domains', ['host' => 'https://citaspro360.test/'])->assertStatus(422);
    $this->postJson('/api/site-address/domains', ['host' => 'no es dominio'])->assertStatus(422);

    $alta = $this->postJson('/api/site-address/domains', ['host' => 'https://Reservas.SalonRosa.pe/'])->assertCreated()->json();
    $this->assertContrato($alta, 'canales', 'SiteAddress');
    $dominio = $alta['domains'][0];
    expect($dominio['host'])->toBe('reservas.salonrosa.pe')->and($dominio['is_primary'])->toBeTrue()->and($dominio['verified'])->toBeFalse()
        ->and($dominio['txt_name'])->toBe('_reservas-verificacion.reservas.salonrosa.pe')
        ->and($dominio['cname_value'])->toBe('citaspro360.test');

    $this->getJson('/api/public/sites?host=reservas.salonrosa.pe')->assertNotFound();
    $this->get('/api/tls/ask?domain=reservas.salonrosa.pe')->assertNotFound();

    $pendiente = $this->postJson("/api/site-address/domains/{$dominio['id']}/check")->assertOk()->json();
    $this->assertContrato($pendiente, 'canales', 'SiteAddress');
    expect($pendiente['domains'][0]['verified'])->toBeFalse()
        ->and($pendiente['domains'][0]['steps'][0]['text'])->toContain('Aún no vemos el registro TXT')
        ->and($pendiente['domains'][0]['steps'][1]['text'])->toContain('Aún no existe el registro CNAME');

    TenantSites::$resolver = fn (string $name, string $type) => match (true) {
        $type === 'TXT' && $name === '_reservas-verificacion.reservas.salonrosa.pe' => ['otro-valor'],
        $type === 'CNAME' && $name === 'reservas.salonrosa.pe' => ['otro.hosting.com'],
        default => [],
    };
    $mal = $this->postJson("/api/site-address/domains/{$dominio['id']}/check")->assertOk()->json();
    expect($mal['domains'][0]['steps'][0]['text'])->toContain('pero con otro valor')
        ->and($mal['domains'][0]['steps'][1]['text'])->toContain('apunta a otro.hosting.com');

    TenantSites::$resolver = fn (string $name, string $type) => match (true) {
        $type === 'TXT' && $name === '_reservas-verificacion.reservas.salonrosa.pe' => [$dominio['txt_value']],
        $type === 'CNAME' && $name === 'reservas.salonrosa.pe' => ['citaspro360.test'],
        default => [],
    };
    $listo = $this->postJson("/api/site-address/domains/{$dominio['id']}/check")->assertOk()->json();
    expect($listo['domains'][0]['verified'])->toBeTrue()->and($listo['domains'][0]['active'])->toBeTrue()
        ->and($listo['canonical_url'])->toBe('https://reservas.salonrosa.pe');

    $this->getJson('/api/public/sites?host=reservas.salonrosa.pe')->assertOk()->assertJsonPath('kind', 'domain')->assertJsonPath('canonical_url', 'https://reservas.salonrosa.pe');
    $this->get('/api/tls/ask?domain=reservas.salonrosa.pe')->assertOk();
    $this->getJson('/api/public/sites?host=salon-rosa.citaspro360.test')->assertOk()->assertJsonPath('canonical_url', 'https://reservas.salonrosa.pe');

    $this->call('OPTIONS', '/api/public/sites', [], [], [], ['HTTP_ORIGIN' => 'https://reservas.salonrosa.pe', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET'])
        ->assertHeader('Access-Control-Allow-Origin', 'https://reservas.salonrosa.pe');
});

it('un dominio sin subdominio avisa que no admite CNAME', function () {
    $co = $this->company(['name' => 'Salón Rosa']);
    encenderDominioPropio($co);
    $this->as($co->owner);

    $id = $this->postJson('/api/site-address/domains', ['host' => 'salonrosa.com.pe'])->assertCreated()->json('domains.0.id');
    $this->postJson("/api/site-address/domains/{$id}/check")->assertOk()->assertJsonPath('domains.0.steps.1.text', 'Un dominio sin subdominio (como tuempresa.pe) no admite CNAME en la mayoría de proveedores. Usa uno como reservas.salonrosa.com.pe.');
});

it('nadie puede registrar un dominio que ya tiene otra empresa y el principal pasa al siguiente al quitarlo', function () {
    $otra = $this->company(['name' => 'Spa Luna']);
    encenderDominioPropio($otra);
    $this->as($otra->owner);
    $this->postJson('/api/site-address/domains', ['host' => 'reservas.spaluna.pe'])->assertCreated();

    $co = $this->company(['name' => 'Salón Rosa']);
    encenderDominioPropio($co);
    $this->as($co->owner);
    $this->postJson('/api/site-address/domains', ['host' => 'reservas.spaluna.pe'])->assertStatus(422);

    $uno = $this->postJson('/api/site-address/domains', ['host' => 'reservas.salonrosa.pe'])->json('domains.0.id');
    $dos = collect($this->postJson('/api/site-address/domains', ['host' => 'citas.salonrosa.pe'])->json('domains'))->firstWhere('host', 'citas.salonrosa.pe')['id'];
    $this->putJson("/api/site-address/domains/{$dos}/primary")->assertOk()->assertJsonPath('domains.0.host', 'citas.salonrosa.pe');

    $quedan = $this->deleteJson("/api/site-address/domains/{$dos}")->assertOk()->json('domains');
    expect($quedan)->toHaveCount(1)->and($quedan[0]['id'])->toBe($uno)->and($quedan[0]['is_primary'])->toBeTrue();

    $this->deleteJson("/api/site-address/domains/{$otra->tenant->id}")->assertNotFound();
});

it('el servidor solo pide certificado para la plataforma, subdominios de empresas y dominios verificados', function () {
    $this->company(['name' => 'Salón Rosa']);

    $this->get('/api/tls/ask?domain=citaspro360.test')->assertOk();
    $this->get('/api/tls/ask?domain=www.citaspro360.test')->assertOk();
    $this->get('/api/tls/ask?domain=salon-rosa.citaspro360.test')->assertOk();
    $this->get('/api/tls/ask?domain=nadie.citaspro360.test')->assertNotFound();
    $this->get('/api/tls/ask?domain=ejemplo.com')->assertNotFound();
    $this->get('/api/tls/ask')->assertNotFound();
});
