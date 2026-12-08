<?php

use App\Jobs\RunBackup;
use App\Jobs\RunRestore;
use App\Models\Backup;
use App\Models\Tenant;
use App\Support\Backups\Snapshot;
use App\Support\Backups\TenantBackups;
use App\Support\Files;
use App\Support\Rls;
use App\Support\Subscriptions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once dirname(__DIR__) . '/Rls/helpers.php';

beforeEach(function () {
    Storage::fake('local');
    $this->co = $this->company();
});

afterEach(function () {
    superRole();
    Rls::clear();
});

function respaldoListo(string $tenantId, string $kind = 'manual', ?Carbon $fecha = null, string $estado = 'ready', ?string $por = null): Backup
{
    $id = (string) Str::uuid();
    $carpeta = "backups/{$tenantId}/{$id}";
    $conArchivos = $estado === 'ready';

    if ($conArchivos) {
        Files::disk()->put("{$carpeta}/data.json.gz.enc", 'x');
        Files::disk()->put("{$carpeta}/datos.xlsx", 'x');
    }

    DB::table('backups')->insert([
        'id' => $id, 'scope' => 'tenant', 'tenant_id' => $tenantId, 'kind' => $kind, 'status' => $estado,
        'path' => $conArchivos ? "{$carpeta}/data.json.gz.enc" : null, 'excel_path' => $conArchivos ? "{$carpeta}/datos.xlsx" : null,
        'size_bytes' => 4404019, 'schema_migrations' => json_encode([]), 'created_by' => $por,
        'created_at' => $fecha ?? now(), 'updated_at' => $fecha ?? now(),
    ]);

    return Backup::withoutGlobalScopes()->find($id);
}

function respaldosDe(string $tenantId, string $kind): array
{
    return DB::table('backups')->where('tenant_id', $tenantId)->where('kind', $kind)->orderBy('created_at')->pluck('id')->all();
}

function bitacora(string $tenantId, string $accion): int
{
    return DB::table('audit_events')->where('tenant_id', $tenantId)->where('action', $accion)->count();
}

function suspender(object $co): void
{
    DB::table('subscriptions')->where('tenant_id', $co->tenant->id)->update(['status' => 'canceled', 'canceled_at' => now()]);
    Subscriptions::forget($co->tenant->id);
}

it('el administrador hace un respaldo: primero Preparando y luego Listo', function () {
    $creado = $this->as($this->co->owner)->postJson('/api/backups')->assertCreated()->json();

    expect($creado['status'])->toBe('queued')
        ->and($creado['status_label'])->toBe('Preparando')
        ->and($creado['kind'])->toBe('manual')
        ->and($creado['kind_label'])->toBe('Manual')
        ->and($creado['can_restore'])->toBeFalse()
        ->and($creado['can_delete'])->toBeFalse();

    $lista = $this->as($this->co->owner)->getJson('/api/backups')->assertOk()->json();
    $fila = collect($lista)->firstWhere('id', $creado['id']);

    expect($fila['status'])->toBe('ready')
        ->and($fila['status_label'])->toBe('Listo')
        ->and($fila['by'])->toBe('Dueña Prueba')
        ->and($fila['size'])->toMatch('/^\d+(,\d)? (KB|MB|B)$/')
        ->and($fila['can_restore'])->toBeTrue()
        ->and($fila['can_delete'])->toBeTrue()
        ->and($fila['reason'])->toBeNull();
});

it('recepción recibe 403 en todo lo de respaldos', function () {
    $recepcion = $this->staff($this->co, 'reception');
    $respaldo = respaldoListo($this->co->tenant->id);

    $this->as($recepcion);
    $this->getJson('/api/backups')->assertForbidden();
    $this->postJson('/api/backups')->assertForbidden();
    $this->postJson("/api/backups/{$respaldo->id}/restore", ['confirm_name' => $this->co->tenant->name, 'password' => 'clave-de-prueba-123'])->assertForbidden();
    $this->deleteJson("/api/backups/{$respaldo->id}")->assertForbidden();
    expect(DB::table('backups')->where('tenant_id', $this->co->tenant->id)->count())->toBe(1);
});

