<?php

use App\Models\Backup;
use App\Support\Backups\Snapshot;
use App\Support\Backups\TenantTables;
use App\Support\Files;
use App\Support\Rls;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once dirname(__DIR__) . '/Rls/helpers.php';

beforeEach(function () {
    Storage::fake('local');
});

afterEach(function () {
    superRole();
    Rls::clear();
});

function clienteDe(string $tenantId, string $nombre): string
{
    $id = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $id, 'tenant_id' => $tenantId, 'code' => 'R-' . Str::random(6), 'first_name' => $nombre, 'last_name' => 'Respaldo']);

    return $id;
}

function respaldoNuevo(string $tenantId): Backup
{
    return Backup::create(['scope' => 'tenant', 'tenant_id' => $tenantId, 'kind' => 'manual', 'status' => 'queued']);
}

function eventoDeLead(string $tenantId): string
{
    $lead = (string) Str::uuid();
    DB::table('web_leads')->insert(['id' => $lead, 'tenant_id' => $tenantId, 'name' => 'Lead ' . Str::random(4), 'source' => 'web']);
    $evento = (string) Str::uuid();
    DB::table('web_lead_events')->insert(['id' => $evento, 'lead_id' => $lead, 'kind' => 'note']);

    return $evento;
}

function etapaDe(string $tenantId): string
{
    $embudo = (string) Str::uuid();
    $etapa = (string) Str::uuid();
    DB::table('pipelines')->insert(['id' => $embudo, 'tenant_id' => $tenantId, 'name' => 'Embudo']);
    DB::table('pipeline_stages')->insert(['id' => $etapa, 'pipeline_id' => $embudo, 'name' => 'Etapa']);

    return $etapa;
}

function etapasDe(string $tenantId): array
{
    return DB::table('pipeline_stages as s')->join('pipelines as p', 'p.id', '=', 's.pipeline_id')->where('p.tenant_id', $tenantId)->pluck('s.id')->all();
}

it('el respaldo trae las citas, los clientes y los adjuntos de la empresa, y nada de otra', function () {
    $a = $this->company();
    $b = $this->company();
    $clienteA = clienteDe($a->tenant->id, 'Marisol');
    $clienteB = clienteDe($b->tenant->id, 'Roberto');

    $pipelineA = (string) Str::uuid();
    $pipelineB = (string) Str::uuid();
    DB::table('pipelines')->insert([['id' => $pipelineA, 'tenant_id' => $a->tenant->id, 'name' => 'Embudo A'], ['id' => $pipelineB, 'tenant_id' => $b->tenant->id, 'name' => 'Embudo B']]);
    $etapaA = (string) Str::uuid();
    $etapaB = (string) Str::uuid();
    DB::table('pipeline_stages')->insert([['id' => $etapaA, 'pipeline_id' => $pipelineA, 'name' => 'Etapa A'], ['id' => $etapaB, 'pipeline_id' => $pipelineB, 'name' => 'Etapa B']]);

    $eventoA = eventoDeLead($a->tenant->id);
    $eventoB = eventoDeLead($b->tenant->id);

    Files::disk()->put("care-records/{$a->tenant->id}/ficha1/foto.txt", 'adjunto de A');
    Files::disk()->put("care-records/{$b->tenant->id}/ficha9/foto.txt", 'adjunto de B');

    $backup = respaldoNuevo($a->tenant->id);
    Snapshot::capture($backup);
    $backup->refresh();

    expect($backup->status)->toBe(Backup::READY)
        ->and($backup->size_bytes)->toBeGreaterThan(0)
        ->and($backup->schema_migrations)->not->toBe([])
        ->and($backup->path)->toBe("backups/{$a->tenant->id}/{$backup->id}/data.json.gz.enc")
        ->and($backup->excel_path)->toBe("backups/{$a->tenant->id}/{$backup->id}/datos.xlsx")
        ->and(Files::disk()->exists($backup->path))->toBeTrue()
        ->and(Files::disk()->exists($backup->excel_path))->toBeTrue()
        ->and($backup->files_path)->toBe("backups/{$a->tenant->id}/{$backup->id}/files.json")
        ->and(array_keys(\App\Support\Backups\Attachments::files($backup)))->toBe(['care-records/ficha1/foto.txt'])
        ->and(Files::disk()->get(\App\Support\Backups\Attachments::files($backup)['care-records/ficha1/foto.txt']))->toBe('adjunto de A');

    $leido = Snapshot::read($backup);

    expect($leido)->toHaveKeys(['tenant', 'tables'])
        ->and($leido['tenant_id'])->toBe($a->tenant->id)
        ->and($leido['format'])->toBe(1)
        ->and($leido['tables'])->toHaveKey('appointments');

    $clientes = array_column($leido['tables']['customers'], 'id');
    expect($clientes)->toContain($clienteA)->not->toContain($clienteB);

    $etapas = array_column($leido['tables']['pipeline_stages'], 'id');
    expect($etapas)->toContain($etapaA)->not->toContain($etapaB);

    foreach ($leido['tables'] as $tabla => $filas) {
        foreach ($filas as $fila) {
            if (array_key_exists('tenant_id', $fila)) {
                expect($fila['tenant_id'])->toBe($a->tenant->id);
            }
        }
    }

    expect($leido['tables'])->not->toHaveKeys(['web_leads', 'web_lead_events'])
        ->and(json_encode($leido))->not->toContain($eventoA)->not->toContain($eventoB);

    $citasA = DB::table('appointments')->where('tenant_id', $a->tenant->id)->count();
    expect($leido['tables']['appointments'])->toHaveCount($citasA);
});

