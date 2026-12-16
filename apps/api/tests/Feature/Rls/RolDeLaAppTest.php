<?php

use App\Support\DatabaseOwner;
use App\Support\Rls;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/helpers.php';

afterEach(function () {
    superRole();
    Rls::clear();
});

function deployAppRole(string $role): void
{
    $file = base_path('../../deploy/base-docker/initdb/rol-app.psql');
    $pdo = DB::connection()->getPdo();
    $owner = DB::selectOne('select current_user as name')->name;
    $text = implode("\n", array_filter(explode("\n", (string) file_get_contents($file)), fn ($line) => !str_starts_with($line, '\\')));
    $sql = strtr($text, [
        ":'app'"   => $pdo->quote($role),
        ":'pass'"  => $pdo->quote(''),
        ":'owner'" => $pdo->quote($owner),
    ]);

    DB::unprepared($sql);
}

function refusedAs(string $sql): ?string
{
    try {
        DB::transaction(fn () => DB::statement($sql));
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }

    return null;
}

describe('el rol con que entra la aplicación', function () {
    it('el script de despliegue lo deja sin poder apagar la protección ni borrar sus reglas', function () {
        $a = $this->company();
        $b = $this->company();
        $this->customer($a->tenant, 'Ana');
        $this->customer($b->tenant, 'Beto');

        deployAppRole('erp_app_user_test');
        deployAppRole('erp_app_user_test');

        $role = DB::selectOne("select rolsuper, rolbypassrls, rolcreaterole, rolcreatedb, rolcanlogin from pg_roles where rolname = 'erp_app_user_test'");
        expect($role->rolsuper)->toBeFalse()->and($role->rolbypassrls)->toBeFalse()
            ->and($role->rolcreaterole)->toBeFalse()->and($role->rolcreatedb)->toBeFalse()->and($role->rolcanlogin)->toBeTrue();

        DB::statement('create table rol_app_tabla_nueva (id int)');
        DB::unprepared('SET ROLE erp_app_user_test');

        expect(refusedAs('alter table customers disable row level security'))->toBe('42501')
            ->and(refusedAs('alter table customers no force row level security'))->toBe('42501')
            ->and(refusedAs('drop policy tenant_isolation on customers'))->toBe('42501')
            ->and(refusedAs('alter policy tenant_isolation on customers using (true)'))->toBe('42501')
            ->and(refusedAs('drop table customers'))->toBe('42501')
            ->and(refusedAs('create table rol_app_intruso (id int)'))->toBe('42501')
            ->and(DB::table('pg_auth_members as m')->join('pg_roles as r', 'r.oid', '=', 'm.roleid')->whereRaw("m.member = 'erp_app_user_test'::regrole")->pluck('r.rolname')->all())->toBe(['marketplace_reader']);

        Rls::tenant($a->tenant->id);
        DB::table('customers')->insert(newCustomer($a->tenant->id, 'Carla'));
        expect(visible('customers'))->toBe(2)
            ->and(visible('customers', $b->tenant->id))->toBe(0)
            ->and(DB::table('rol_app_tabla_nueva')->count())->toBe(0)
            ->and(DB::selectOne("select nextval('platform_audit_logs_number_seq') as n")->n)->toBeGreaterThan(0);

        $check = DatabaseOwner::check();
        expect($check['role'])->toBe('erp_app_user_test')
            ->and($check['owned_tables'])->toBe(0)
            ->and($check['disable_rls'])->toBeTrue()
            ->and($check['drop_policy'])->toBeTrue()
            ->and(DatabaseOwner::safe($check))->toBeTrue();
    });

    it('la revisión avisa si la aplicación entra con el dueño de las tablas', function () {
        $check = DatabaseOwner::check();

        expect(DatabaseOwner::safe($check))->toBeFalse()
            ->and($check['disable_rls'])->toBeFalse();
        expect(DB::selectOne("select relrowsecurity from pg_class where relname = 'customers'")->relrowsecurity)->toBeTrue();
    });

    it('las migraciones entran con el rol dueño y lo demás con el de la aplicación', function () {
        $name = config('database.default');
        $user = config("database.connections.{$name}.username");

        expect(DatabaseOwner::settingsFor('migrate'))->toBeNull()
            ->and(DatabaseOwner::useFor('migrate'))->toBeFalse();

        config(['database.owner.username' => 'dueno_prueba', 'database.owner.password' => 'clave']);

        expect(DatabaseOwner::needs('migrate'))->toBeTrue()
            ->and(DatabaseOwner::needs('migrate:fresh'))->toBeTrue()
            ->and(DatabaseOwner::needs('db:seed'))->toBeTrue()
            ->and(DatabaseOwner::needs('queue:work'))->toBeFalse()
            ->and(DatabaseOwner::needs('schedule:run'))->toBeFalse()
            ->and(DatabaseOwner::useFor('queue:work'))->toBeFalse()
            ->and(config("database.connections.{$name}.username"))->toBe($user)
            ->and(DatabaseOwner::settingsFor('migrate'))->toBe([
                "database.connections.{$name}.username" => 'dueno_prueba',
                "database.connections.{$name}.password" => 'clave',
            ]);
    });
});