it('dos pedidos seguidos: el segundo recibe 409 y solo hay un respaldo', function () {
    respaldoListo($this->co->tenant->id, 'manual', null, 'queued');

    $this->as($this->co->owner)->postJson('/api/backups')->assertStatus(409)->assertJsonPath('message', 'Ya hay un respaldo en curso');
    expect(DB::table('backups')->where('tenant_id', $this->co->tenant->id)->count())->toBe(1);
});

it('una empresa suspendida descarga, pero no hace respaldos ni restaura', function () {
    $respaldo = respaldoListo($this->co->tenant->id);
    suspender($this->co);

    $lista = $this->as($this->co->owner)->getJson('/api/backups')->assertOk()->json();
    expect($lista[0]['can_restore'])->toBeFalse()->and($lista[0]['reason'])->toContain('solo lectura');

    $this->as($this->co->owner)->postJson('/api/backups')->assertStatus(423);
    $this->as($this->co->owner)->postJson("/api/backups/{$respaldo->id}/restore", ['confirm_name' => $this->co->tenant->name, 'password' => 'clave-de-prueba-123'])->assertStatus(423);

    $this->get($lista[0]['download_url'])->assertOk();
});

it('una empresa con estado suspendido no recibe respaldos manuales', function () {
    DB::table('tenants')->where('id', $this->co->tenant->id)->update(['status' => 'suspended']);
    $tenant = Tenant::find($this->co->tenant->id);

    expect(fn () => TenantBackups::request($tenant, $this->co->owner, 'manual'))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
});

it('restaurar con el nombre o la contraseña mal escritos responde 422', function () {
    Queue::fake();
    config(['queue.supervised' => true, 'queue.default' => 'database']);
    $respaldo = respaldoListo($this->co->tenant->id);

    $this->as($this->co->owner)->postJson("/api/backups/{$respaldo->id}/restore", ['confirm_name' => 'Otra empresa', 'password' => 'clave-de-prueba-123'])
        ->assertStatus(422)->assertJsonValidationErrors(['confirm_name' => 'El nombre no coincide']);
    $this->as($this->co->owner)->postJson("/api/backups/{$respaldo->id}/restore", ['confirm_name' => $this->co->tenant->name, 'password' => 'mala-clave'])
        ->assertStatus(422)->assertJsonValidationErrors(['password' => 'Contraseña incorrecta']);

    Queue::assertNotPushed(RunRestore::class);
    expect(DB::table('backups')->where('id', $respaldo->id)->value('status'))->toBe('ready');
});

it('restaurar encola un solo trabajo y el segundo clic recibe 409', function () {
    Queue::fake();
    config(['queue.supervised' => true, 'queue.default' => 'database']);
    $respaldo = respaldoListo($this->co->tenant->id);
    $datos = ['confirm_name' => $this->co->tenant->name, 'password' => 'clave-de-prueba-123'];

    $this->as($this->co->owner)->postJson("/api/backups/{$respaldo->id}/restore", $datos)->assertStatus(202)->assertJsonPath('status', 'restoring');
    $this->as($this->co->owner)->postJson("/api/backups/{$respaldo->id}/restore", $datos)->assertStatus(409);

    Queue::assertPushed(RunRestore::class, 1);
    expect(DB::table('backups')->where('id', $respaldo->id)->value('status'))->toBe('restoring');
});

it('no se puede restaurar un respaldo que no está listo', function () {
    Queue::fake();
    config(['queue.supervised' => true, 'queue.default' => 'database']);
    $viejo = respaldoListo($this->co->tenant->id, 'manual', null, 'incompatible');

    $this->as($this->co->owner)->postJson("/api/backups/{$viejo->id}/restore", ['confirm_name' => $this->co->tenant->name, 'password' => 'clave-de-prueba-123'])->assertStatus(422);
    Queue::assertNotPushed(RunRestore::class);

    $lista = $this->as($this->co->owner)->getJson('/api/backups')->assertOk()->json();
    expect($lista[0]['can_restore'])->toBeFalse()->and($lista[0]['reason'])->toBe('No se puede restaurar (versión anterior)');
});

