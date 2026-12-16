<?php

use App\Models\User;
use App\Support\Rls;
use App\Support\RlsAudit;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

afterEach(function () {
    Rls::clear();
    RlsAudit::reset();
});

function bypassAdmin(): User
{
    return User::forceCreate([
        'id' => (string) Str::uuid(), 'first_name' => 'Ana', 'last_name' => 'Plataforma', 'email' => 'rls.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
}

function bypassRows(): \Illuminate\Support\Collection
{
    return Rls::bypass(fn () => DB::table('platform_audit_logs')->where('action', RlsAudit::ACTION)->orderBy('number')->get())
        ->map(fn ($row) => (object) ((array) $row + ['data' => json_decode((string) $row->after_data, true)]));
}

describe('el acceso a todas las empresas no se queda encendido', function () {
    it('ninguna ruta de empresa termina la petición con el acceso a todas las empresas encendido', function () {
        $co = $this->company();
        $this->as($co->owner);

        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => in_array('GET', $route->methods(), true) && str_starts_with($route->uri(), 'api/') && !str_contains($route->uri(), '{'))
            ->map(fn ($route) => '/' . $route->uri())
            ->values();

        expect($routes->count())->toBeGreaterThan(100);

        $leaks = [];

        foreach ($routes as $uri) {
            $this->getJson($uri);
            $leaks = array_merge($leaks, RlsAudit::leaks());
        }

        expect($leaks)->toBe([]);
    });

    it('si una ruta de empresa lo deja encendido, se detecta y se vuelve a la empresa antes de terminar', function () {
        $co = $this->company();
        Route::middleware(['api', 'auth:sanctum'])->get('/api/prueba-fuga-de-acceso', function () {
            Rls::platform();

            return response()->json(['ok' => true]);
        });
        Route::middleware(['api', 'auth:sanctum'])->get('/api/prueba-fuga-mirar', fn () => response()->json(Rls::current()));
        Route::getRoutes()->refreshNameLookups();

        $this->as($co->owner)->getJson('/api/prueba-fuga-de-acceso')->assertOk();

        expect(RlsAudit::leaks())->toBe(['api/prueba-fuga-de-acceso'])
            ->and($this->getJson('/api/prueba-fuga-mirar')->json('bypass'))->toBeFalse();
    });
});

describe('cada uso del acceso a todas las empresas queda en la bitácora', function () {
    it('una persona de la plataforma queda anotada con su ruta, una vez por hora y ruta', function () {
        $admin = bypassAdmin();

        $this->as($admin)->getJson('/api/admin/audit?from=2020-01-01')->assertOk();
        $this->as($admin)->getJson('/api/admin/audit?from=2020-01-01')->assertOk();

        $rows = bypassRows()->where('actor_user_id', $admin->id)->values();
        expect($rows)->toHaveCount(1)
            ->and($rows[0]->entity_label)->toBe('GET api/admin/audit')
            ->and($rows[0]->data['motivo'])->toBe('usuario de la plataforma')
            ->and($rows[0]->code)->toMatch('/^PLT-\d{6}$/');

        $this->travel(61)->minutes();
        $this->as($admin)->getJson('/api/admin/audit?from=2020-01-01')->assertOk();
        expect(bypassRows()->where('actor_user_id', $admin->id))->toHaveCount(2);
    });

    it('una ruta de empresa que entra a todas las empresas anota desde dónde, con la persona y la empresa, sin mezclarla con las acciones de la plataforma', function () {
        $co = $this->company();

        Route::middleware(['api', 'auth:sanctum'])->get('/api/prueba-acceso-de-un-momento', fn () => response()->json(['n' => Rls::bypass(fn () => DB::table('tenants')->count())]));
        Route::getRoutes()->refreshNameLookups();

        $this->as($co->owner)->getJson('/api/prueba-acceso-de-un-momento')->assertOk();
        $this->as($co->owner)->getJson('/api/prueba-acceso-de-un-momento')->assertOk();

        $rows = bypassRows()->where('entity_label', 'GET api/prueba-acceso-de-un-momento')->values();
        expect($rows)->toHaveCount(1)
            ->and($rows[0]->actor_user_id)->toBeNull()
            ->and($rows[0]->data['usuario'])->toContain($co->owner->id)
            ->and($rows[0]->tenant_id)->toBe($co->tenant->id)
            ->and($rows[0]->data['activaciones'])->toBe(1)
            ->and(array_key_first($rows[0]->data['desde']))->toStartWith('tests/Feature/Rls/BypassDePlataformaTest.php:');
    });

    it('una ruta de empresa que no lo usa no deja nada', function () {
        $co = $this->company();
        $before = bypassRows()->count();

        Route::middleware(['api', 'auth:sanctum'])->get('/api/prueba-sin-acceso', fn () => response()->json(['n' => DB::table('customers')->count()]));
        Route::getRoutes()->refreshNameLookups();

        $this->as($co->owner)->getJson('/api/prueba-sin-acceso')->assertOk();

        expect(bypassRows()->count())->toBe($before);
    });

    it('una tarea programada deja una sola entrada al día', function () {
        foreach ([1, 2] as $vez) {
            Rls::commandStarted('subscriptions:expire');
            Artisan::call('subscriptions:expire');
            Rls::commandFinished();
        }

        $rows = bypassRows()->where('entity_label', 'subscriptions:expire')->values();
        expect($rows)->toHaveCount(1)
            ->and($rows[0]->actor_type)->toBe('system')
            ->and($rows[0]->data['tipo'])->toBe('tarea')
            ->and($rows[0]->data['motivo'])->toBe('tarea de consola');
    });

    it('la bitácora la muestra con palabras', function () {
        $admin = bypassAdmin();
        $this->as($admin)->getJson('/api/admin/audit?from=2020-01-01')->assertOk();

        $events = $this->as($admin)->getJson('/api/admin/audit?from=2020-01-01')->assertOk()->json('events');
        $event = collect($events)->firstWhere('action', RlsAudit::ACTION);

        expect($event)->not->toBeNull()
            ->and(json_encode($event, JSON_UNESCAPED_UNICODE))->toContain('todas las empresas');
    });
});