it('sin archivos, el respaldo queda listo y anota qué carpetas revisó', function () {
    $a = $this->company();
    $backup = respaldoNuevo($a->tenant->id);
    Snapshot::capture($backup);

    expect($backup->refresh()->status)->toBe(Backup::READY)->and(\App\Support\Backups\Attachments::files($backup))->toBe([])
        ->and(\App\Support\Backups\Attachments::folders($backup))->toBe(array_keys(\App\Support\Backups\StoredFolders::TENANT));
});

it('el archivo queda cifrado', function () {
    $a = $this->company();
    clienteDe($a->tenant->id, 'Marisol');
    $backup = respaldoNuevo($a->tenant->id);
    Snapshot::capture($backup);
    $backup->refresh();

    $crudo = file_get_contents(Storage::disk('local')->path($backup->path));

    expect($crudo)->not->toContain('Marisol')->not->toContain($a->tenant->id)->and(@gzdecode($crudo))->toBeFalse();
});

it('un respaldo anterior a una columna obligatoria nueva queda como no restaurable', function () {
    $a = $this->company();
    clienteDe($a->tenant->id, 'Marisol');
    $backup = respaldoNuevo($a->tenant->id);
    Snapshot::capture($backup);

    expect(Snapshot::compatible($backup->refresh()))->toBeTrue();

    DB::statement("ALTER TABLE customers ADD COLUMN columna_nueva_obligatoria text NOT NULL DEFAULT 'x'");
    DB::statement('ALTER TABLE customers ALTER COLUMN columna_nueva_obligatoria DROP DEFAULT');

    expect(Snapshot::compatible($backup))->toBeFalse();
});

it('una columna nueva con valor por defecto no vuelve incompatible el respaldo', function () {
    $a = $this->company();
    clienteDe($a->tenant->id, 'Marisol');
    $backup = respaldoNuevo($a->tenant->id);
    Snapshot::capture($backup);

    DB::statement("ALTER TABLE customers ADD COLUMN columna_nueva_con_valor text NOT NULL DEFAULT 'x'");

    expect(Snapshot::compatible($backup->refresh()))->toBeTrue();
});