it('el octavo automático borra el más antiguo', function () {
    $ids = [];

    foreach (range(8, 1) as $dias) {
        $ids[] = respaldoListo($this->co->tenant->id, 'auto', now()->subDays($dias))->id;
    }

    $borrados = TenantBackups::prune($this->co->tenant);

    expect($borrados)->toBe(1)
        ->and(respaldosDe($this->co->tenant->id, 'auto'))->toHaveCount(7)->not->toContain($ids[0]);
    expect(Files::disk()->exists("backups/{$this->co->tenant->id}/{$ids[0]}/data.json.gz.enc"))->toBeFalse()
        ->and(Files::disk()->exists("backups/{$this->co->tenant->id}/{$ids[1]}/data.json.gz.enc"))->toBeTrue();
});

it('el sexto manual borra el manual más antiguo', function () {
    $viejos = [];

    foreach (range(5, 1) as $dias) {
        $viejos[] = respaldoListo($this->co->tenant->id, 'manual', now()->subDays($dias))->id;
    }

    $this->as($this->co->owner)->postJson('/api/backups')->assertCreated();

    $manuales = respaldosDe($this->co->tenant->id, 'manual');
    expect($manuales)->toHaveCount(5)->not->toContain($viejos[0])->toContain($viejos[1]);
});

it('los de antes de restaurar se borran a los 30 días', function () {
    $antiguo = respaldoListo($this->co->tenant->id, 'pre_restore', now()->subDays(31));
    $reciente = respaldoListo($this->co->tenant->id, 'pre_restore', now()->subDays(29));
    respaldoListo($this->co->tenant->id, 'manual');

    TenantBackups::prune($this->co->tenant);

    expect(respaldosDe($this->co->tenant->id, 'pre_restore'))->toBe([$reciente->id])->not->toContain($antiguo->id);
});

it('al limpiar nunca se borra uno en curso ni el último respaldo listo de la empresa', function () {
    $listo = respaldoListo($this->co->tenant->id, 'auto', now()->subDays(20));
    $enCurso = [];

    foreach (range(1, 8) as $n) {
        $enCurso[] = respaldoListo($this->co->tenant->id, 'auto', now()->subDays(8 - $n), $n === 8 ? 'queued' : 'failed')->id;
    }

    TenantBackups::prune($this->co->tenant);

    $quedan = respaldosDe($this->co->tenant->id, 'auto');
    expect($quedan)->toContain($listo->id)->toContain($enCurso[7]);
});

it('no se puede borrar un automático, un manual sí', function () {
    $auto = respaldoListo($this->co->tenant->id, 'auto');
    $manual = respaldoListo($this->co->tenant->id, 'manual');

    $this->as($this->co->owner)->deleteJson("/api/backups/{$auto->id}")->assertStatus(422);
    expect(DB::table('backups')->where('id', $auto->id)->exists())->toBeTrue();

    $this->as($this->co->owner)->deleteJson("/api/backups/{$manual->id}")->assertOk();
    expect(DB::table('backups')->where('id', $manual->id)->exists())->toBeFalse()
        ->and(Files::disk()->exists("backups/{$this->co->tenant->id}/{$manual->id}/data.json.gz.enc"))->toBeFalse();
});

it('no se puede borrar un respaldo de otra empresa', function () {
    $otra = $this->company();
    $ajeno = respaldoListo($otra->tenant->id);

    $this->as($this->co->owner)->deleteJson("/api/backups/{$ajeno->id}")->assertNotFound();
    $this->as($this->co->owner)->postJson("/api/backups/{$ajeno->id}/restore", ['confirm_name' => $this->co->tenant->name, 'password' => 'clave-de-prueba-123'])->assertNotFound();
    expect(DB::table('backups')->where('id', $ajeno->id)->exists())->toBeTrue();
    expect($this->as($this->co->owner)->getJson('/api/backups')->json())->toBe([]);
});

it('descargar baja el Excel y nunca el archivo interno; con adjuntos baja un zip', function () {
    $this->as($this->co->owner)->postJson('/api/backups')->assertCreated();
    $fila = $this->as($this->co->owner)->getJson('/api/backups')->json()[0];

    $respuesta = $this->get($fila['download_url'])->assertOk();
    expect($respuesta->headers->get('content-disposition'))->toContain('.xlsx')->not->toContain('.enc');

    Files::disk()->put("care-records/{$this->co->tenant->id}/ficha/foto.txt", 'hola');
    $this->as($this->co->owner)->postJson('/api/backups')->assertStatus(201);
    DB::table('backups')->where('id', $fila['id'])->delete();
    $con = $this->as($this->co->owner)->getJson('/api/backups')->json()[0];

    $zip = $this->get($con['download_url'])->assertOk();
    expect($zip->headers->get('content-disposition'))->toContain('.zip');
});

