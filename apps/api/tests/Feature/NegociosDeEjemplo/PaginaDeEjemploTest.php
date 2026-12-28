<?php

use App\Models\BusinessType;
use App\Models\Tenant;
use App\Support\DemoBusinesses;
use App\Support\Marketplace;
use App\Support\Messaging;
use App\Support\Microsite;
use App\Support\PlatformMail;
use App\Support\PublicBooking;
use App\Support\Rls;
use App\Support\WhatsApp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

require_once __DIR__ . '/ayudas.php';

function reservaDeEjemplo(object $test, Tenant $tenant): array
{
    $base = "/api/public/booking/{$tenant->slug}";
    $catalogo = $test->getJson("{$base}/catalog")->assertOk()->json();
    $servicio = DB::table('services')->where('tenant_id', $tenant->id)->where('online_booking', true)->where('kind', 'individual')->orderBy('code')->first();
    $sede = DB::table('branches')->where('tenant_id', $tenant->id)->value('id');
    expect($catalogo)->not->toBeEmpty();

    foreach (range(1, 7) as $dia) {
        $fecha = now('America/Lima')->addDays($dia)->toDateString();
        $horas = $test->getJson("{$base}/availability?" . http_build_query(['service_id' => $servicio->id, 'branch_id' => $sede, 'date' => $fecha]))->assertOk()->json();
        preg_match('/"(\d{2}:\d{2})"/', json_encode($horas['slots'] ?? $horas), $hora);

        if ($hora) {
            return [
                'service_id' => $servicio->id, 'branch_id' => $sede, 'starts_at' => "{$fecha}T{$hora[1]}", 'first_name' => 'Curiosa', 'last_name' => 'De Paso',
                'phone' => '987654321', 'email' => 'curiosa@correo.test', 'document_number' => '45678912', 'accept_privacy' => true, 'marketing' => true, 'request_key' => (string) Str::uuid(),
            ];
        }
    }

    throw new RuntimeException('El negocio de ejemplo no tiene horarios libres.');
}

it('no muestra ningún negocio de ejemplo mientras está apagado', function () {
    $tenant = negociosDeEjemplo();
    DemoBusinesses::save(['page' => false]);

    $this->getJson("/api/public/booking/{$tenant->slug}")->assertNotFound();
    expect($this->getJson('/api/web/demo')->assertOk()->json('examples'))->toBe(['businesses' => [], 'panel' => false, 'minutes' => 30, 'captcha_site_key' => null]);
});

it('abre la página de cada rubro con servicios, equipo y horarios inventados', function () {
    DemoBusinesses::save(['page' => true]);
    $hechos = DemoBusinesses::rebuild();
    $rubros = BusinessType::where('status', 'active')->where('slug', '!=', 'generic')->pluck('slug')->sort()->values()->all();
    expect(collect($hechos)->sort()->values()->all())->toBe($rubros);

    foreach ($this->getJson('/api/web/demo')->assertOk()->json('examples.businesses') as $negocio) {
        $slug = Str::after($negocio['path'], '/reservar/');
        $pagina = $this->getJson("/api/public/booking/{$slug}")->assertOk()->json();
        expect($pagina['demo'])->toBeTrue()->and($pagina['open'])->toBeTrue()->and($pagina['portal_signup'])->toBeFalse()->and($pagina['services_online'])->toBeGreaterThan(0)
            ->and($pagina['page']['cover_url'])->not->toBeNull()->and($pagina['marketplace_url'])->toBeNull();
        $this->assertContrato($pagina, 'reserva', 'PublicBookingInfo');
        $sitio = $this->getJson("/api/public/booking/{$slug}/site")->assertOk()->json();
        $this->assertContrato($sitio, 'micrositio', 'PublicSite');
        expect($sitio['active'])->toBeTrue()->and($sitio['team'])->toHaveCount(2)->and($sitio['faq'])->toHaveCount(3);
    }
});

