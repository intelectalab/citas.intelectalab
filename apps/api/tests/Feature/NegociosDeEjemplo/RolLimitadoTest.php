<?php

use App\Support\DemoBusinesses;
use App\Support\Rls;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/ayudas.php';

const ROL_LIMITADO = 'erp_ejemplos_test';

afterEach(function () {
    DB::unprepared('RESET ROLE');
    Rls::clear();
});

it('se crea, se usa y se borra con el rol limitado con que entra el servidor', function () {
    $file = base_path('../../deploy/base-docker/initdb/rol-app.psql');
    $pdo = DB::connection()->getPdo();
    $sql = implode("\n", array_filter(explode("\n", (string) file_get_contents($file)), fn ($line) => !str_starts_with($line, '\\')));
    DB::unprepared(strtr($sql, [":'app'" => $pdo->quote(ROL_LIMITADO), ":'pass'" => $pdo->quote(''), ":'owner'" => $pdo->quote(DB::selectOne('select current_user as name')->name)]));
    encenderPanel();
    DB::unprepared('SET ROLE ' . ROL_LIMITADO);
    expect(DB::selectOne('select rolsuper or rolbypassrls as libre from pg_roles where rolname = current_user')->libre)->toBeFalse();

    DemoBusinesses::rebuild('salon');
    $this->getJson('/api/public/booking/ejemplo--salon')->assertOk()->assertJsonPath('demo', true);
    $this->getJson('/api/public/booking/ejemplo--salon/catalog')->assertOk();

    $panel = abrirPanel($this);
    $clientes = conPanel($this, $panel, 'GET', '/api/customers')->assertOk()->json();
    expect($clientes['data'] ?? $clientes)->not->toBeEmpty();
    conPanel($this, $panel, 'GET', '/api/home')->assertOk();

    expect(DemoBusinesses::cleanup(true))->toBe(1)->and(DemoBusinesses::removeAll())->toBe(1);
    DB::unprepared('RESET ROLE');
    expect(DB::table('tenants')->where('is_demo', true)->count())->toBe(0)->and(DB::table('customers')->where('tenant_id', $panel->tenant)->count())->toBe(0);
});
