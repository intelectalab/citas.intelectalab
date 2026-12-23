<?php

use App\Models\Backup;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Backups\Attachments;
use App\Support\Backups\OffsiteCopy;
use App\Support\Backups\Restorer;
use App\Support\Backups\Snapshot;
use App\Support\Backups\TenantBackups;
use App\Support\Backups\Vault;
use App\Support\Files;
use App\Support\Rls;
use App\Support\TenantDeletion;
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
    $this->co = $this->company(['name' => 'Spa Pendientes', 'modules_off' => []]);
});

afterEach(function () {
    superRole();
    Rls::clear();
});

function pmRespaldo(string $tenantId, string $kind = Backup::AUTO): Backup
{
    $backup = TenantBackups::request(Tenant::findOrFail($tenantId), null, $kind, false);
    Rls::asTenant($tenantId, fn () => TenantBackups::execute($backup->id));
    superRole();

    return Backup::withoutGlobalScopes()->find($backup->id);
}

function pmEncender(): void
{
    OffsiteCopy::save(['bucket' => 'respaldos-prueba', 'region' => 'us-east-1', 'endpoint' => null, 'path_style' => false], ['key' => 'AKIATEST', 'secret' => 'secreto-de-prueba']);
}

function pmClave(string $clave, array $anteriores = []): void
{
    config(['app.key' => $clave, 'app.previous_keys' => $anteriores]);
    app()->forgetInstance('encrypter');
    Crypt::clearResolvedInstance('encrypter');
}

function pmNuevaClave(): string
{
    return 'base64:' . base64_encode(random_bytes(32));
}

