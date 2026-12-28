<?php

use App\Http\Middleware\EnsureDemoSafe;
use App\Models\User;
use App\Support\Access;
use App\Support\DemoBusinesses;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

require_once __DIR__ . '/ayudas.php';

function administradoraDePlataforma(): User
{
    $id = (string) Str::uuid();
    DB::table('users')->insert(['id' => $id, 'tenant_id' => null, 'first_name' => 'Admin', 'last_name' => 'Plataforma', 'email' => 'admin.' . Str::lower(Str::random(5)) . '@plataforma.test', 'password_hash' => bcrypt('x'), 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

    return User::findOrFail($id);
}

const AJUSTES = ['page' => true, 'panel' => true, 'minutes' => 30, 'max_open' => 25, 'per_hour' => 3, 'max_changes' => 80];

it('viene apagado y no se abre ni pidiéndolo directo', function () {
    expect(DemoBusinesses::DEFAULTS['page'])->toBeFalse()->and(DemoBusinesses::DEFAULTS['panel'])->toBeFalse();
    $this->postJson('/api/web/demo/panel', ['rubro' => 'salon'])->assertNotFound();
    DemoBusinesses::save(['page' => true, 'panel' => true]);
    $this->postJson('/api/web/demo/panel', ['rubro' => 'salon'])->assertNotFound();
    expect(DemoBusinesses::query()->count())->toBe(0);
});

it('solo se enciende confirmando la revisión y queda anotado quién lo hizo', function () {
    negociosDeEjemplo();
    $faltan = DemoBusinesses::types()->where('slug', '!=', 'salon')->pluck('id');
    DB::table('business_types')->whereIn('id', $faltan)->update(['status' => 'inactive']);
    $this->as(administradoraDePlataforma());
    ponerCaptcha();
    $this->putJson('/api/admin/site/demo-businesses', AJUSTES)->assertStatus(422)->assertJsonValidationErrors('accept_review');
    expect(DemoBusinesses::panelOn())->toBeFalse();

    $datos = $this->putJson('/api/admin/site/demo-businesses', AJUSTES + ['accept_review' => true])->assertOk()->json();
    $this->assertContrato($datos, 'sitio', 'DemoBusinessSettings');
    expect($datos['panel'])->toBeTrue()->and($datos['reviewed_by'])->toBe('Admin Plataforma')->and($datos['reviewed_at'])->not->toBeNull()
        ->and(DB::table('audit_events')->where('action', 'web.demo_businesses_changed')->count())->toBe(1);
});

it('sin captcha no se enciende, y si se quita deja de abrirse', function () {
    config(['services.turnstile.site_key' => null, 'services.turnstile.secret_key' => null]);
    $this->as(administradoraDePlataforma())->putJson('/api/admin/site/demo-businesses', AJUSTES + ['accept_review' => true])->assertStatus(422)->assertJsonValidationErrors('panel');
    app('auth')->forgetGuards();

    encenderPanel();
    expect(DemoBusinesses::panelOn())->toBeTrue();
    config(['services.turnstile.secret_key' => null]);
    expect(DemoBusinesses::panelOn())->toBeFalse();
    $this->postJson('/api/web/demo/panel', ['rubro' => 'salon'])->assertNotFound();
});

it('quien no pasa el captcha no abre ningún panel', function () {
    ponerCaptcha(false);
    DemoBusinesses::save(['page' => true, 'panel' => true, 'reviewed_at' => now()->toIso8601String()]);
    $this->postJson('/api/web/demo/panel', ['rubro' => 'salon', 'turnstile_token' => 'robot'])->assertStatus(422)->assertJsonValidationErrors('turnstile_token');
    expect(DB::table('tenants')->where('is_demo', true)->count())->toBe(0);
});

it('abre un panel con acceso corto y sin permisos delicados', function () {
    encenderPanel();
    $panel = abrirPanel($this);
    $yo = conPanel($this, $panel, 'GET', '/api/user')->assertOk()->json();

    $this->assertContrato($yo, 'accesos', 'AuthUser');
    $this->assertContrato($panel->datos, 'sitio', 'DemoPanelAccess');
    expect($yo['demo']['label'])->toBe('Negocio de ejemplo')->and($yo['is_owner'])->toBeFalse()->and($yo['is_tenant_admin'])->toBeFalse()
        ->and(collect($yo['permissions'])->sort()->values()->all())->toBe(collect(DemoBusinesses::PERMISSIONS)->sort()->values()->all())
        ->and($panel->datos['minutes'])->toBe(30);
    $prohibidos = array_filter(Access::all(), fn ($p) => preg_match('/^(data|payments|integrations|settings|users|backups|messages|campaigns|automations|company|admin|reports|audit|pos|cash|sales|wallet|marketplace|commissions)\./', $p) || preg_match('/\.(delete|export|import)$/', $p));
    expect(array_intersect(DemoBusinesses::PERMISSIONS, $prohibidos))->toBe([]);
});

it('permite probar la agenda y los clientes', function () {
    encenderPanel();
    $panel = abrirPanel($this);
    Http::fake();
    $dia = now('America/Lima')->toDateString();
    $sede = DB::table('branches')->where('tenant_id', $panel->tenant)->value('id');

    foreach (['/api/home', '/api/home/menu', '/api/customers', '/api/services', '/api/professionals', '/api/branches', '/api/packages', "/api/appointments/day?date={$dia}&branch_id={$sede}", "/api/appointments?from={$dia}&to={$dia}"] as $ruta) {
        expect(conPanel($this, $panel, 'GET', $ruta)->status())->toBe(200, $ruta);
    }

    conPanel($this, $panel, 'POST', '/api/customers', ['first_name' => 'Nora', 'last_name' => 'Vidal', 'phone' => '000000111', 'email' => 'nora@ejemplo.test'])->assertSuccessful();
    $cita = DB::table('appointments')->where('tenant_id', $panel->tenant)->where('status', 'confirmed')->where('starts_at', '>', now()->addDay())->first();
    conPanel($this, $panel, 'POST', "/api/appointments/{$cita->id}/status", ['status' => 'cancelled', 'reason' => 'Prueba'])->assertSuccessful();
    expect(DB::table('customers')->where('tenant_id', $panel->tenant)->where('first_name', 'Nora')->exists())->toBeTrue()
        ->and(DB::table('audit_events')->where('tenant_id', $panel->tenant)->count())->toBe(0)
        ->and(App\Support\PlatformMail::$outbox)->toBe([]);
    Http::assertNothingSent();
});

it('niega toda ruta que no está en la lista corta', function () {
    encenderPanel();
    $panel = abrirPanel($this);
    $uuid = (string) Str::uuid();
    $probadas = 0;

    foreach (Route::getRoutes() as $ruta) {
        $uri = $ruta->uri();

        if (!str_starts_with($uri, 'api/') || !in_array('auth:sanctum', $ruta->gatherMiddleware(), true)) {
            continue;
        }

        foreach (array_diff($ruta->methods(), ['HEAD', 'OPTIONS']) as $metodo) {
            $permitida = $metodo === 'GET' ? in_array($uri, EnsureDemoSafe::PANEL_READ, true) : in_array("{$metodo} {$uri}", EnsureDemoSafe::PANEL_WRITE, true);

            if ($permitida) {
                continue;
            }

            $peticion = Illuminate\Http\Request::create('/' . preg_replace('/\{[^}]+\}/', $uuid, $uri), $metodo);
            $peticion->setRouteResolver(fn () => $ruta);
            $peticion->setUserResolver(fn () => User::where('tenant_id', $panel->tenant)->first());
            $respuesta = (new EnsureDemoSafe())->handle($peticion, fn () => response('pasó', 200));
            expect($respuesta->getStatusCode())->toBe(403, "{$metodo} {$uri}");
            $probadas++;
        }
    }

    expect($probadas)->toBeGreaterThan(500);
});

it('niega de verdad lo delicado al llamarlo con su acceso', function () {
    encenderPanel();
    $panel = abrirPanel($this);
    $rutas = [
        ['POST', '/api/data-exports'], ['GET', '/api/integrations'], ['PUT', '/api/account/password'], ['POST', '/api/access/users'], ['GET', '/api/billing'], ['PUT', '/api/company'],
        ['GET', '/api/payment-links'], ['GET', '/api/admin/site/demo-businesses'], ['PUT', '/api/admin/site/demo-businesses'], ['GET', '/api/site-address'], ['GET', '/api/integrations/api'], ['GET', '/api/messages'],
    ];

    foreach ($rutas as [$metodo, $ruta]) {
        expect(conPanel($this, $panel, $metodo, $ruta, ['email' => 'otro@correo.test', 'password' => 'clave-de-prueba-123'])->status())->toBe(403, "{$metodo} {$ruta}");
    }
});

it('separa a cada visitante de los demás y de las empresas de verdad', function () {
    $co = $this->company();
    $clienta = $this->customer($co->tenant);
    encenderPanel();
    $uno = abrirPanel($this);
    $dos = abrirPanel($this);
    expect($uno->tenant)->not->toBe($dos->tenant);

    $ajena = DB::table('customers')->where('tenant_id', $dos->tenant)->value('id');
    conPanel($this, $uno, 'GET', "/api/customers/{$ajena}")->assertNotFound();
    conPanel($this, $uno, 'GET', "/api/customers/{$clienta->id}")->assertNotFound();
    conPanel($this, $uno, 'PUT', "/api/customers/{$ajena}", ['first_name' => 'Cambiada', 'last_name' => 'Por otra'])->assertNotFound();
    $lista = json_encode(conPanel($this, $uno, 'GET', '/api/customers')->json());
    expect($lista)->not->toContain($ajena)->and($lista)->not->toContain($clienta->id);
    $this->getJson('/api/public/booking/' . DB::table('tenants')->where('id', $uno->tenant)->value('slug'))->assertForbidden();
});

it('termina a los 30 minutos y se borra solo con todo lo que hizo la visita', function () {
    encenderPanel();
    $panel = abrirPanel($this);
    conPanel($this, $panel, 'GET', '/api/customers')->assertOk();

    $this->travel(31)->minutes();
    conPanel($this, $panel, 'GET', '/api/customers')->assertUnauthorized();
    $this->artisan('demo:negocios', ['--limpiar' => true])->assertSuccessful();

    expect(DB::table('tenants')->where('id', $panel->tenant)->exists())->toBeFalse()->and(DB::table('users')->where('tenant_id', $panel->tenant)->count())->toBe(0)
        ->and(DB::table('personal_access_tokens')->where('name', DemoBusinesses::TOKEN)->count())->toBe(0)
        ->and(DemoBusinesses::query()->count())->toBe(0);
});

it('al apagarlo se cierran en el momento los paneles abiertos', function () {
    encenderPanel();
    $panel = abrirPanel($this);
    DemoBusinesses::save(['panel' => false]);
    conPanel($this, $panel, 'GET', '/api/customers')->assertUnauthorized();
});

it('limita cuántos se abren por conexión, cuántos hay a la vez y cuántos cambios hace cada uno', function () {
    encenderPanel();
    DemoBusinesses::save(['max_changes' => 2, 'max_open' => 2, 'per_hour' => 3]);
    $panel = abrirPanel($this);
    $persona = fn (string $n) => ['first_name' => $n, 'last_name' => 'Vidal', 'phone' => '00000011' . strlen($n), 'email' => strtolower($n) . '@ejemplo.test'];
    conPanel($this, $panel, 'POST', '/api/customers', $persona('Nora'))->assertSuccessful();
    conPanel($this, $panel, 'POST', '/api/customers', $persona('Elisa'))->assertSuccessful();
    conPanel($this, $panel, 'POST', '/api/customers', $persona('Marta-Luz'))->assertStatus(429)->assertJsonPath('code', 'DEMO_LIMIT');

    $this->flushHeaders();
    app('auth')->forgetGuards();
    abrirPanel($this);
    $this->postJson('/api/web/demo/panel', ['rubro' => 'salon'])->assertStatus(503)->assertJsonPath('code', 'DEMO_BUSY');
    $this->postJson('/api/web/demo/panel', ['rubro' => 'salon'])->assertStatus(429);
});

it('no guarda en el registro de actividad ni en los ingresos', function () {
    encenderPanel();
    $panel = abrirPanel($this);
    expect(DB::table('subscriptions')->where('tenant_id', $panel->tenant)->count())->toBe(0)->and(DB::table('audit_events')->where('tenant_id', $panel->tenant)->count())->toBe(0);
});
