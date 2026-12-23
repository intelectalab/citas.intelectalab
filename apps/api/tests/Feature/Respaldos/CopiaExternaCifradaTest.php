<?php

use App\Models\Backup;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Backups\Attachments;
use App\Support\Backups\OffsiteCopy;
use App\Support\Backups\PlatformBackups;
use App\Support\Backups\TenantBackups;
use App\Support\Backups\Vault;
use App\Support\Files;
use App\Support\Rls;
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
    $this->clave = config('app.key');
    $this->co = $this->company(['name' => 'Spa Cifrado', 'modules_off' => []]);
    ceEncender();
    User::forceCreate([
        'id' => (string) Str::uuid(),
        'first_name' => 'Gerente', 'last_name' => 'Plataforma', 'email' => 'ce.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
});

afterEach(function () {
    ceClave($this->clave);
    superRole();
    Rls::clear();
});

function ceEncender(): void
{
    OffsiteCopy::save(['bucket' => 'respaldos-prueba', 'region' => 'us-east-1', 'endpoint' => null, 'path_style' => false], ['key' => 'AKIATEST', 'secret' => 'secreto-de-prueba']);
}

function ceClave(string $clave, array $anteriores = []): void
{
    config(['app.key' => $clave, 'app.previous_keys' => $anteriores]);
    app()->forgetInstance('encrypter');
    Crypt::clearResolvedInstance('encrypter');
}

function ceNuevaClave(): string
{
    return 'base64:' . base64_encode(random_bytes(32));
}

function ceEmpresa(string $tenantId): Backup
{
    $backup = TenantBackups::request(Tenant::findOrFail($tenantId), null, Backup::AUTO, false);
    Rls::asTenant($tenantId, fn () => TenantBackups::execute($backup->id));
    superRole();

    return Backup::withoutGlobalScopes()->findOrFail($backup->id);
}

function cePlataforma(): Backup
{
    $backup = PlatformBackups::request(null, Backup::AUTO, false);
    PlatformBackups::execute($backup->id);
    superRole();

    return Backup::withoutGlobalScopes()->findOrFail($backup->id);
}

function cePerderServidor(): void
{
    DB::table('backups')->delete();

    foreach (['backups', 'branding', 'care-records', 'platform'] as $carpeta) {
        Files::disk()->deleteDirectory($carpeta);
    }
}

function ceTraer(string $id, ?string $clave = null): array
{
    $codigo = Artisan::call('backups:restore-from-copy', ['--id' => $id, '--force' => true] + ($clave ? ['--key' => $clave] : []));
    $salida = Artisan::output();
    superRole();

    return [$codigo, $salida];
}

function ceSinCifrar(Backup $backup, bool $sueltos = false): string
{
    $nube = Storage::disk('s3');
    $local = Files::disk();
    $duenio = $backup->scope . '/' . ($backup->tenant_id ?? 'platform');
    $base = "{$duenio}/{$backup->id}";
    $nube->put("{$base}/data.json.gz.enc", $local->get($backup->path));

    if ($backup->excel_path) {
        $nube->put("{$base}/datos.xlsx", $local->get($backup->excel_path));
    }

    foreach (Attachments::manifest($backup) as $nombre => $item) {
        $contenido = $local->get(Attachments::blob($backup->tenant_id, $item['hash']));
        $sueltos ? $nube->put("{$base}/files/" . Str::after($nombre, 'care-records/'), $contenido) : $nube->put("{$duenio}/blobs/{$item['hash']}", $contenido);
    }

    if (!$sueltos) {
        $nube->put("{$base}/files.json", Attachments::encode(Attachments::folders($backup), array_map(fn ($i) => ['hash' => $i['hash'], 'size' => $i['size']], Attachments::manifest($backup))));
    }

    $nube->put("{$base}/manifest.json", json_encode([
        'id' => $backup->id, 'scope' => $backup->scope, 'tenant_id' => $backup->tenant_id, 'tenant_name' => 'Antigua', 'created_at' => $backup->created_at->toIso8601String(),
        'size_bytes' => (int) $backup->size_bytes, 'migrations' => (array) $backup->schema_migrations, 'key_id' => Vault::keyId(),
    ]));

    return $base;
}

function ceNubeEnClaro(string $texto): array
{
    $nube = Storage::disk('s3');

    return array_values(array_filter($nube->allFiles(), fn ($f) => str_contains($f, $texto) || str_contains((string) $nube->get($f), $texto)));
}