it('el enlace de descarga sin firma o de alguien sin permiso no sirve', function () {
    $respaldo = respaldoListo($this->co->tenant->id);

    $this->get("/api/backups/{$respaldo->id}/download")->assertForbidden();

    $url = $this->as($this->co->owner)->getJson('/api/backups')->json()[0]['download_url'];
    $this->get($url)->assertOk();

    $recepcion = $this->staff($this->co, 'reception');
    $firmado = \Illuminate\Support\Facades\URL::temporarySignedRoute('backups.download', now()->addMinutes(5), ['backup' => $respaldo->id, 'u' => $recepcion->id], false);
    $this->get($firmado)->assertForbidden();

    $vencido = \Illuminate\Support\Facades\URL::temporarySignedRoute('backups.download', now()->subMinute(), ['backup' => $respaldo->id, 'u' => $this->co->owner->id], false);
    $this->get($vencido)->assertForbidden();
});

it('todo queda en la bitácora', function () {
    Queue::fake();
    config(['queue.supervised' => true, 'queue.default' => 'database']);
    $tenantId = $this->co->tenant->id;
    $this->as($this->co->owner)->postJson('/api/backups')->assertCreated();
    $listo = respaldoListo($tenantId);
    DB::table('backups')->where('status', 'queued')->delete();
    $descarga = $this->as($this->co->owner)->getJson('/api/backups')->json()[0]['download_url'];
    $this->get($descarga)->assertOk();
    $this->as($this->co->owner)->postJson("/api/backups/{$listo->id}/restore", ['confirm_name' => $this->co->tenant->name, 'password' => 'clave-de-prueba-123'])->assertStatus(202);
    $otro = respaldoListo($tenantId);
    $this->as($this->co->owner)->deleteJson("/api/backups/{$otro->id}")->assertOk();

    foreach (['backup.created', 'backup.downloaded', 'backup.restore_requested', 'backup.deleted'] as $accion) {
        expect(bitacora($tenantId, $accion))->toBe(1);
    }

    expect(DB::table('audit_events')->where('action', 'backup.created')->value('actor_user_id'))->toBe($this->co->owner->id)
        ->and(DB::table('audit_events')->where('action', 'backup.downloaded')->value('actor_user_id'))->toBe($this->co->owner->id);
});

it('el trabajo del respaldo corre con la empresa y deja el respaldo listo', function () {
    Queue::fake();
    config(['queue.supervised' => true, 'queue.default' => 'database']);
    $creado = $this->as($this->co->owner)->postJson('/api/backups')->assertCreated()->json();

    Queue::assertPushed(RunBackup::class, fn ($job) => $job->queue === 'reports' && $job->backupId === $creado['id']);
    expect(DB::table('backups')->where('id', $creado['id'])->value('status'))->toBe('queued');

    (new RunBackup($creado['id'], $this->co->tenant->id))->handle();

    expect(DB::table('backups')->where('id', $creado['id'])->value('status'))->toBe('ready');
});

it('el comando de la noche hace un automático por empresa activa y se salta a la que ya tiene uno en curso', function () {
    $suspendida = $this->company();
    DB::table('tenants')->where('id', $suspendida->tenant->id)->update(['status' => 'suspended']);
    $ocupada = $this->company();
    respaldoListo($ocupada->tenant->id, 'manual', null, 'running');
    $borrada = $this->company();
    DB::table('tenants')->where('id', $borrada->tenant->id)->update(['deleted_at' => now()]);

    Artisan::call('tenants:backup');

    $autos = fn (string $id) => DB::table('backups')->where('tenant_id', $id)->where('kind', 'auto')->count();
    expect($autos($this->co->tenant->id))->toBe(1)
        ->and($autos($suspendida->tenant->id))->toBe(0)
        ->and($autos($borrada->tenant->id))->toBe(0)
        ->and($autos($ocupada->tenant->id))->toBe(0)
        ->and(DB::table('backups')->where('tenant_id', $this->co->tenant->id)->where('kind', 'auto')->value('status'))->toBe('ready')
        ->and(DB::table('backups')->where('tenant_id', $this->co->tenant->id)->value('created_by'))->toBeNull();
});