it('simula la reserva completa sin guardar ni avisar nada', function () {
    $tenant = negociosDeEjemplo();
    Http::fake();
    $datos = reservaDeEjemplo($this, $tenant);
    $antes = fotoDeTablas();
    PlatformMail::$outbox = [];

    $apartado = $this->postJson("/api/public/booking/{$tenant->slug}/hold", array_intersect_key($datos, array_flip(['service_id', 'branch_id', 'starts_at'])))->assertOk();
    expect($apartado->json())->toHaveKey('hold');
    $respuesta = $this->postJson("/api/public/booking/{$tenant->slug}/appointments", $datos)->assertCreated()->json();

    expect($respuesta)->toHaveKeys(['id', 'code'])->and(DB::table('appointments')->where('id', $respuesta['id'])->exists())->toBeFalse()
        ->and(fotoDeTablas())->toBe($antes)->and(PlatformMail::$outbox)->toBe([]);
    Http::assertNothingSent();
});

it('rechaza la reserva simulada si el horario no existe', function () {
    $tenant = negociosDeEjemplo();
    $datos = ['starts_at' => now('America/Lima')->addDays(2)->toDateString() . 'T03:00'] + reservaDeEjemplo($this, $tenant);

    expect($this->postJson("/api/public/booking/{$tenant->slug}/appointments", $datos)->status())->toBeGreaterThanOrEqual(400);
});

it('cierra todo lo demás de un negocio de ejemplo', function (string $metodo, string $ruta) {
    $tenant = negociosDeEjemplo();
    $ruta = strtr($ruta, ['{slug}' => $tenant->slug, '{code}' => $tenant->code]);

    expect($this->json($metodo, $ruta, ['contact' => 'x@y.test'])->status())->toBeIn([403, 404, 405, 422]);
    expect(DB::table('messages')->where('tenant_id', $tenant->id)->where('status', 'sent')->count())->toBe(0);
})->with([
    ['POST', '/api/public/booking/{slug}/review-link'], ['POST', '/api/public/booking/{slug}/blog/algo/view'], ['GET', '/api/public/booking/{slug}/app'],
    ['GET', '/api/public/link/{slug}'], ['POST', '/api/public/link/{slug}/visit'], ['GET', '/api/kiosk/{code}'], ['GET', '/api/complaints-book/{code}'], ['GET', '/api/signup-info/{code}'],
]);

it('no deja crear cuentas ni ingresar en un negocio de ejemplo', function () {
    $tenant = negociosDeEjemplo();
    $this->postJson('/api/register-customer', ['tenant_slug' => $tenant->slug, 'first_name' => 'Ana', 'last_name' => 'Paz', 'email' => 'ana@correo.test', 'phone' => '987654321', 'password' => 'clave-de-prueba-123', 'password_confirmation' => 'clave-de-prueba-123', 'accept_privacy' => true]);
    expect(DB::table('customers')->where('email', 'ana@correo.test')->exists())->toBeFalse();
});

it('bloquea en el servidor el correo, WhatsApp, SMS, avisos del celular y toda llamada a otro servicio', function () {
    $tenant = negociosDeEjemplo();
    Http::fake();
    $enviados = 0;
    Illuminate\Support\Facades\Event::listen(Illuminate\Mail\Events\MessageSent::class, function () use (&$enviados) {
        $enviados++;
    });
    DB::table('tenant_integrations')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'kind' => 'whatsapp', 'provider' => 'meta', 'status' => 'connected', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);

    expect(Messaging::emailConfig($tenant->id))->toBeNull()->and(WhatsApp::config($tenant->id))->toBeNull()->and(App\Support\Sms::config($tenant->id))->toBeNull();
    PlatformMail::$outbox = [];
    PlatformMail::send('alguien@correo.test', 'Hola', 'Texto', $tenant);
    expect(PlatformMail::trySend('alguien@correo.test', 'Hola', 'Texto', $tenant))->toBeFalse()->and(PlatformMail::$outbox)->toBe([]);

    Rls::asTenant($tenant->id, function () {
        PlatformMail::send('alguien@correo.test', 'Hola', 'Texto');
        Mail::raw('Texto', fn ($mail) => $mail->to('alguien@correo.test')->subject('Hola'));
        expect(fn () => Http::post('https://api.culqi.com/v2/charges', ['amount' => 100]))->toThrow(Illuminate\Http\Client\ConnectionException::class);
    });
    expect(PlatformMail::$outbox)->toBe([])->and($enviados)->toBe(0);
    Http::assertNothingSent();

    Mail::raw('Texto', fn ($mail) => $mail->to('alguien@correo.test')->subject('Hola'));
    expect($enviados)->toBe(1);
});