it('nada de lo que llega al almacenamiento externo deja leer los archivos, sus nombres ni el Excel', function () {
    $a = $this->co->tenant->id;
    Files::disk()->put("care-records/{$a}/ficha/radiografia-de-marisol.txt", 'diagnostico reservado');
    Files::disk()->put('platform/logo.png', 'logo de la plataforma');
    $empresa = ceEmpresa($a);
    $plataforma = cePlataforma();
    OffsiteCopy::push($empresa);
    OffsiteCopy::push($plataforma);
    $nube = Storage::disk('s3');

    foreach (['diagnostico reservado', 'radiografia-de-marisol', 'logo de la plataforma', 'logo.png', hash('sha256', 'diagnostico reservado')] as $texto) {
        expect(ceNubeEnClaro($texto))->toBe([]);
    }

    foreach ($nube->allFiles() as $archivo) {
        if (!str_ends_with($archivo, '/manifest.json') && $archivo !== "platform/platform/{$plataforma->id}/data.json.gz.enc") {
            expect(str_starts_with((string) $nube->get($archivo), Vault::MAGIC))->toBeTrue($archivo);
        }
    }

    expect(gzdecode(Crypt::decryptString((string) $nube->get("platform/platform/{$plataforma->id}/data.json.gz.enc"))))->toContain('"tables"');

    expect($nube->exists("tenant/{$a}/{$empresa->id}/datos.xlsx.enc"))->toBeTrue()
        ->and($nube->exists("tenant/{$a}/{$empresa->id}/datos.xlsx"))->toBeFalse()
        ->and($nube->exists("tenant/{$a}/{$empresa->id}/files.json"))->toBeFalse()
        ->and(Files::disk()->get(Attachments::blob($a, hash('sha256', 'diagnostico reservado'))))->toBe('diagnostico reservado');
});

it('traer una copia cifrada devuelve iguales los archivos y el Excel de la empresa y de la plataforma', function () {
    $a = $this->co->tenant->id;
    $foto = random_bytes(Vault::CHUNK + 700000);
    Files::disk()->put("care-records/{$a}/ficha/foto.jpg", $foto);
    Files::disk()->put("care-records/{$a}/ficha/vacio.txt", '');
    Files::disk()->put('platform/logo.png', 'logo de la plataforma');
    $empresa = ceEmpresa($a);
    $excel = Files::disk()->get($empresa->excel_path);
    $plataforma = cePlataforma();
    OffsiteCopy::push($empresa);
    OffsiteCopy::push($plataforma);
    cePerderServidor();

    expect(ceTraer($empresa->id)[0])->toBe(0)
        ->and(ceTraer($plataforma->id)[0])->toBe(0)
        ->and(hash('sha256', (string) Files::disk()->get("care-records/{$a}/ficha/foto.jpg")))->toBe(hash('sha256', $foto))
        ->and(Files::disk()->get("care-records/{$a}/ficha/vacio.txt"))->toBe('')
        ->and(Files::disk()->get('platform/logo.png'))->toBe('logo de la plataforma')
        ->and(Files::disk()->get("backups/{$a}/{$empresa->id}/datos.xlsx"))->toBe($excel);
});

it('dos empresas con el mismo archivo lo guardan cada una en lo suyo y no se repite entre noches', function () {
    $a = $this->co->tenant->id;
    $b = $this->company(['modules_off' => []])->tenant->id;

    foreach ([$a, $b] as $empresa) {
        Files::disk()->put("care-records/{$empresa}/ficha/igual.txt", 'mismo contenido');
        OffsiteCopy::push(ceEmpresa($empresa));
        $antes[$empresa] = Storage::disk('s3')->allFiles("tenant/{$empresa}/blobs");
        OffsiteCopy::push(ceEmpresa($empresa));
    }

    foreach ([$a, $b] as $empresa) {
        expect($antes[$empresa])->toHaveCount(1)->and(Storage::disk('s3')->allFiles("tenant/{$empresa}/blobs"))->toBe($antes[$empresa]);
    }
});

it('una copia antigua sin cifrar se sigue trayendo, con los dos formatos de archivos', function (bool $sueltos) {
    $a = $this->co->tenant->id;
    Files::disk()->put("care-records/{$a}/ficha/vieja.txt", 'adjunto viejo');
    $copia = ceEmpresa($a);
    ceSinCifrar($copia, $sueltos);
    cePerderServidor();

    expect(ceTraer($copia->id)[0])->toBe(0)
        ->and(Files::disk()->get("care-records/{$a}/ficha/vieja.txt"))->toBe('adjunto viejo')
        ->and(Files::disk()->exists("backups/{$a}/{$copia->id}/datos.xlsx"))->toBeTrue();
})->with(['con lista' => false, 'sueltos' => true]);

