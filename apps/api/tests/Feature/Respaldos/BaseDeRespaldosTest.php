<?php

use App\Models\Backup;
use App\Support\Access;
use App\Support\Rls;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require_once dirname(__DIR__) . '/Rls/helpers.php';

afterEach(function () {
    superRole();
    Rls::clear();
});

function respaldo(?string $tenantId, string $scope = 'tenant'): array
{
    return [
        'id' => (string) Str::uuid(), 'scope' => $scope, 'tenant_id' => $tenantId, 'kind' => 'manual', 'status' => 'ready',
        'size_bytes' => 10, 'schema_migrations' => json_encode([]), 'created_at' => now(), 'updated_at' => now(),
    ];
}

it('mientras se restaura, la empresa solo lee', function () {
    $co = $this->company();
    DB::table('tenants')->where('id', $co->tenant->id)->update(['restoring_since' => now()]);

    $this->as($co->owner)->postJson('/api/customers', ['first_name' => 'Ana'])
        ->assertStatus(423)
        ->assertJsonPath('code', 'TENANT_RESTORING')
        ->assertJsonPath('message', 'Estamos restaurando un respaldo. Vuelve a intentarlo en unos minutos.');
    $this->as($co->owner)->putJson('/api/customers/' . Str::uuid(), ['first_name' => 'Ana'])->assertStatus(423);
    $this->as($co->owner)->deleteJson('/api/customers/' . Str::uuid())->assertStatus(423);
    $this->as($co->owner)->getJson('/api/customers')->assertOk();
});

it('sin restauración en curso, la empresa escribe con normalidad', function () {
    $co = $this->company();

    $this->as($co->owner)->postJson('/api/customers', ['first_name' => 'Ana', 'last_name' => 'Torres'])->assertStatus(201);
});

it('una empresa que se restaura no frena a las demás', function () {
    $a = $this->company();
    $b = $this->company();
    DB::table('tenants')->where('id', $a->tenant->id)->update(['restoring_since' => now()]);

    $this->as($b->owner)->postJson('/api/customers', ['first_name' => 'Ana', 'last_name' => 'Torres'])->assertStatus(201);
});

it('el rol Administrador trae el permiso Respaldos y Recepción no', function () {
    $co = $this->company();
    $recepcion = $this->staff($co, 'reception');

    expect(Access::CATALOG['backups']['label'])->toBe('Respaldos')
        ->and(Access::all())->toContain('backups.manage')
        ->and(Access::allows($co->owner, 'backups.manage'))->toBeTrue()
        ->and(Access::allows($recepcion, 'backups.manage'))->toBeFalse()
        ->and(Access::factoryPermissions('reception'))->not->toContain('backups.manage')
        ->and(Access::factoryPermissions('manager'))->not->toContain('backups.manage');

    Access::ensureRoles($co->tenant);
    $ids = Access::permissionIds();
    expect(DB::table('permissions')->where('name', 'backups.manage')->exists())->toBeTrue()
        ->and(isset($ids['backups.manage']))->toBeTrue();
});

it('la tabla de respaldos y la de borrados existen con sus columnas', function () {
    expect(Schema::hasColumns('backups', ['id', 'scope', 'tenant_id', 'kind', 'status', 'path', 'excel_path', 'files_path', 'size_bytes', 'schema_migrations', 'created_by', 'error', 'started_at', 'finished_at', 'expires_at', 'restored_at', 'created_at', 'updated_at']))->toBeTrue()
        ->and(Schema::hasColumns('data_erasures', ['id', 'tenant_id', 'table_name', 'row_id', 'created_at']))->toBeTrue()
        ->and(Schema::hasColumn('tenants', 'restoring_since'))->toBeTrue();
});

it('la empresa A no ve los respaldos de la empresa B', function () {
    $a = $this->company();
    $b = $this->company();
    DB::table('backups')->insert([respaldo($a->tenant->id), respaldo($b->tenant->id)]);

    Rls::tenant($a->tenant->id);
    expect(Backup::query()->pluck('tenant_id')->all())->toBe([$a->tenant->id]);

    Rls::tenant($b->tenant->id);
    expect(Backup::query()->pluck('tenant_id')->all())->toBe([$b->tenant->id]);
});

it('en la base, un respaldo de la plataforma solo lo ve la plataforma y cada empresa solo los suyos', function () {
    $a = $this->company();
    $b = $this->company();
    DB::table('backups')->insert([respaldo($a->tenant->id), respaldo($b->tenant->id), respaldo(null, 'platform')]);

    appRole();

    Rls::tenant($a->tenant->id);
    expect(visible('backups'))->toBe(1)
        ->and(DB::table('backups')->where('scope', 'platform')->count())->toBe(0)
        ->and(failsInsert(fn () => DB::table('backups')->insert(respaldo($b->tenant->id))))->toBeTrue()
        ->and(failsInsert(fn () => DB::table('backups')->insert(respaldo(null, 'platform'))))->toBeTrue();

    Rls::clear();
    expect(visible('backups'))->toBe(0);

    Rls::platform();
    expect(visible('backups'))->toBe(3)
        ->and(DB::table('backups')->where('scope', 'platform')->count())->toBe(1);
});

it('el registro de borrados queda protegido por empresa', function () {
    $a = $this->company();
    $b = $this->company();
    $fila = fn (string $tenantId) => ['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'table_name' => 'customers', 'row_id' => (string) Str::uuid(), 'created_at' => now()];
    DB::table('data_erasures')->insert([$fila($a->tenant->id), $fila($b->tenant->id)]);

    appRole();
    Rls::tenant($a->tenant->id);

    expect(visible('data_erasures'))->toBe(1)
        ->and(failsInsert(fn () => DB::table('data_erasures')->insert($fila($b->tenant->id))))->toBeTrue();
});