it('queda fuera de Google, del mapa del sitio, del buscador y de los ingresos', function () {
    $tenant = negociosDeEjemplo();
    encenderTodos();

    expect(Microsite::indexed($tenant))->toBeFalse()->and(Marketplace::eligible($tenant))->toBeFalse()
        ->and(json_encode($this->getJson('/api/public/sites/sitemap')->json()))->not->toContain($tenant->slug)
        ->and(DB::table('subscriptions')->where('tenant_id', $tenant->id)->count())->toBe(0)
        ->and(DB::table('saas_events')->where('tenant_id', $tenant->id)->count())->toBe(0)
        ->and(DB::table('audit_events')->where('tenant_id', $tenant->id)->count())->toBe(0);
});

function encenderTodos(): void
{
    Microsite::saveRollout('all', []);
}

it('no aparece entre las empresas de la consola y no cambia las cuentas', function () {
    $co = $this->company();
    $tenant = negociosDeEjemplo();
    Rls::clear();

    expect(Tenant::pluck('id')->all())->toBe([$co->tenant->id])->and(Tenant::find($tenant->id))->toBeNull()
        ->and(Rls::asTenant($tenant->id, fn () => Tenant::find($tenant->id)?->id))->toBe($tenant->id)
        ->and($tenant->is_demo)->toBeTrue()->and($tenant->subdomain)->toBeNull();
});

it('se renueva sin duplicar y se borra sin dejar rastro', function () {
    $primero = negociosDeEjemplo();
    DemoBusinesses::rebuild('salon');
    $segundo = DemoBusinesses::visible($primero->slug);
    expect($segundo->id)->not->toBe($primero->id)->and(DemoBusinesses::query()->count())->toBe(1);

    $this->artisan('demo:negocios', ['--borrar' => true])->assertSuccessful();
    $tablas = array_column(DB::select("select c.table_name from information_schema.columns c join information_schema.tables t using (table_schema, table_name) where c.table_schema = 'public' and c.column_name = 'tenant_id' and t.table_type = 'BASE TABLE' and c.table_name <> 'platform_audit_logs'"), 'table_name');

    foreach ($tablas as $tabla) {
        expect(DB::table($tabla)->whereIn('tenant_id', [$primero->id, $segundo->id])->count())->toBe(0, $tabla);
    }

    expect(DB::table('tenants')->where('is_demo', true)->count())->toBe(0);
});

it('nunca borra una empresa de verdad', function () {
    $co = $this->company();
    expect(fn () => DemoBusinesses::remove($co->tenant->id))->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect(DB::table('tenants')->where('id', $co->tenant->id)->exists())->toBeTrue();
});

it('no usa celulares ni correos que puedan ser de alguien', function () {
    $tenant = negociosDeEjemplo();
    $personas = DB::table('customers')->where('tenant_id', $tenant->id)->get();
    expect($personas)->not->toBeEmpty();

    foreach ($personas as $persona) {
        expect($persona->phone)->toStartWith('000000')->and($persona->email)->toEndWith('@ejemplo.test');
    }
});