it('la limpieza de cada noche cifra las copias antiguas, borra lo que estaba en claro y se siguen trayendo', function (bool $sueltos) {
    $a = $this->co->tenant->id;
    Files::disk()->put("care-records/{$a}/ficha/vieja.txt", 'adjunto viejo');
    $copia = ceEmpresa($a);
    $base = ceSinCifrar($copia, $sueltos);
    expect(ceNubeEnClaro('adjunto viejo'))->not->toBe([]);

    Artisan::call('backups:restore-from-copy', ['--list' => true]);
    expect(Artisan::output())->toContain('sin cifrar');

    $this->travel(2)->days();
    OffsiteCopy::prune();

    expect(ceNubeEnClaro('adjunto viejo'))->toBe([])
        ->and(ceNubeEnClaro('vieja.txt'))->toBe([])
        ->and(Storage::disk('s3')->exists("{$base}/datos.xlsx"))->toBeFalse()
        ->and(DB::table('platform_integration_logs')->where('message', 'like', 'Copias antiguas que se cifraron: 1%')->exists())->toBeTrue();

    Artisan::call('backups:restore-from-copy', ['--list' => true]);
    expect(Artisan::output())->toContain('cifrados')->not->toContain('sin cifrar');

    cePerderServidor();
    expect(ceTraer($copia->id)[0])->toBe(0)
        ->and(Files::disk()->get("care-records/{$a}/ficha/vieja.txt"))->toBe('adjunto viejo');
})->with(['con lista' => false, 'sueltos' => true]);

it('si una copia antigua no se puede cifrar no se borra nada de ella y queda avisado', function () {
    $a = $this->co->tenant->id;
    Files::disk()->put("care-records/{$a}/ficha/vieja.txt", 'adjunto viejo');
    $base = ceSinCifrar(ceEmpresa($a));
    $archivo = "tenant/{$a}/blobs/" . hash('sha256', 'adjunto viejo');
    Storage::disk('s3')->put($archivo, 'adjunto cort');

    $this->travel(2)->days();
    OffsiteCopy::prune();

    expect(Storage::disk('s3')->exists($archivo))->toBeTrue()
        ->and(Storage::disk('s3')->exists("{$base}/datos.xlsx"))->toBeTrue()
        ->and(Storage::disk('s3')->exists("{$base}/files.json"))->toBeTrue()
        ->and(DB::table('platform_integration_logs')->where('ok', false)->where('message', 'like', 'Quedan 1 copias antiguas%')->exists())->toBeTrue();
});

it('una copia antigua hecha con la clave anterior pasa entera a la clave de hoy', function () {
    $a = $this->co->tenant->id;
    Files::disk()->put("care-records/{$a}/ficha/vieja.txt", 'adjunto viejo');
    $copia = ceEmpresa($a);
    ceSinCifrar($copia);
    $nueva = ceNuevaClave();
    ceClave($nueva, [$this->clave]);
    OffsiteCopy::prune();

    ceClave($nueva);
    ceEncender();
    cePerderServidor();

    expect(ceTraer($copia->id)[0])->toBe(0)
        ->and(Files::disk()->get("care-records/{$a}/ficha/vieja.txt"))->toBe('adjunto viejo');
});

it('con la clave anterior la copia se abre por APP_PREVIOUS_KEYS y también con --key', function (bool $guardada) {
    $a = $this->co->tenant->id;
    Files::disk()->put("care-records/{$a}/ficha/foto.txt", 'foto');
    $copia = ceEmpresa($a);
    OffsiteCopy::push($copia);
    cePerderServidor();
    ceClave(ceNuevaClave(), $guardada ? [$this->clave] : []);
    ceEncender();

    expect(ceTraer($copia->id, $guardada ? null : $this->clave)[0])->toBe(0)
        ->and(Files::disk()->get("care-records/{$a}/ficha/foto.txt"))->toBe('foto');
})->with(['guardada en el servidor' => true, 'pasada a mano' => false]);