it('el comando de la noche está programado a las 03:30 de Lima sin superponerse', function () {
    $evento = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->first(fn ($e) => str_contains($e->command, 'tenants:backup'));

    expect($evento)->not->toBeNull()
        ->and($evento->expression)->toBe('30 3 * * *')
        ->and($evento->timezone)->toBe('America/Lima')
        ->and($evento->withoutOverlapping)->toBeTrue();
});

it('el contrato de respaldos está completo, sus rutas existen y las respuestas lo siguen', function () {
    $respaldo = respaldoListo($this->co->tenant->id);
    $creado = $this->as($this->co->owner)->postJson('/api/backups')->assertCreated()->json();
    $this->assertContrato($creado, 'respaldos', 'BackupRow');

    foreach ($this->as($this->co->owner)->getJson('/api/backups')->assertOk()->json() as $fila) {
        $this->assertContrato($fila, 'respaldos', 'BackupRow');
    }

    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/respaldos.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }

    $this->assertContrato($this->as($this->co->owner)->deleteJson("/api/backups/{$respaldo->id}")->assertOk()->json(), 'respaldos', 'BackupDeleted');
    expect(DB::table('backups')->where('id', $respaldo->id)->exists())->toBeFalse();
});

it('con la cola supervisada el nocturno deja un solo respaldo listo y no encola trabajo duplicado', function () {
    Queue::fake();
    config(['queue.supervised' => true, 'queue.default' => 'database']);

    Artisan::call('tenants:backup');

    Queue::assertNotPushed(RunBackup::class);
    $filas = DB::table('backups')->where('tenant_id', $this->co->tenant->id)->get();
    expect($filas)->toHaveCount(1)->and($filas[0]->status)->toBe('ready')->and($filas[0]->kind)->toBe('auto');
});

it('un segundo intento sobre el mismo respaldo no hace nada', function () {
    $respaldo = respaldoListo($this->co->tenant->id, 'manual', null, 'queued');

    TenantBackups::execute($respaldo->id);
    $primero = DB::table('backups')->where('id', $respaldo->id)->first();
    expect($primero->status)->toBe('ready');

    DB::table('backups')->where('id', $respaldo->id)->update(['status' => 'running']);
    TenantBackups::execute($respaldo->id);
    expect(DB::table('backups')->where('id', $respaldo->id)->value('status'))->toBe('running')
        ->and(DB::table('backups')->where('id', $respaldo->id)->value('finished_at'))->toBe($primero->finished_at);
});
it('un respaldo colgado de hace más de una hora no bloquea uno nuevo y queda como fallido', function () {
    $colgado = respaldoListo($this->co->tenant->id, 'manual', now()->subHours(3), 'running');
    DB::table('backups')->where('id', $colgado->id)->update(['started_at' => now()->subHours(2)]);

    $this->as($this->co->owner)->postJson('/api/backups')->assertCreated();

    $fila = DB::table('backups')->where('id', $colgado->id)->first();
    expect($fila->status)->toBe('failed')->and($fila->error)->toBe('El respaldo se interrumpió. Vuelve a intentarlo.');
});

it('un respaldo en curso reciente sí da 409 y un restaurando reciente no se toca', function () {
    respaldoListo($this->co->tenant->id, 'manual', now()->subMinutes(5), 'running');
    $this->as($this->co->owner)->postJson('/api/backups')->assertStatus(409);

    $restaurando = respaldoListo($this->co->tenant->id, 'manual', now()->subMinutes(30), 'restoring');
    TenantBackups::sweep($this->co->tenant);
    expect(DB::table('backups')->where('id', $restaurando->id)->value('status'))->toBe('restoring');

    DB::table('backups')->where('id', $restaurando->id)->update(['updated_at' => now()->subHours(5)]);
    TenantBackups::sweep($this->co->tenant);
    expect(DB::table('backups')->where('id', $restaurando->id)->value('status'))->toBe('ready');
});