function pmAdmin(): User
{
    return User::forceCreate([
        'id' => (string) Str::uuid(),
        'first_name' => 'Gerente', 'last_name' => 'Plataforma', 'email' => 'pm.' . Str::lower(Str::random(5)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
}

it('un adjunto que no cambió se guarda una sola vez aunque haya varios respaldos', function () {
    $tenantId = $this->co->tenant->id;
    Files::disk()->put("care-records/{$tenantId}/ficha/foto.jpg", str_repeat('foto pesada ', 5000));

    $primero = pmRespaldo($tenantId);
    $segundo = pmRespaldo($tenantId);

    expect($primero->files_path)->toBe("backups/{$tenantId}/{$primero->id}/files.json")
        ->and(Files::disk()->allFiles(Attachments::blobs($tenantId)))->toHaveCount(1)
        ->and($segundo->size_bytes)->toBeLessThan($primero->size_bytes - 50000)
        ->and(Attachments::files($segundo))->toBe(['care-records/ficha/foto.jpg' => Attachments::blob($tenantId, hash('sha256', str_repeat('foto pesada ', 5000)))]);

    Files::disk()->put("care-records/{$tenantId}/ficha/otra.jpg", 'otra foto');
    $tercero = pmRespaldo($tenantId);

    expect(Files::disk()->allFiles(Attachments::blobs($tenantId)))->toHaveCount(2)
        ->and(array_keys(Attachments::files($tercero)))->toBe(['care-records/ficha/foto.jpg', 'care-records/ficha/otra.jpg']);
});

it('al borrar el respaldo que guardó el adjunto, el siguiente se queda con él y con su peso; al borrar el último se borra', function () {
    $tenantId = $this->co->tenant->id;
    $contenido = str_repeat('radiografía ', 4000);
    Files::disk()->put("care-records/{$tenantId}/ficha/rx.png", $contenido);

    $primero = pmRespaldo($tenantId, Backup::MANUAL);
    $segundo = pmRespaldo($tenantId, Backup::MANUAL);
    $antes = $segundo->size_bytes;
    $blob = Attachments::blob($tenantId, hash('sha256', $contenido));

    Rls::bypass(fn () => TenantBackups::erase($primero));

    expect(Files::disk()->exists($blob))->toBeTrue()
        ->and((int) DB::table('backups')->where('id', $segundo->id)->value('size_bytes'))->toBe($antes + strlen($contenido));

    Rls::bypass(fn () => TenantBackups::erase(Backup::withoutGlobalScopes()->find($segundo->id)));

    expect(Files::disk()->exists($blob))->toBeFalse();
});

it('restaurar y descargar funcionan con los adjuntos compartidos', function () {
    $tenantId = $this->co->tenant->id;
    Files::disk()->put("care-records/{$tenantId}/ficha/foto.txt", 'foto original');
    pmRespaldo($tenantId);
    $backup = pmRespaldo($tenantId);

    Files::disk()->put("care-records/{$tenantId}/ficha/foto.txt", 'foto cambiada');
    Files::disk()->put("care-records/{$tenantId}/ficha/nueva.txt", 'no estaba');

    $url = collect($this->as($this->co->owner)->getJson('/api/backups')->json())->firstWhere('id', $backup->id)['download_url'];
    $respuesta = $this->get($url)->assertOk();
    $zip = new ZipArchive();
    $zip->open($respuesta->baseResponse->getFile()->getPathname());
    expect($zip->getFromName('adjuntos/ficha/foto.txt'))->toBe('foto original');
    $zip->close();

    DB::table('backups')->where('id', $backup->id)->update(['status' => 'restoring']);
    $resultado = Restorer::restore(Backup::withoutGlobalScopes()->find($backup->id), $this->co->owner);
    superRole();

    expect($resultado['restored'])->toBeTrue()
        ->and(Files::disk()->get("care-records/{$tenantId}/ficha/foto.txt"))->toBe('foto original')
        ->and(Files::disk()->exists("care-records/{$tenantId}/ficha/nueva.txt"))->toBeFalse();
});

it('los respaldos viejos, con los adjuntos copiados enteros, se siguen descargando y restaurando', function () {
    $tenantId = $this->co->tenant->id;
    $backup = pmRespaldo($tenantId);
    $carpeta = "backups/{$tenantId}/{$backup->id}/files";
    Files::disk()->put("{$carpeta}/ficha/vieja.txt", 'adjunto viejo');
    DB::table('backups')->where('id', $backup->id)->update(['files_path' => $carpeta]);

    $url = collect($this->as($this->co->owner)->getJson('/api/backups')->json())->firstWhere('id', $backup->id)['download_url'];
    $zip = new ZipArchive();
    $zip->open($this->get($url)->assertOk()->baseResponse->getFile()->getPathname());
    expect($zip->getFromName('adjuntos/ficha/vieja.txt'))->toBe('adjunto viejo');
    $zip->close();

    DB::table('backups')->where('id', $backup->id)->update(['status' => 'restoring']);
    Restorer::restore(Backup::withoutGlobalScopes()->find($backup->id), $this->co->owner);
    superRole();

    expect(Files::disk()->get("care-records/{$tenantId}/ficha/vieja.txt"))->toBe('adjunto viejo');
});

it('la copia fuera del servidor tampoco sube dos veces el mismo adjunto y se recupera bien', function () {
    pmEncender();
    $tenantId = $this->co->tenant->id;
    Files::disk()->put("care-records/{$tenantId}/ficha/foto.txt", 'foto en la nube');
    $uno = pmRespaldo($tenantId);
    OffsiteCopy::push($uno);
    $dos = pmRespaldo($tenantId);
    OffsiteCopy::push($dos);

    expect(Storage::disk('s3')->allFiles("tenant/{$tenantId}/blobs"))->toHaveCount(1)
        ->and(Storage::disk('s3')->exists("tenant/{$tenantId}/{$dos->id}/files.json.enc"))->toBeTrue();

    DB::table('backups')->where('tenant_id', $tenantId)->delete();
    Files::disk()->deleteDirectory("backups/{$tenantId}");
    Files::disk()->deleteDirectory("care-records/{$tenantId}");
    pmAdmin();

    expect(Artisan::call('backups:restore-from-copy', ['--id' => $dos->id, '--force' => true]))->toBe(0);
    superRole();

    expect(Files::disk()->get("care-records/{$tenantId}/ficha/foto.txt"))->toBe('foto en la nube');
});

it('la limpieza de la copia fuera del servidor borra los adjuntos que ya nadie usa', function () {
    pmEncender();
    $tenantId = $this->co->tenant->id;
    Storage::disk('s3')->put("tenant/{$tenantId}/blobs/huerfano", 'sin dueño');
    Storage::disk('s3')->put("tenant/{$tenantId}/blobs/usado", 'con dueño');
    $this->travel(2)->days();
    $copia = (string) Str::uuid();
    Storage::disk('s3')->put("tenant/{$tenantId}/{$copia}/manifest.json", json_encode(['id' => $copia, 'scope' => 'tenant', 'tenant_id' => $tenantId, 'created_at' => now()->toIso8601String()]));
    Storage::disk('s3')->put("tenant/{$tenantId}/{$copia}/files.json", json_encode(['a.txt' => ['hash' => 'usado', 'size' => 9]]));

    OffsiteCopy::prune();

    expect(Storage::disk('s3')->exists("tenant/{$tenantId}/blobs/huerfano"))->toBeFalse()
        ->and(Storage::disk('s3')->exists("tenant/{$tenantId}/blobs/usado"))->toBeTrue();
});

it('el respaldo se arma por partes cifradas y se lee igual; uno cortado no se acepta', function () {
    $escritor = Vault::writer();
    $grande = random_bytes(Vault::CHUNK + 300000);
    $escritor->write('{"texto":"');
    $escritor->write(base64_encode($grande));
    $escritor->write('"}');
    Vault::store(Files::disk(), 'prueba/data.enc', $escritor->finish());

    $contenido = (string) Files::disk()->get('prueba/data.enc');
    $lineas = explode("\n", rtrim(substr($contenido, strlen(Vault::MAGIC)), "\n"));

    expect(str_starts_with($contenido, Vault::MAGIC))->toBeTrue()
        ->and(count($lineas))->toBeGreaterThan(2)
        ->and(json_decode(Vault::open(Files::disk(), 'prueba/data.enc'), true)['texto'])->toBe(base64_encode($grande));

    array_pop($lineas);
    Files::disk()->put('prueba/cortado.enc', Vault::MAGIC . implode("\n", $lineas) . "\n");

    expect(fn () => Vault::open(Files::disk(), 'prueba/cortado.enc'))->toThrow(RuntimeException::class, Vault::BROKEN);
});

it('el respaldo de la empresa se guarda en el formato por partes y los del formato anterior se siguen leyendo', function () {
    $tenantId = $this->co->tenant->id;
    DB::table('customers')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'code' => 'PM-1', 'first_name' => 'Rosa', 'last_name' => 'Partes']);
    $backup = pmRespaldo($tenantId);

    expect(str_starts_with((string) Files::disk()->get($backup->path), Vault::MAGIC))->toBeTrue();

    $datos = Snapshot::read($backup);
    expect(array_column($datos['tables']['customers'], 'first_name'))->toContain('Rosa');

    $json = json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    Files::disk()->put($backup->path, Crypt::encryptString((string) gzencode($json, 6)));

    expect(array_column(Snapshot::read($backup)['tables']['customers'], 'first_name'))->toContain('Rosa');
});

it('si cambia la clave de la aplicación, la consola y el comando lo avisan en vez de apagar la copia en silencio', function () {
    $vieja = config('app.key');
    pmEncender();
    $backup = pmRespaldo($this->co->tenant->id);
    OffsiteCopy::push($backup);

    $admin = pmAdmin();
    expect(OffsiteCopy::keyWarning())->toBeNull();

    pmClave(pmNuevaClave());

    expect(OffsiteCopy::enabled())->toBeFalse()
        ->and(OffsiteCopy::locked())->toBeTrue();

    $lista = $this->as($admin)->getJson('/api/admin/backups?scope=tenant')->assertOk()->json();
    expect($lista['offsite']['key_warning'])->toBe(OffsiteCopy::LOCKED);
    $this->assertContrato($lista, 'respaldos-consola', 'AdminBackupCompanies');

    expect($this->as($admin)->getJson('/api/admin/integrations')->assertOk()->json('backup_storage.key_warning'))->toBe(OffsiteCopy::LOCKED);

    expect(Artisan::call('backups:restore-from-copy', ['--list' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('APP_PREVIOUS_KEYS');

    expect(fn () => Snapshot::read($backup))->toThrow(RuntimeException::class, Vault::OTHER_KEY);

    pmClave(config('app.key'), [$vieja]);

    expect(OffsiteCopy::enabled())->toBeTrue()
        ->and(OffsiteCopy::keyWarning())->toContain('APP_PREVIOUS_KEYS')->toContain('este servidor las abre')
        ->and(Snapshot::read($backup)['tenant_id'])->toBe($this->co->tenant->id);

    Artisan::call('backups:restore-from-copy', ['--list' => true]);
    expect(Artisan::output())->toContain('la clave anterior (APP_PREVIOUS_KEYS)');

    pmClave($vieja);
});

it('con la clave nueva guardada, el aviso dice hasta cuándo guardar la anterior', function () {
    $vieja = config('app.key');
    pmEncender();
    OffsiteCopy::push(pmRespaldo($this->co->tenant->id));

    pmClave(pmNuevaClave());
    pmEncender();

    expect(OffsiteCopy::enabled())->toBeTrue()
        ->and(OffsiteCopy::keyWarning())->toContain('ya no la tiene')->toContain(now()->addDays(OffsiteCopy::KEEP_DAYS)->setTimezone('America/Lima')->format('d/m/Y'));

    $copia = OffsiteCopy::entries()[0];
    pmAdmin();
    expect(Artisan::call('backups:restore-from-copy', ['--id' => $copia['id'], '--force' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('--key');

    $this->travel(OffsiteCopy::KEEP_DAYS + 1)->days();
    expect(OffsiteCopy::keyWarning())->toBeNull();

    pmClave($vieja);
});

it('en un servidor sin las claves del almacenamiento, el comando las recibe por opciones y crea la integración', function () {
    expect(OffsiteCopy::enabled())->toBeFalse();

    expect(Artisan::call('backups:restore-from-copy', ['--list' => true, '--bucket' => 'respaldos-prueba']))->toBe(1)
        ->and(Artisan::output())->toContain('--access-key')->toContain('--secret-key');

    expect(Artisan::call('backups:restore-from-copy', ['--list' => true, '--bucket' => 'respaldos-prueba', '--access-key' => 'AKIANUEVO', '--secret-key' => 'secreto-nuevo', '--region' => 'sa-east-1']))->toBe(0)
        ->and(Artisan::output())->toContain('Se guardaron las claves del almacenamiento');

    $config = OffsiteCopy::config();
    expect($config['bucket'])->toBe('respaldos-prueba')->and($config['key'])->toBe('AKIANUEVO')->and($config['secret'])->toBe('secreto-nuevo')->and($config['region'])->toBe('sa-east-1')
        ->and(DB::table('platform_integrations')->where('kind', 'backup_storage')->value('credentials'))->not->toContain('secreto-nuevo');

    Artisan::call('backups:restore-from-copy', ['--list' => true, '--bucket' => 'respaldos-prueba', '--access-key' => 'AKIANUEVO', '--secret-key' => 'secreto-nuevo', '--region' => 'sa-east-1']);
    expect(Artisan::output())->not->toContain('Se guardaron')->not->toContain('Se cambiaron');
});

it('el comando también toma las claves del almacenamiento de las variables del servidor', function () {
    config(['backups.offsite' => ['bucket' => 'desde-env', 'region' => null, 'endpoint' => 'https://minio.ejemplo.test', 'path_style' => 'true', 'key' => 'AKIAENV', 'secret' => 'secreto-env']]);

    expect(Artisan::call('backups:restore-from-copy', ['--list' => true]))->toBe(0);

    $config = OffsiteCopy::config();
    expect($config['bucket'])->toBe('desde-env')->and($config['endpoint'])->toBe('https://minio.ejemplo.test')->and($config['path_style'])->toBeTrue()->and($config['region'])->toBe('us-east-1');
});

it('al vencer el plazo de borrado de una empresa se borran también sus copias fuera del servidor', function () {
    pmEncender();
    $tenantId = $this->co->tenant->id;
    Files::disk()->put("care-records/{$tenantId}/ficha/foto.txt", 'adjunto');
    OffsiteCopy::push(pmRespaldo($tenantId));
    $otra = $this->company();
    OffsiteCopy::push(pmRespaldo($otra->tenant->id));

    expect(Storage::disk('s3')->allFiles("tenant/{$tenantId}"))->not->toBe([]);

    DB::table('tenants')->where('id', $tenantId)->update(['delete_on' => now()->subMinute(), 'deletion_reason' => 'Pidió cerrar su cuenta']);
    expect(TenantDeletion::runDue())->toBe(1);

    expect(Storage::disk('s3')->allFiles("tenant/{$tenantId}"))->toBe([])
        ->and(Files::disk()->allFiles("backups/{$tenantId}"))->toBe([])
        ->and(Storage::disk('s3')->allFiles("tenant/{$otra->tenant->id}"))->not->toBe([]);
});
