<?php

use App\Models\Backup;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Backups\Attachments;
use App\Support\Backups\OffsiteCopy;
use App\Support\Backups\PlatformBackups;
use App\Support\Backups\Restorer;
use App\Support\Backups\StoredFolders;
use App\Support\Backups\TenantBackups;
use App\Support\Files;
use App\Support\Rls;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once dirname(__DIR__) . '/Rls/helpers.php';

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('s3');
    config(['filesystems.offsite_disk' => 's3']);
    $this->co = $this->company(['name' => 'Spa Archivos', 'modules_off' => []]);
    $this->otra = $this->company(['name' => 'Otra Empresa', 'modules_off' => []]);
});

afterEach(function () {
    superRole();
    Rls::clear();
});

function aeRespaldo(string $tenantId): Backup
{
    $backup = TenantBackups::request(Tenant::findOrFail($tenantId), null, Backup::AUTO, false);
    Rls::asTenant($tenantId, fn () => TenantBackups::execute($backup->id));
    superRole();

    return Backup::withoutGlobalScopes()->findOrFail($backup->id);
}

function aeRestaurar(Backup $backup, User $quien): array
{
    DB::table('backups')->where('id', $backup->id)->update(['status' => Backup::RESTORING]);
    $resultado = Restorer::restore(Backup::withoutGlobalScopes()->findOrFail($backup->id), $quien);
    superRole();

    return $resultado;
}

function aePlataforma(): Backup
{
    $backup = PlatformBackups::request(null, Backup::AUTO, false);
    PlatformBackups::execute($backup->id);
    superRole();

    return Backup::withoutGlobalScopes()->findOrFail($backup->id);
}

