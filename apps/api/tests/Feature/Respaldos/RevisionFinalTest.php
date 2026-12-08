<?php

use App\Models\Backup;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Assistant\Tools;
use App\Support\Backups\LongRun;
use App\Support\Backups\OffsiteCopy;
use App\Support\Backups\Restorer;
use App\Support\Backups\Snapshot;
use App\Support\Backups\TenantBackups;
use App\Support\DataRetention;
use App\Support\Files;
use App\Support\Rls;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once dirname(__DIR__) . '/Rls/helpers.php';

beforeEach(function () {
    Storage::fake('local');
    $this->co = $this->company(['name' => 'Salón Revisión', 'modules_off' => []]);
});

afterEach(function () {
    superRole();
    Rls::clear();
});

function rfAdmin(): User
{
    return User::forceCreate([
        'id' => (string) Str::uuid(),
        'first_name' => 'Gerente', 'last_name' => 'Plataforma', 'email' => 'rf.' . Str::lower(Str::random(5)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
}

function rfRespaldo(string $tenantId): Backup
{
    $backup = TenantBackups::request(Tenant::findOrFail($tenantId), null, Backup::AUTO, false);
    Rls::asTenant($tenantId, fn () => TenantBackups::execute($backup->id));
    superRole();

    return Backup::withoutGlobalScopes()->find($backup->id);
}

function rfFila(string $tenantId, string $status, array $extra = []): string
{
    $id = (string) Str::uuid();
    DB::table('backups')->insert($extra + [
        'id' => $id, 'scope' => 'tenant', 'tenant_id' => $tenantId, 'kind' => 'manual', 'status' => $status,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    return $id;
}

function rfCopiaEncendida(): void
{
    Storage::fake('s3');
    config(['filesystems.offsite_disk' => 's3']);
    DB::table('platform_integrations')->insert([
        'id' => (string) Str::uuid(), 'kind' => 'backup_storage', 'provider' => 's3', 'mode' => 'production', 'status' => 'active',
        'settings' => json_encode(['bucket' => 'respaldos-prueba', 'region' => 'us-east-1', 'endpoint' => null, 'path_style' => false]),
        'credentials' => Crypt::encryptString(json_encode(['key' => 'AKIATEST', 'secret' => 'secreto-de-prueba'])),
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

function rfManifiesto(string $tenantId): string
{
    $id = (string) Str::uuid();
    Storage::disk('s3')->put("tenant/{$tenantId}/{$id}/manifest.json", json_encode(['id' => $id, 'scope' => 'tenant', 'tenant_id' => $tenantId, 'created_at' => now()->toIso8601String()]));

    return "tenant/{$tenantId}/{$id}";
}

it('si el proceso muere a mitad del respaldo, el respaldo queda como fallido y no se queda «Preparando»', function () {
    $id = rfFila($this->co->tenant->id, 'running', ['started_at' => now()]);
    $estado = (object) ['done' => false, 'level' => DB::transactionLevel()];

    LongRun::shutdown($estado, fn () => LongRun::rescueBackup($id));

    expect(DB::table('backups')->where('id', $id)->value('status'))->toBe('failed')
        ->and(DB::table('backups')->where('id', $id)->value('error'))->toBe(TenantBackups::INTERRUPTED);
});

it('si el proceso muere a mitad de restaurar, se deshace lo que iba y la empresa sale de solo lectura con el respaldo listo', function () {
    $id = rfFila($this->co->tenant->id, 'restoring');
    DB::table('tenants')->where('id', $this->co->tenant->id)->update(['restoring_since' => now()]);
    $estado = (object) ['done' => false, 'level' => DB::transactionLevel()];

    DB::beginTransaction();
    $marisol = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $marisol, 'tenant_id' => $this->co->tenant->id, 'code' => 'C-' . Str::random(6), 'first_name' => 'A medias', 'last_name' => 'Restaurada']);

    LongRun::shutdown($estado, fn () => LongRun::rescueRestore($id, $this->co->tenant->id));

    expect(DB::transactionLevel())->toBe($estado->level)
        ->and(DB::table('customers')->where('id', $marisol)->exists())->toBeFalse()
        ->and(DB::table('tenants')->where('id', $this->co->tenant->id)->value('restoring_since'))->toBeNull()
        ->and(DB::table('backups')->where('id', $id)->value('status'))->toBe('ready')
        ->and(DB::table('backups')->where('id', $id)->value('error'))->toBe(Restorer::INTERRUPTED);
});

it('si el trabajo terminó bien, al cerrar el proceso no se toca nada', function () {
    $id = rfFila($this->co->tenant->id, 'running');
    $estado = (object) ['done' => true, 'level' => DB::transactionLevel()];

    LongRun::shutdown($estado, fn () => LongRun::rescueBackup($id));

    expect(DB::table('backups')->where('id', $id)->value('status'))->toBe('running');
});

it('un error a mitad del respaldo lo deja como fallido; y al trabajar se sube el límite de memoria', function () {
    config(['backups.memory_limit' => '2G']);
    $id = rfFila($this->co->tenant->id, 'running');

    expect(fn () => LongRun::backup($id, fn () => throw new RuntimeException('Se acabó la memoria')))->toThrow(RuntimeException::class);

    $limite = LongRun::bytes((string) ini_get('memory_limit'));
    expect(DB::table('backups')->where('id', $id)->value('status'))->toBe('failed')
        ->and($limite === -1 || $limite >= 2 * 1073741824)->toBeTrue();
});

it('restaurar desde la pantalla sigue funcionando con la protección puesta', function () {
    $backup = rfRespaldo($this->co->tenant->id);

    $this->as($this->co->owner)->postJson("/api/backups/{$backup->id}/restore", ['confirm_name' => $this->co->tenant->name, 'password' => 'clave-de-prueba-123'])->assertStatus(202);

    expect(DB::table('backups')->where('id', $backup->id)->value('status'))->toBe('ready')
        ->and(DB::table('backups')->where('id', $backup->id)->value('restored_at'))->not->toBeNull()
        ->and(DB::table('tenants')->where('id', $this->co->tenant->id)->value('restoring_since'))->toBeNull();
});

it('la purga por ley borra todos los respaldos de la empresa, sus archivos y sus copias fuera del servidor', function () {
    rfCopiaEncendida();
    Files::disk()->put("care-records/{$this->co->tenant->id}/ficha/foto.txt", 'adjunto');
    $backup = rfRespaldo($this->co->tenant->id);
    OffsiteCopy::push($backup);
    $otra = $this->company();
    $ajeno = rfRespaldo($otra->tenant->id);

    expect(Storage::disk('s3')->allFiles("tenant/{$this->co->tenant->id}"))->not->toBe([])
        ->and(Files::disk()->allFiles("backups/{$this->co->tenant->id}"))->not->toBe([]);

    $hecho = DataRetention::purge(Tenant::findOrFail($this->co->tenant->id));

    expect($hecho['backups'])->toBe(1)
        ->and(DB::table('backups')->where('tenant_id', $this->co->tenant->id)->count())->toBe(0)
        ->and(Files::disk()->allFiles("backups/{$this->co->tenant->id}"))->toBe([])
        ->and(Storage::disk('s3')->allFiles("tenant/{$this->co->tenant->id}"))->toBe([])
        ->and(DB::table('backups')->where('id', $ajeno->id)->exists())->toBeTrue()
        ->and(Files::disk()->exists($ajeno->path))->toBeTrue();
});

it('la limpieza de la copia fuera del servidor borra las de empresas purgadas y deja las de empresas que este servidor no conoce', function () {
    rfCopiaEncendida();
    $purgada = rfManifiesto($this->co->tenant->id);
    $desconocida = rfManifiesto((string) Str::uuid());
    $viva = $this->company();
    $deViva = rfManifiesto($viva->tenant->id);
    DB::table('tenants')->where('id', $this->co->tenant->id)->update(['data_purged_at' => now()]);

    expect(OffsiteCopy::prune())->toBe(1)
        ->and(Storage::disk('s3')->exists("{$purgada}/manifest.json"))->toBeFalse()
        ->and(Storage::disk('s3')->exists("{$desconocida}/manifest.json"))->toBeTrue()
        ->and(Storage::disk('s3')->exists("{$deViva}/manifest.json"))->toBeTrue();
});

it('mientras se restaura, la API externa no deja crear ni cambiar, pero sí consultar', function () {
    $plain = $this->as($this->co->owner)->postJson('/api/integrations/api/keys', ['name' => 'Página web', 'scopes' => ['appointments' => 'write', 'services' => 'read']])->assertCreated()->json('plain');
    DB::table('tenants')->where('id', $this->co->tenant->id)->update(['restoring_since' => now()]);

    $this->withHeader('Authorization', 'Bearer ' . $plain)->postJson('/api/v1/appointments', [])
        ->assertStatus(503)->assertJsonPath('code', 'TENANT_RESTORING')->assertHeader('Retry-After', '120');
    $this->withHeader('Authorization', 'Bearer ' . $plain)->getJson('/api/v1/services')->assertOk();

    DB::table('tenants')->where('id', $this->co->tenant->id)->update(['restoring_since' => null]);
    $this->withHeader('Authorization', 'Bearer ' . $plain)->postJson('/api/v1/appointments', [])->assertStatus(422);
});

it('mientras se restaura, el quiosco no anota en la fila', function () {
    $code = $this->co->tenant->code;
    DB::table('tenants')->where('id', $this->co->tenant->id)->update(['restoring_since' => now()]);

    $this->postJson("/api/kiosk/{$code}/queue", [])->assertStatus(503)->assertJsonPath('code', 'TENANT_RESTORING');

    DB::table('tenants')->where('id', $this->co->tenant->id)->update(['restoring_since' => null]);
    $this->postJson("/api/kiosk/{$code}/queue", [])->assertStatus(422);
});

it('mientras se restaura, el asistente de WhatsApp no reserva ni cambia citas y pide volver a escribir', function () {
    $this->setRules($this->co->tenant, ['assistant.can_book' => true, 'booking.enabled' => true]);
    $clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    DB::table('tenants')->where('id', $this->co->tenant->id)->update(['restoring_since' => now()]);
    $antes = DB::table('appointments')->where('tenant_id', $this->co->tenant->id)->count();

    $tools = new Tools(Tenant::findOrFail($this->co->tenant->id), $clienta, (object) ['id' => 'x']);

    foreach (Tools::WRITES as $nombre) {
        expect($tools->names())->toContain($nombre)
            ->and($tools->run($nombre, ['appointment_id' => (string) Str::uuid(), 'starts_at' => '2030-01-01T10:00']))->toBe(['ok' => false, 'error' => Tools::PAUSED]);
    }

    expect($tools->run('ver_servicios', [])['ok'] ?? true)->not->toBeFalse()
        ->and(DB::table('appointments')->where('tenant_id', $this->co->tenant->id)->count())->toBe($antes);
});

it('la consola muestra cuánto ocupan todos los respaldos y avisa en ámbar si pasa el tope', function () {
    $admin = rfAdmin();
    rfFila($this->co->tenant->id, 'ready', ['size_bytes' => 3 * 1048576]);
    rfFila($this->co->tenant->id, 'failed', ['size_bytes' => 50 * 1048576]);
    DB::table('backups')->insert(['id' => (string) Str::uuid(), 'scope' => 'platform', 'tenant_id' => null, 'kind' => 'manual', 'status' => 'ready', 'size_bytes' => 1048576, 'created_at' => now(), 'updated_at' => now()]);

    $respuesta = $this->as($admin)->getJson('/api/admin/backups?scope=tenant')->assertOk()
        ->assertJsonPath('disk.size_bytes', 4 * 1048576)->assertJsonPath('disk.size', '4,0 MB')->assertJsonPath('disk.over', false)->assertJsonPath('disk.warning', null)->json();
    $this->assertContrato($respuesta, 'respaldos-consola', 'AdminBackupCompanies');

    config(['backups.disk_warn_gb' => 0.001]);
    $aviso = $this->as($admin)->getJson('/api/admin/backups?scope=tenant')->assertOk()->assertJsonPath('disk.over', true)->json('disk.warning');

    expect($aviso)->toContain('4,0 MB')->toContain('tope');
});

it('al abrir Respaldos se limpian los que se quedaron colgados', function () {
    $id = rfFila($this->co->tenant->id, 'running', ['started_at' => now()->subHours(2), 'created_at' => now()->subHours(2)]);

    $fila = collect($this->as($this->co->owner)->getJson('/api/backups')->assertOk()->json())->firstWhere('id', $id);

    expect($fila['status'])->toBe('failed')->and($fila['error'])->toBe(TenantBackups::INTERRUPTED);
});

it('la descarga con adjuntos lleva el Excel y cada adjunto dentro del zip', function () {
    Files::disk()->put("care-records/{$this->co->tenant->id}/ficha/foto.txt", 'hola foto');
    $backup = rfRespaldo($this->co->tenant->id);
    $url = collect($this->as($this->co->owner)->getJson('/api/backups')->json())->firstWhere('id', $backup->id)['download_url'];

    $respuesta = $this->get($url)->assertOk();
    $zip = new ZipArchive();
    $zip->open($respuesta->baseResponse->getFile()->getPathname());

    expect($zip->getFromName('adjuntos/ficha/foto.txt'))->toBe('hola foto')
        ->and($zip->getFromName('datos.xlsx'))->toBe(Files::disk()->get($backup->excel_path));
    $zip->close();
});

it('si restaura alguien de la plataforma, las columnas obligatorias de usuario quedan con el dueño de la empresa', function () {
    $admin = rfAdmin();
    $metodo = new ReflectionMethod(Restorer::class, 'standIn');

    expect($metodo->invoke(null, Tenant::findOrFail($this->co->tenant->id), $admin))->toBe($this->co->owner->id)
        ->and($metodo->invoke(null, Tenant::findOrFail($this->co->tenant->id), $this->co->owner))->toBe($this->co->owner->id);
});

it('al empezar a restaurar se borra el resultado de la restauración anterior', function () {
    $backup = rfRespaldo($this->co->tenant->id);
    DB::table('backups')->where('id', $backup->id)->update(['result' => json_encode(['kept_sales' => 9, 'kept_codes' => ['V-1']])]);
    Files::disk()->delete($backup->path);

    $this->as($this->co->owner)->postJson("/api/backups/{$backup->id}/restore", ['confirm_name' => $this->co->tenant->name, 'password' => 'clave-de-prueba-123'])->assertStatus(202);

    expect(DB::table('backups')->where('id', $backup->id)->value('result'))->toBeNull()
        ->and(DB::table('backups')->where('id', $backup->id)->value('status'))->toBe('ready')
        ->and(DB::table('backups')->where('id', $backup->id)->value('error'))->not->toBeNull();
});

it('en la consola, una empresa suspendida tiene su propio aviso y no el de «Tu empresa»', function () {
    $admin = rfAdmin();
    $backup = rfRespaldo($this->co->tenant->id);
    DB::table('tenants')->where('id', $this->co->tenant->id)->update(['status' => 'suspended']);

    $this->as($admin)->postJson('/api/admin/backups', ['scope' => 'tenant', 'tenant_id' => $this->co->tenant->id])
        ->assertStatus(423)->assertJsonPath('message', TenantBackups::ADMIN_SUSPENDED);
    $this->as($admin)->postJson("/api/admin/backups/{$backup->id}/restore", ['confirm' => $this->co->tenant->name, 'password' => 'clave-de-prueba-123'])
        ->assertStatus(423)->assertJsonPath('message', TenantBackups::ADMIN_SUSPENDED);

    expect(TenantBackups::ADMIN_SUSPENDED)->toStartWith('Esta empresa');
});
