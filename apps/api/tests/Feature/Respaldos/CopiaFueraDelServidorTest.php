<?php

use App\Models\Backup;
use App\Models\User;
use App\Support\Backups\OffsiteCopy;
use App\Support\Backups\Snapshot;
use App\Support\Backups\TenantBackups;
use App\Support\Files;
use App\Support\Rls;
use Illuminate\Encryption\Encrypter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once dirname(__DIR__) . '/Rls/helpers.php';

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('s3');
    config(['filesystems.offsite_disk' => 's3']);
    $this->co = $this->company(['name' => 'Salón Aurora']);
    $this->admin = copiaAdmin();
});

afterEach(function () {
    superRole();
    Rls::clear();
});

function copiaAdmin(): User
{
    return User::forceCreate([
        'id' => (string) Str::uuid(),
        'first_name' => 'Gerente', 'last_name' => 'Plataforma', 'email' => 'copia.' . Str::lower(Str::random(5)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
}

function copiaEncender(): void
{
    DB::table('platform_integrations')->insert([
        'id' => (string) Str::uuid(), 'kind' => 'backup_storage', 'provider' => 's3', 'mode' => 'production', 'status' => 'active',
        'settings' => json_encode(['bucket' => 'respaldos-prueba', 'region' => 'us-east-1', 'endpoint' => null, 'path_style' => false]),
        'credentials' => Crypt::encryptString(json_encode(['key' => 'AKIATEST', 'secret' => 'secreto-de-prueba'])),
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

function copiaClienta(string $tenantId, string $nombre): string
{
    $id = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $id, 'tenant_id' => $tenantId, 'code' => 'C-' . Str::random(6), 'first_name' => $nombre, 'last_name' => 'Copia']);

    return $id;
}

function copiaRespaldoAutomatico(string $tenantId): Backup
{
    $tenant = App\Models\Tenant::findOrFail($tenantId);
    $backup = TenantBackups::request($tenant, null, Backup::AUTO, false);
    Rls::asTenant($tenantId, fn () => TenantBackups::execute($backup->id));
    superRole();

    return Backup::withoutGlobalScopes()->find($backup->id);
}

it('sin claves la copia fuera del servidor está apagada y la consola lo sabe', function () {
    expect(OffsiteCopy::enabled())->toBeFalse();

    $lista = $this->as($this->admin)->getJson('/api/admin/backups?scope=tenant')->assertOk()
        ->assertJsonPath('offsite.enabled', false)->assertJsonPath('offsite.last_push_at', null)->assertJsonPath('offsite.key_notice', null)->json();

    $this->assertContrato($lista, 'respaldos-consola', 'AdminBackupCompanies');
    expect(Storage::disk('s3')->allFiles())->toBe([]);
});

it('con claves guardadas la consola avisa que la clave de la aplicación se guarda aparte', function () {
    copiaEncender();
    $respaldo = copiaRespaldoAutomatico($this->co->tenant->id);
    OffsiteCopy::push($respaldo);

    $lista = $this->as($this->admin)->getJson('/api/admin/backups?scope=tenant')->assertOk()
        ->assertJsonPath('offsite.enabled', true)->json();

    expect($lista['offsite']['key_notice'])->toContain('clave de la aplicación')->toContain('fuera de este servidor')
        ->and(Carbon\Carbon::parse($lista['offsite']['last_push_at'])->diffInMinutes(now(), true))->toBeLessThan(5);
    $this->assertContrato($lista, 'respaldos-consola', 'AdminBackupCompanies');
});

it('la plataforma guarda las claves del almacenamiento cifradas y no las devuelve', function () {
    $this->as($this->admin)->putJson('/api/admin/integrations/backup-storage', ['bucket' => 'mis-respaldos', 'region' => 'us-east-1', 'key' => 'AKIA1234567890', 'secret' => 'secreto-largo-9876'])
        ->assertOk()->assertJsonPath('backup_storage.on', true)->assertJsonPath('backup_storage.bucket', 'mis-respaldos')->assertJsonPath('backup_storage.secret_saved', '••••••••9876');

    $fila = DB::table('platform_integrations')->where('kind', 'backup_storage')->first();
    expect($fila->provider)->toBe('s3')->and($fila->credentials)->not->toContain('secreto-largo')->and(Crypt::decryptString($fila->credentials))->toContain('secreto-largo-9876')
        ->and(OffsiteCopy::enabled())->toBeTrue();

    $this->as($this->admin)->postJson('/api/admin/integrations/backup-storage/test')->assertOk()->assertJsonPath('ok', true);
    $this->as($this->admin)->deleteJson('/api/admin/integrations/backup-storage')->assertOk()->assertJsonPath('backup_storage.on', false);
    expect(OffsiteCopy::enabled())->toBeFalse();
});

it('con claves, el nocturno sube los archivos de cada empresa y de la plataforma', function () {
    copiaEncender();
    $cliente = copiaClienta($this->co->tenant->id, 'Marisol');

    Artisan::call('tenants:backup');
    superRole();

    $empresa = Backup::withoutGlobalScopes()->where('tenant_id', $this->co->tenant->id)->where('kind', 'auto')->first();
    $plataforma = Backup::withoutGlobalScopes()->where('scope', 'platform')->where('kind', 'auto')->first();
    $disco = Storage::disk('s3');

    expect($empresa->status)->toBe('ready')->and($empresa->offsite_at)->not->toBeNull()
        ->and($disco->exists("tenant/{$this->co->tenant->id}/{$empresa->id}/data.json.gz.enc"))->toBeTrue()
        ->and($disco->exists("tenant/{$this->co->tenant->id}/{$empresa->id}/datos.xlsx.enc"))->toBeTrue()
        ->and($disco->exists("tenant/{$this->co->tenant->id}/{$empresa->id}/manifest.json"))->toBeTrue()
        ->and($plataforma->offsite_at)->not->toBeNull()
        ->and($disco->exists("platform/platform/{$plataforma->id}/data.json.gz.enc"))->toBeTrue()
        ->and($disco->get("tenant/{$this->co->tenant->id}/{$empresa->id}/data.json.gz.enc"))->toBe(Files::disk()->get($empresa->path));

    $manifiesto = json_decode($disco->get("tenant/{$this->co->tenant->id}/{$empresa->id}/manifest.json"), true);
    expect($manifiesto['id'])->toBe($empresa->id)->and($manifiesto['scope'])->toBe('tenant')->and($manifiesto['tenant_id'])->toBe($this->co->tenant->id)
        ->and($manifiesto['tenant_name'])->toBe('Salón Aurora')->and($manifiesto['migrations'])->not->toBeEmpty();
});

it('no vuelve a subir lo que ya subió ni sube los manuales', function () {
    copiaEncender();
    $auto = copiaRespaldoAutomatico($this->co->tenant->id);
    $manual = TenantBackups::request($this->co->tenant, $this->co->owner, Backup::MANUAL, false);
    Rls::asTenant($this->co->tenant->id, fn () => TenantBackups::execute($manual->id));
    superRole();

    $primera = OffsiteCopy::pushPending();
    Storage::disk('s3')->delete("tenant/{$this->co->tenant->id}/{$auto->id}/datos.xlsx.enc");
    $segunda = OffsiteCopy::pushPending();

    expect($primera['uploaded'])->toBe(1)->and($segunda['uploaded'])->toBe(0)
        ->and(Storage::disk('s3')->exists("tenant/{$this->co->tenant->id}/{$manual->id}/manifest.json"))->toBeFalse()
        ->and(Storage::disk('s3')->exists("tenant/{$this->co->tenant->id}/{$auto->id}/datos.xlsx.enc"))->toBeFalse();
});

it('si la subida falla queda en los errores del sistema y el respaldo sigue listo', function () {
    copiaEncender();
    $roto = Mockery::mock(FilesystemAdapter::class);
    $roto->shouldReceive('writeStream')->andThrow(new RuntimeException('Access Denied'));
    $roto->shouldReceive('put')->andThrow(new RuntimeException('Access Denied'));
    $roto->shouldReceive('deleteDirectory')->andReturn(true);
    Storage::set('s3', $roto);

    $respaldo = copiaRespaldoAutomatico($this->co->tenant->id);
    OffsiteCopy::push($respaldo);

    $respaldo = Backup::withoutGlobalScopes()->find($respaldo->id);
    expect($respaldo->status)->toBe('ready')->and($respaldo->offsite_at)->toBeNull()
        ->and(DB::table('error_logs')->where('message', 'like', '%copia fuera del servidor%')->exists())->toBeTrue()
        ->and(DB::table('platform_integration_logs')->where('kind', 'backup_storage')->where('ok', false)->exists())->toBeTrue();

    $estado = collect(App\Support\IntegrationStatus::platform())->firstWhere('key', 'backup_storage');
    expect($estado['state'])->toBe('error');
});

it('la lista de la integración dice si está encendida, apagada o con error', function () {
    expect(collect(App\Support\IntegrationStatus::platform())->firstWhere('key', 'backup_storage')['state'])->toBe('off');

    copiaEncender();

    expect(collect(App\Support\IntegrationStatus::platform())->firstWhere('key', 'backup_storage')['state'])->toBe('on');
});

it('backups:restore-from-copy --list muestra las copias sin descifrar nada', function () {
    copiaEncender();
    $respaldo = copiaRespaldoAutomatico($this->co->tenant->id);
    OffsiteCopy::push($respaldo);

    $codigo = Artisan::call('backups:restore-from-copy', ['--list' => true]);
    $salida = Artisan::output();

    expect($codigo)->toBe(0)->and($salida)->toContain($respaldo->id)->toContain('Salón Aurora')->toContain($respaldo->created_at->copy()->setTimezone('America/Lima')->format('d/m/Y'));
});

it('backups:restore-from-copy --list sin copias o sin claves lo dice claro', function () {
    expect(Artisan::call('backups:restore-from-copy', ['--list' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('no está encendida');

    copiaEncender();

    expect(Artisan::call('backups:restore-from-copy', ['--list' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('No hay copias');
});

it('con --id restaura la empresa desde la copia usando una clave distinta a la de la aplicación', function () {
    copiaEncender();
    $tenantId = $this->co->tenant->id;
    $cliente = copiaClienta($tenantId, 'Marisol');
    $respaldo = copiaRespaldoAutomatico($tenantId);
    OffsiteCopy::push($respaldo);

    $otra = 'base64:' . base64_encode(random_bytes(32));
    $encrypter = new Encrypter(base64_decode(substr($otra, 7)), config('app.cipher'));
    foreach (['data.json.gz.enc', 'datos.xlsx.enc', 'files.json.enc'] as $archivo) {
        $ruta = "tenant/{$tenantId}/{$respaldo->id}/{$archivo}";
        $lineas = explode("\n", rtrim(substr((string) Storage::disk('s3')->get($ruta), strlen(App\Support\Backups\Vault::MAGIC)), "\n"));
        Storage::disk('s3')->put($ruta, App\Support\Backups\Vault::MAGIC . implode('', array_map(fn ($l) => $encrypter->encryptString(Crypt::decryptString($l)) . "\n", $lineas)));
    }
    $manifiesto = "tenant/{$tenantId}/{$respaldo->id}/manifest.json";
    Storage::disk('s3')->put($manifiesto, json_encode(['key_id' => App\Support\Backups\Vault::keyId($encrypter->getKey())] + json_decode(Storage::disk('s3')->get($manifiesto), true)));

    DB::table('customers')->where('id', $cliente)->delete();
    DB::table('backups')->where('tenant_id', $tenantId)->delete();
    Files::disk()->deleteDirectory("backups/{$tenantId}");
    expect(DB::table('customers')->where('id', $cliente)->exists())->toBeFalse();

    $sinClave = Artisan::call('backups:restore-from-copy', ['--id' => $respaldo->id, '--force' => true]);
    expect($sinClave)->toBe(1)->and(DB::table('customers')->where('id', $cliente)->exists())->toBeFalse()->and(Artisan::output())->toContain('--key');

    $codigo = Artisan::call('backups:restore-from-copy', ['--id' => $respaldo->id, '--key' => $otra, '--force' => true]);
    superRole();

    expect($codigo)->toBe(0)->and(DB::table('customers')->where('id', $cliente)->value('first_name'))->toBe('Marisol')
        ->and(Artisan::output())->toContain('Salón Aurora');
});

it('si la empresa de la copia no existe en este servidor lo dice y no cambia nada', function () {
    copiaEncender();
    $tenantId = $this->co->tenant->id;
    $respaldo = copiaRespaldoAutomatico($tenantId);
    OffsiteCopy::push($respaldo);
    DB::table('tenants')->where('id', $tenantId)->update(['deleted_at' => now()]);
    $antes = DB::table('backups')->count();

    $codigo = Artisan::call('backups:restore-from-copy', ['--id' => $respaldo->id, '--force' => true]);

    expect($codigo)->toBe(1)->and(Artisan::output())->toContain('no existe en este servidor')->toContain('copia completa de la base de datos')->and(DB::table('backups')->count())->toBe($antes);
});

it('pide confirmación antes de restaurar si no se usa --force', function () {
    copiaEncender();
    $tenantId = $this->co->tenant->id;
    $cliente = copiaClienta($tenantId, 'Marisol');
    $respaldo = copiaRespaldoAutomatico($tenantId);
    OffsiteCopy::push($respaldo);
    DB::table('customers')->where('id', $cliente)->delete();

    $this->artisan('backups:restore-from-copy', ['--id' => $respaldo->id])->expectsConfirmation('¿Restaurar esta copia?', 'no')->assertExitCode(1);

    expect(DB::table('customers')->where('id', $cliente)->exists())->toBeFalse();
});

it('restaura la plataforma desde la copia', function () {
    copiaEncender();
    $plataforma = App\Support\Backups\PlatformBackups::request(null, Backup::AUTO, false);
    App\Support\Backups\PlatformBackups::execute($plataforma->id);
    $plataforma = Backup::withoutGlobalScopes()->find($plataforma->id);
    OffsiteCopy::push($plataforma);
    DB::table('backups')->where('id', $plataforma->id)->delete();

    $codigo = Artisan::call('backups:restore-from-copy', ['--id' => $plataforma->id, '--force' => true]);

    expect($codigo)->toBe(0)->and(Artisan::output())->toContain('plataforma');
});

it('la retención del destino borra lo viejo pero guarda siempre las últimas copias', function () {
    copiaEncender();
    $disco = Storage::disk('s3');
    $tenantId = $this->co->tenant->id;
    $ids = [];

    foreach (range(1, 9) as $dia) {
        $id = (string) Str::uuid();
        $ids[$dia] = $id;
        $disco->put("tenant/{$tenantId}/{$id}/manifest.json", json_encode(['id' => $id, 'scope' => 'tenant', 'tenant_id' => $tenantId, 'tenant_name' => 'X', 'created_at' => now()->subDays(40 + $dia)->toIso8601String(), 'size_bytes' => 1, 'migrations' => []]));
        $disco->put("tenant/{$tenantId}/{$id}/data.json.gz.enc", 'x');
    }

    $borradas = OffsiteCopy::prune();

    expect($borradas)->toBe(2)->and($disco->exists("tenant/{$tenantId}/{$ids[9]}/data.json.gz.enc"))->toBeFalse()->and($disco->exists("tenant/{$tenantId}/{$ids[1]}/data.json.gz.enc"))->toBeTrue();
});