function aeAdmin(): User
{
    return User::forceCreate([
        'id' => (string) Str::uuid(),
        'first_name' => 'Gerente', 'last_name' => 'Plataforma', 'email' => 'ae.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
}

function aePost(?string $tenantId, string $imagen): string
{
    $id = (string) Str::uuid();
    $fila = ['id' => $id, 'title' => 'Artículo', 'slug' => 'articulo-' . Str::lower(Str::random(6)), 'body' => '<p><img src="https://api.citas.test/api/blog-images/' . $imagen . '"></p>', 'status' => 'published'];
    DB::table($tenantId ? 'blog_posts' : 'web_posts')->insert($tenantId ? $fila + ['tenant_id' => $tenantId] : $fila);

    return $id;
}

function aeTicket(string $tenantId, string $archivo): void
{
    $ticket = (string) Str::uuid();
    DB::table('saas_support_tickets')->insert(['id' => $ticket, 'tenant_id' => $tenantId, 'code' => 'T-' . Str::upper(Str::random(6)), 'subject' => 'Ayuda']);
    DB::table('saas_support_messages')->insert(['ticket_id' => $ticket, 'tenant_id' => $tenantId, 'side' => 'tenant', 'body' => 'Mira', 'attachment_path' => $archivo]);
}

it('entran en el respaldo todas las carpetas de la empresa y nada de otra', function () {
    $a = $this->co->tenant->id;
    $b = $this->otra->tenant->id;
    $imagenA = Str::uuid() . '.jpg';
    $imagenB = Str::uuid() . '.jpg';
    aePost($a, $imagenA);
    aePost($b, $imagenB);
    Files::disk()->put("blog-images/{$imagenA}", 'imagen de A');
    Files::disk()->put("blog-images/{$imagenB}", 'imagen de B');

    foreach (array_diff(array_keys(StoredFolders::TENANT), [StoredFolders::BLOG_IMAGES]) as $carpeta) {
        Files::disk()->put("{$carpeta}/{$a}/uno/archivo.txt", "{$carpeta} de A");
        Files::disk()->put("{$carpeta}/{$b}/uno/archivo.txt", "{$carpeta} de B");
    }

    Files::disk()->put("exports/{$a}/datos.xlsx", 'descarga temporal');
    Files::disk()->put('platform/logo.png', 'logo de la plataforma');

    $backup = aeRespaldo($a);
    $archivos = Attachments::files($backup);

    $esperados = ["blog-images/{$imagenA}"];
    foreach (array_diff(array_keys(StoredFolders::TENANT), [StoredFolders::BLOG_IMAGES]) as $carpeta) {
        $esperados[] = "{$carpeta}/uno/archivo.txt";
    }

    expect(array_keys($archivos))->toEqualCanonicalizing($esperados)
        ->and(Attachments::folders($backup))->toBe(array_keys(StoredFolders::TENANT));

    foreach ($archivos as $clave => $ruta) {
        expect((string) Files::disk()->get($ruta))->toEndWith('de A')
            ->and($ruta)->toStartWith("backups/{$a}/blobs/");
    }
});

it('el mismo archivo en dos carpetas o en dos noches se guarda una sola vez', function () {
    $a = $this->co->tenant->id;
    $peso = str_repeat('logo pesado ', 5000);
    Files::disk()->put("branding/{$a}/logo.png", $peso);
    Files::disk()->put("whatsapp/{$a}/logo.png", $peso);

    $uno = aeRespaldo($a);
    $dos = aeRespaldo($a);

    expect(Files::disk()->allFiles(Attachments::blobs($a)))->toHaveCount(1)
        ->and(Attachments::files($dos))->toHaveCount(2)
        ->and($dos->size_bytes)->toBeLessThan($uno->size_bytes - 50000);
});

it('al restaurar vuelven el logo y las fotos de antes, y lo agregado después se quita', function () {
    $a = $this->co->tenant->id;
    $b = $this->otra->tenant->id;
    Files::disk()->put("branding/{$a}/logo.jpg", 'logo viejo');
    Files::disk()->put("blog-posts/{$a}/portada.jpg", 'portada');
    Files::disk()->put("branding/{$b}/logo.jpg", 'logo de otra');
    $backup = aeRespaldo($a);

    Files::disk()->delete("branding/{$a}/logo.jpg");
    Files::disk()->delete("blog-posts/{$a}/portada.jpg");
    Files::disk()->put("branding/{$a}/logo.png", 'logo nuevo');
    Files::disk()->put("branding/{$b}/logo.jpg", 'logo de otra, cambiado');

    $resultado = aeRestaurar($backup, $this->co->owner);

    expect($resultado['restored'])->toBeTrue()
        ->and($resultado['pending'])->toBe([])
        ->and(Files::disk()->get("branding/{$a}/logo.jpg"))->toBe('logo viejo')
        ->and(Files::disk()->exists("branding/{$a}/logo.png"))->toBeFalse()
        ->and(Files::disk()->get("blog-posts/{$a}/portada.jpg"))->toBe('portada')
        ->and(Files::disk()->get("branding/{$b}/logo.jpg"))->toBe('logo de otra, cambiado');
});

it('un respaldo de una empresa sin archivos quita el logo que se subió después', function () {
    $a = $this->co->tenant->id;
    $backup = aeRespaldo($a);
    Files::disk()->put("branding/{$a}/logo.png", 'logo nuevo');

    aeRestaurar($backup, $this->co->owner);

    expect(Files::disk()->exists("branding/{$a}/logo.png"))->toBeFalse();
});

it('lo de soporte, WhatsApp y pagos del plan no se borra ni se pisa: solo vuelve lo que falta y sigue en uso', function () {
    $a = $this->co->tenant->id;
    Files::disk()->put("support/{$a}/t/perdido.png", 'captura perdida');
    Files::disk()->put("support/{$a}/t/igual.png", 'captura original');
    Files::disk()->put("support/{$a}/t/suelta.png", 'ya sin mensaje');
    aeTicket($a, "support/{$a}/t/perdido.png");
    aeTicket($a, "support/{$a}/t/igual.png");
    $backup = aeRespaldo($a);

    Files::disk()->delete(["support/{$a}/t/perdido.png", "support/{$a}/t/suelta.png"]);
    Files::disk()->put("support/{$a}/t/igual.png", 'captura de hoy');
    Files::disk()->put("whatsapp/{$a}/nuevo.jpg", 'foto de hoy');
    Files::disk()->put("plan-vouchers/{$a}/nuevo.jpg", 'pago de hoy');

    expect(aeRestaurar($backup, $this->co->owner)['pending'])->toBe([])
        ->and(Files::disk()->get("support/{$a}/t/perdido.png"))->toBe('captura perdida')
        ->and(Files::disk()->get("support/{$a}/t/igual.png"))->toBe('captura de hoy')
        ->and(Files::disk()->exists("support/{$a}/t/suelta.png"))->toBeFalse()
        ->and(Files::disk()->exists("whatsapp/{$a}/nuevo.jpg"))->toBeTrue()
        ->and(Files::disk()->exists("plan-vouchers/{$a}/nuevo.jpg"))->toBeTrue();
});

it('no se borran las copias de los comprobantes que siguen en uso, y una foto de reseña borrada no revive', function () {
    $a = $this->co->tenant->id;
    Files::disk()->put("care-records/{$a}/resenas/borrada.jpg", 'foto que el cliente pidió borrar');
    $backup = aeRespaldo($a);

    Files::disk()->delete("care-records/{$a}/resenas/borrada.jpg");
    $enUso = "care-records/{$a}/comprobantes/2026/12/captura.pdf";
    Files::disk()->put($enUso, 'comprobante');
    Files::disk()->put("care-records/{$a}/comprobantes/2026/12/suelto.pdf", 'sin dueño');
    aeTicket($a, $enUso);

    aeRestaurar($backup, $this->co->owner);

    expect(Files::disk()->exists($enUso))->toBeTrue()
        ->and(Files::disk()->exists("care-records/{$a}/comprobantes/2026/12/suelto.pdf"))->toBeFalse()
        ->and(Files::disk()->exists("care-records/{$a}/resenas/borrada.jpg"))->toBeFalse();
});

it('la foto de un profesional creado después del respaldo que sigue en la empresa no se borra', function () {
    $a = $this->co->tenant->id;
    $backup = aeRespaldo($a);
    $nueva = $this->professional($this->co, 'Rosa Nueva', 0);
    $id = $nueva->id;
    DB::table('professionals')->where('id', $id)->update(['created_at' => now()->addMinute()]);
    Files::disk()->put("branding/{$a}/professional-photos/{$id}.jpg", 'foto de Rosa');
    Files::disk()->put("branding/{$a}/professional-photos/" . Str::uuid() . '.jpg', 'de nadie');

    Rls::asTenant($a, fn () => Attachments::restore($backup));
    superRole();

    expect(Files::disk()->allFiles("branding/{$a}"))->toBe(["branding/{$a}/professional-photos/{$id}.jpg"]);
});

it('la imagen del blog de la empresa vuelve si se perdió, sin tocar las de otros', function () {
    $a = $this->co->tenant->id;
    $mia = Str::uuid() . '.png';
    $ajena = Str::uuid() . '.png';
    aePost($a, $mia);
    Files::disk()->put("blog-images/{$mia}", 'mía');
    Files::disk()->put("blog-images/{$ajena}", 'ajena');
    $backup = aeRespaldo($a);
    Files::disk()->delete("blog-images/{$mia}");

    aeRestaurar($backup, $this->co->owner);

    expect(Files::disk()->get("blog-images/{$mia}"))->toBe('mía')
        ->and(Files::disk()->get("blog-images/{$ajena}"))->toBe('ajena');
});

it('un respaldo anterior, que solo traía fichas, se restaura sin tocar el logo ni las demás carpetas', function () {
    $a = $this->co->tenant->id;
    Files::disk()->put("care-records/{$a}/ficha/foto.txt", 'foto original');
    $backup = aeRespaldo($a);
    $hash = hash('sha256', 'foto original');
    Files::disk()->put($backup->files_path, json_encode(['ficha/foto.txt' => ['hash' => $hash, 'size' => 13, 'modified' => 0, 'owned' => true]]));

    Files::disk()->put("care-records/{$a}/ficha/foto.txt", 'foto cambiada');
    Files::disk()->put("care-records/{$a}/ficha/nueva.txt", 'nueva');
    Files::disk()->put("branding/{$a}/logo.png", 'logo de hoy');
    Files::disk()->put("payment-vouchers/{$a}/pago.jpg", 'pago de hoy');

    expect(Attachments::folders($backup))->toBe(['care-records'])
        ->and(aeRestaurar($backup, $this->co->owner)['pending'])->toBe([])
        ->and(Files::disk()->get("care-records/{$a}/ficha/foto.txt"))->toBe('foto original')
        ->and(Files::disk()->exists("care-records/{$a}/ficha/nueva.txt"))->toBeFalse()
        ->and(Files::disk()->exists("branding/{$a}/logo.png"))->toBeTrue()
        ->and(Files::disk()->exists("payment-vouchers/{$a}/pago.jpg"))->toBeTrue();
});

it('la descarga trae cada carpeta con un nombre que se entiende', function () {
    $a = $this->co->tenant->id;
    Files::disk()->put("care-records/{$a}/ficha/foto.txt", 'de la ficha');
    Files::disk()->put("branding/{$a}/logo.png", 'logo');
    $backup = aeRespaldo($a);
    $url = collect($this->as($this->co->owner)->getJson('/api/backups')->json())->firstWhere('id', $backup->id)['download_url'];
    $zip = new ZipArchive();
    $zip->open($this->get($url)->assertOk()->baseResponse->getFile()->getPathname());

    expect($zip->getFromName('adjuntos/ficha/foto.txt'))->toBe('de la ficha')
        ->and($zip->getFromName('adjuntos/Logo y fotos/logo.png'))->toBe('logo');
    $zip->close();
});

it('la plataforma respalda y repone su logo y las imágenes de su sitio, sin llevarse las de las empresas', function () {
    $deEmpresa = Str::uuid() . '.jpg';
    $propia = Str::uuid() . '.jpg';
    aePost($this->co->tenant->id, $deEmpresa);
    aePost(null, $propia);
    Files::disk()->put("blog-images/{$deEmpresa}", 'de la empresa');
    Files::disk()->put("blog-images/{$propia}", 'de la plataforma');
    Files::disk()->put('platform/logo.png', 'logo bueno');
    Files::disk()->put('web-posts/portada.jpg', 'portada');
    Files::disk()->put('web-rubros/spa.jpg', 'rubro');
    Files::disk()->put("branding/{$this->co->tenant->id}/logo.png", 'logo de empresa');

    $backup = aePlataforma();
    expect(array_keys(Attachments::files($backup)))->toEqualCanonicalizing(['platform/logo.png', 'web-posts/portada.jpg', 'web-rubros/spa.jpg', "blog-images/{$propia}"]);

    Files::disk()->delete(['platform/logo.png', 'web-rubros/spa.jpg', "blog-images/{$propia}"]);
    Files::disk()->put('platform/logo.webp', 'logo malo');
    Files::disk()->put('web-posts/nueva.jpg', 'portada de hoy');
    DB::table('backups')->where('id', $backup->id)->update(['status' => Backup::RESTORING]);
    $resultado = PlatformBackups::restore($backup->fresh(), aeAdmin());
    superRole();

    expect($resultado['restored'])->toBeTrue()
        ->and($resultado['pending'])->toBe([])
        ->and(Files::disk()->get('platform/logo.png'))->toBe('logo bueno')
        ->and(Files::disk()->exists('platform/logo.webp'))->toBeFalse()
        ->and(Files::disk()->get('web-rubros/spa.jpg'))->toBe('rubro')
        ->and(Files::disk()->get("blog-images/{$propia}"))->toBe('de la plataforma')
        ->and(Files::disk()->exists('web-posts/nueva.jpg'))->toBeTrue()
        ->and(Files::disk()->get("branding/{$this->co->tenant->id}/logo.png"))->toBe('logo de empresa');
});

it('la copia fuera del servidor lleva y devuelve los archivos de la empresa y de la plataforma', function () {
    OffsiteCopy::save(['bucket' => 'respaldos-prueba', 'region' => 'us-east-1', 'endpoint' => null, 'path_style' => false], ['key' => 'AKIATEST', 'secret' => 'secreto-de-prueba']);
    $a = $this->co->tenant->id;
    aeAdmin();
    Files::disk()->put("branding/{$a}/logo.png", 'logo');
    Files::disk()->put('platform/logo.png', 'logo de la plataforma');
    $empresa = aeRespaldo($a);
    $plataforma = aePlataforma();
    OffsiteCopy::push($empresa);
    OffsiteCopy::push($plataforma);
    $this->travel(2)->days();
    OffsiteCopy::prune();

    expect(Storage::disk('s3')->allFiles("tenant/{$a}/blobs"))->toHaveCount(1)
        ->and(Storage::disk('s3')->allFiles('platform/platform/blobs'))->toHaveCount(1);

    DB::table('backups')->delete();
    foreach (['backups', 'branding', 'platform'] as $carpeta) {
        Files::disk()->deleteDirectory($carpeta);
    }

    expect(Artisan::call('backups:restore-from-copy', ['--id' => $empresa->id, '--force' => true]))->toBe(0)
        ->and(Artisan::call('backups:restore-from-copy', ['--id' => $plataforma->id, '--force' => true]))->toBe(0);
    superRole();

    expect(Files::disk()->get("branding/{$a}/logo.png"))->toBe('logo')
        ->and(Files::disk()->get('platform/logo.png'))->toBe('logo de la plataforma');
});

it('si falta un archivo guardado, repone los demás, no borra nada y lo deja anotado', function () {
    $a = $this->co->tenant->id;
    Files::disk()->put("branding/{$a}/logo.png", 'logo');
    Files::disk()->put("branding/{$a}/signature.png", 'firma');
    $backup = aeRespaldo($a);
    $blob = Attachments::blob($a, hash('sha256', 'logo'));
    Files::disk()->deleteDirectory("branding/{$a}");
    Files::disk()->put("branding/{$a}/booking-cover.jpg", 'portada de hoy');
    Files::disk()->delete($blob);

    $resultado = aeRestaurar($backup, $this->co->owner);

    expect($resultado['pending'])->toContain('Reponer los archivos')
        ->and(Files::disk()->get("branding/{$a}/signature.png"))->toBe('firma')
        ->and(Files::disk()->exists("branding/{$a}/booking-cover.jpg"))->toBeTrue();
});