it('una tabla sin filas en el respaldo no lo vuelve incompatible', function () {
    $a = $this->company();
    $backup = respaldoNuevo($a->tenant->id);
    Snapshot::capture($backup);

    $vacia = collect(TenantTables::all())->first(fn ($t) => DB::table($t)->where('tenant_id', $a->tenant->id)->count() === 0);
    DB::statement("ALTER TABLE {$vacia} ADD COLUMN nueva_obligatoria text NOT NULL DEFAULT 'x'");
    DB::statement("ALTER TABLE {$vacia} ALTER COLUMN nueva_obligatoria DROP DEFAULT");

    expect(Snapshot::compatible($backup->refresh()))->toBeTrue();
});

it('una migración nueva marcada como rompedora vuelve incompatible el respaldo', function () {
    $a = $this->company();
    $backup = respaldoNuevo($a->tenant->id);
    Snapshot::capture($backup);
    $backup->refresh();

    expect(Snapshot::BREAKING)->toBe([]);

    $backup->schema_migrations = array_slice($backup->schema_migrations, 0, -1);
    $backup->save();
    $ultima = DB::table('migrations')->orderByDesc('id')->value('migration');

    expect(Snapshot::compatible($backup, [$ultima]))->toBeFalse()->and(Snapshot::compatible($backup))->toBeTrue();
});

it('si algo falla, el respaldo queda como fallido con un aviso claro y sin archivos a medias', function () {
    $a = $this->company();
    Files::disk()->put("care-records/{$a->tenant->id}/ficha1/foto.txt", 'adjunto');
    $backup = respaldoNuevo($a->tenant->id);
    $real = Storage::disk('local');
    $llamadas = 0;
    $disco = Mockery::mock($real)->makePartial();
    $disco->shouldReceive('put')->andReturnUsing(function (...$args) use ($real, &$llamadas) {
        if (++$llamadas >= 2) {
            throw new RuntimeException('disco lleno');
        }

        return $real->put(...$args);
    });
    Storage::set('local', $disco);

    Snapshot::capture($backup);

    $backup->refresh();

    expect($backup->status)->toBe(Backup::FAILED)
        ->and($backup->error)->toBe('No se pudo guardar el respaldo. Inténtalo de nuevo.')
        ->and(Files::disk()->allFiles("backups/{$a->tenant->id}/{$backup->id}"))->toBe([])
        ->and($backup->path)->toBeNull();
});

it('con el rol real de la aplicación y sin empresa fijada, el respaldo queda listo y no trae datos de otra empresa', function () {
    $a = $this->company();
    $b = $this->company();
    $clienteA = clienteDe($a->tenant->id, 'Marisol');
    $clienteB = clienteDe($b->tenant->id, 'Roberto');
    $etapaA = etapaDe($a->tenant->id);
    $etapaB = etapaDe($b->tenant->id);
    $backup = respaldoNuevo($a->tenant->id);

    appRole();
    Rls::clear();
    Snapshot::capture($backup);
    superRole();
    $backup->refresh();

    expect($backup->status)->toBe(Backup::READY)->and($backup->started_at)->not->toBeNull()->and($backup->finished_at)->not->toBeNull();

    $leido = Snapshot::read($backup);

    expect(array_column($leido['tables']['customers'], 'id'))->toContain($clienteA)->not->toContain($clienteB)
        ->and(array_column($leido['tables']['pipeline_stages'], 'id'))->toContain($etapaA)->not->toContain($etapaB);
});

it('con el rol real de la aplicación, si algo falla el respaldo queda como fallido con su aviso', function () {
    $a = $this->company();
    $backup = respaldoNuevo($a->tenant->id);
    $real = Storage::disk('local');
    $disco = Mockery::mock($real)->makePartial();
    $disco->shouldReceive('put')->andThrow(new RuntimeException('disco lleno'));
    Storage::set('local', $disco);

    appRole();
    Rls::clear();
    Snapshot::capture($backup);
    superRole();
    $backup->refresh();

    expect($backup->status)->toBe(Backup::FAILED)->and($backup->error)->toBe('No se pudo guardar el respaldo. Inténtalo de nuevo.')->and($backup->finished_at)->not->toBeNull();
});