it('al cambiar la clave, una copia nueva no depende de archivos cifrados con la anterior', function () {
    $a = $this->co->tenant->id;
    Files::disk()->put("care-records/{$a}/ficha/foto.txt", 'foto de siempre');
    $vieja = ceEmpresa($a);
    OffsiteCopy::push($vieja);
    $nueva = ceNuevaClave();
    ceClave($nueva, [$this->clave]);
    $pendiente = ceEmpresa($a);
    OffsiteCopy::push($pendiente);

    ceClave($nueva);
    ceEncender();
    $this->travel(2)->days();
    OffsiteCopy::prune();
    expect(Storage::disk('s3')->allFiles("tenant/{$a}/blobs"))->toHaveCount(2);

    cePerderServidor();
    expect(ceTraer($pendiente->id)[0])->toBe(0)
        ->and(Files::disk()->get("care-records/{$a}/ficha/foto.txt"))->toBe('foto de siempre');

    cePerderServidor();
    expect(ceTraer($vieja->id, $this->clave)[0])->toBe(0)
        ->and(Files::disk()->get("care-records/{$a}/ficha/foto.txt"))->toBe('foto de siempre');
});

it('una copia pendiente de antes del cambio de clave sube con la clave de hoy', function () {
    $a = $this->co->tenant->id;
    $copia = ceEmpresa($a);
    $nueva = ceNuevaClave();
    ceClave($nueva, [$this->clave]);
    OffsiteCopy::push($copia);
    ceClave($nueva);
    ceEncender();
    cePerderServidor();

    expect(ceTraer($copia->id)[0])->toBe(0);
});

it('con una clave equivocada avisa claro y no deja nada a medias', function () {
    $a = $this->co->tenant->id;
    Files::disk()->put("care-records/{$a}/ficha/foto.txt", 'foto');
    $copia = ceEmpresa($a);
    OffsiteCopy::push($copia);
    cePerderServidor();
    ceClave(ceNuevaClave());
    ceEncender();

    [$sin, $avisoSin] = ceTraer($copia->id);
    [$otra, $avisoOtra] = ceTraer($copia->id, ceNuevaClave());

    expect($sin)->toBe(1)->and($avisoSin)->toContain('--key')
        ->and($otra)->toBe(1)->and($avisoOtra)->toContain('no es la clave con que se hizo esta copia')
        ->and(Files::disk()->allFiles("backups/{$a}"))->toBe([])
        ->and(DB::table('backups')->where('id', $copia->id)->exists())->toBeFalse();
});

it('si un archivo de la copia está dañado lo dice, no restaura y limpia lo que bajó', function () {
    $a = $this->co->tenant->id;
    Files::disk()->put("care-records/{$a}/ficha/uno.txt", 'uno');
    Files::disk()->put("care-records/{$a}/ficha/dos.txt", 'dos');
    $copia = ceEmpresa($a);
    OffsiteCopy::push($copia);
    $archivo = Storage::disk('s3')->allFiles("tenant/{$a}/blobs")[1];
    $contenido = (string) Storage::disk('s3')->get($archivo);
    Storage::disk('s3')->put($archivo, substr($contenido, 0, strrpos(rtrim($contenido), "\n") + 1));
    cePerderServidor();
    Files::disk()->put("care-records/{$a}/ficha/hoy.txt", 'de hoy');

    [$codigo, $aviso] = ceTraer($copia->id);

    expect($codigo)->toBe(1)->and($aviso)->toContain(Vault::BROKEN)
        ->and(Files::disk()->allFiles("backups/{$a}"))->toBe([])
        ->and(Files::disk()->get("care-records/{$a}/ficha/hoy.txt"))->toBe('de hoy');
});

it('la limpieza borra los archivos cifrados que ya nadie usa y conserva los usados', function () {
    $a = $this->co->tenant->id;
    Files::disk()->put("care-records/{$a}/ficha/foto.txt", 'primera');
    $vieja = ceEmpresa($a);
    OffsiteCopy::push($vieja);
    Files::disk()->put("care-records/{$a}/ficha/foto.txt", 'segunda version');
    OffsiteCopy::push(ceEmpresa($a));
    expect(Storage::disk('s3')->allFiles("tenant/{$a}/blobs"))->toHaveCount(2);

    Storage::disk('s3')->deleteDirectory("tenant/{$a}/{$vieja->id}");
    $this->travel(2)->days();
    OffsiteCopy::prune();

    expect(Storage::disk('s3')->allFiles("tenant/{$a}/blobs"))->toBe(["tenant/{$a}/blobs/" . Vault::label(hash('sha256', 'segunda version'))]);
});
