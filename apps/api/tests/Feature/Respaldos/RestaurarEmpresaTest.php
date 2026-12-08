<?php

use App\Jobs\RunRestore;
use App\Models\Backup;
use App\Models\Customer;
use App\Models\User;
use App\Support\Backups\Restorer;
use App\Support\Backups\Snapshot;
use App\Support\Backups\TenantBackups;
use App\Support\Backups\TenantTables;
use App\Support\Files;
use App\Support\Messaging;
use App\Support\PlatformMail;
use App\Support\Rls;
use Illuminate\Support\Facades\Crypt;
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

function restRespaldar(object $co): Backup
{
    $backup = Backup::create(['scope' => 'tenant', 'tenant_id' => $co->tenant->id, 'kind' => 'manual', 'status' => 'queued']);
    Snapshot::capture($backup);
    DB::table('backups')->where('id', $backup->id)->update(['status' => 'restoring', 'created_at' => now()->subMinutes(5), 'updated_at' => now()]);

    return Backup::withoutGlobalScopes()->find($backup->id);
}

function restReescribir(Backup $backup, callable $cambio): void
{
    $data = $cambio(Snapshot::read($backup));
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    Files::disk()->put($backup->path, Crypt::encryptString((string) gzencode($json, 6)));
}

function restFotos(string $tenantId): array
{
    $children = TenantTables::children();
    $fotos = [];

    foreach (TenantTables::ordered()['tables'] as $tabla) {
        [$filtro, $valores] = Restorer::filter($tabla, $children, $tenantId);
        $fila = DB::selectOne('select count(*) as total, md5(coalesce(string_agg(t::text, \',\' order by t::text), \'\')) as huella from ' . Restorer::quote($tabla) . ' t where t.ctid in (select ' . Restorer::quote($tabla) . '.ctid from ' . Restorer::quote($tabla) . ' where ' . $filtro . ')', $valores);
        $fotos[$tabla] = $fila->total . ':' . $fila->huella;
    }

    return $fotos;
}

function restCliente(string $tenantId, string $nombre): string
{
    $id = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $id, 'tenant_id' => $tenantId, 'code' => 'CLI-' . Str::upper(Str::random(6)), 'first_name' => $nombre, 'last_name' => 'Restaurada', 'email' => Str::lower(Str::random(6)) . '@cliente.test', 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

function restCita(object $test, object $co, string $clienteId, object $servicio, object $pro, int $dias = 3, string $hora = '10:00'): string
{
    $cliente = (object) ['id' => $clienteId];

    return (fn () => $this->book($co, $cliente, $servicio, $pro, $this->at($co->tenant, $hora, $dias))->assertCreated()->json('id'))->call($test);
}

it('restaurar devuelve el cliente borrado y quita la cita creada después', function () {
    $co = $this->company();
    $servicio = $this->servicePriced($co->tenant, 80, 'Corte');
    $pro = $this->professional($co);
    $marisol = restCliente($co->tenant->id, 'Marisol');
    $backup = restRespaldar($co);

    DB::table('customers')->where('id', $marisol)->delete();
    $rosa = restCliente($co->tenant->id, 'Rosa');
    $cita = restCita($this, $co, $rosa, $servicio, $pro);

    $resultado = Restorer::restore($backup, $co->owner);

    expect($resultado['restored'])->toBeTrue()
        ->and($resultado['error'])->toBeNull()
        ->and(DB::table('customers')->where('id', $marisol)->value('first_name'))->toBe('Marisol')
        ->and(DB::table('customers')->where('id', $rosa)->exists())->toBeFalse()
        ->and(DB::table('appointments')->where('id', $cita)->exists())->toBeFalse()
        ->and(DB::table('tenants')->where('id', $co->tenant->id)->value('restoring_since'))->toBeNull()
        ->and(DB::table('backups')->where('id', $backup->id)->value('status'))->toBe('ready')
        ->and(DB::table('backups')->where('id', $backup->id)->value('restored_at'))->not->toBeNull()
        ->and(DB::table('audit_events')->where('tenant_id', $co->tenant->id)->where('action', 'backup.restored')->count())->toBe(1);
});

it('existe el respaldo «antes de restaurar» y guarda cómo estaba la empresa', function () {
    $co = $this->company();
    $backup = restRespaldar($co);
    $rosa = restCliente($co->tenant->id, 'Rosa');

    Restorer::restore($backup, $co->owner);

    $antes = Backup::withoutGlobalScopes()->where('tenant_id', $co->tenant->id)->where('kind', 'pre_restore')->get();
    expect($antes)->toHaveCount(1)
        ->and($antes[0]->status)->toBe('ready')
        ->and($antes[0]->created_by)->toBe($co->owner->id)
        ->and(collect(Snapshot::read($antes[0])['tables']['customers'])->pluck('id'))->toContain($rosa);
});

it('la venta con boleta aceptada por SUNAT creada después se conserva con su cliente, su pago y su cita', function () {
    $co = $this->company();
    $this->openCash($co);
    $servicio = $this->servicePriced($co->tenant, 118, 'Limpieza');
    $pro = $this->professional($co);
    $backup = restRespaldar($co);

    $rosa = restCliente($co->tenant->id, 'Rosa');
    $cita = restCita($this, $co, $rosa, $servicio, $pro);
    $venta = $this->sell($co, [['type' => 'service', 'id' => $servicio->id]]);
    DB::table('sales')->where('id', $venta['id'])->update(['customer_id' => $rosa, 'appointment_id' => $cita]);
    $this->pay($co, $venta['id'], ['method' => 'cash', 'amount' => 118, 'doc_type' => 'boleta'])->assertOk();
    DB::table('invoices')->where('sale_id', $venta['id'])->update(['sunat_status' => 'accepted']);
    $sinPago = $this->sell($co, [['type' => 'service', 'id' => $servicio->id]]);
    $pago = DB::table('payments')->where('sale_id', $venta['id'])->first();
    $codigo = DB::table('sales')->where('id', $venta['id'])->value('code');
    PlatformMail::$outbox = [];

    appRole();
    $resultado = Restorer::restore($backup, $co->owner);
    superRole();

    expect($resultado['restored'])->toBeTrue()
        ->and($resultado['kept_sales'])->toBe(1)
        ->and($resultado['kept_codes'])->toBe([$codigo])
        ->and(DB::table('sales')->where('id', $venta['id'])->value('status'))->toBe('paid')
        ->and(DB::table('sales')->where('id', $sinPago['id'])->exists())->toBeFalse()
        ->and(DB::table('payments')->where('id', $pago->id)->exists())->toBeTrue()
        ->and(DB::table('invoices')->where('sale_id', $venta['id'])->value('sunat_status'))->toBe('accepted')
        ->and(DB::table('sale_items')->where('sale_id', $venta['id'])->count())->toBe(1)
        ->and(DB::table('cash_movements')->where('reference_id', $pago->id)->exists())->toBeTrue()
        ->and(DB::table('customers')->where('id', $rosa)->value('first_name'))->toBe('Rosa')
        ->and(DB::table('appointments')->where('id', $cita)->exists())->toBeTrue()
        ->and(collect(PlatformMail::$outbox)->pluck('body')->implode(' '))->toContain($codigo)
        ->and(collect(PlatformMail::$outbox)->pluck('body')->implode(' '))->toContain('La caja (aperturas, cierres y movimientos de efectivo) se quedó como está hoy');
});

it('el número siguiente de boleta y el código de venta no bajan', function () {
    $co = $this->company();
    $this->openCash($co);
    $servicio = $this->servicePriced($co->tenant, 118, 'Limpieza');

    $primera = $this->sell($co, [['type' => 'service', 'id' => $servicio->id]]);
    $this->pay($co, $primera['id'], ['method' => 'cash', 'amount' => 118, 'doc_type' => 'boleta'])->assertOk();
    $backup = restRespaldar($co);
    $guardado = DB::table('invoice_series')->where('tenant_id', $co->tenant->id)->where('doc_type', 'boleta')->value('next_number');

    foreach ([1, 2] as $vez) {
        $venta = $this->sell($co, [['type' => 'service', 'id' => $servicio->id]]);
        $this->pay($co, $venta['id'], ['method' => 'cash', 'amount' => 118, 'doc_type' => 'boleta'])->assertOk();
    }

    $hoy = DB::table('invoice_series')->where('tenant_id', $co->tenant->id)->where('doc_type', 'boleta')->value('next_number');
    $secuencias = DB::table('tenant_sequences')->where('tenant_id', $co->tenant->id)->pluck('next_value', 'key')->all();

    Restorer::restore($backup, $co->owner);

    expect($hoy)->toBe($guardado + 2)
        ->and(DB::table('invoice_series')->where('tenant_id', $co->tenant->id)->where('doc_type', 'boleta')->value('next_number'))->toBe($hoy)
        ->and(DB::table('tenant_sequences')->where('tenant_id', $co->tenant->id)->pluck('next_value', 'key')->all())->toEqual($secuencias);
});

it('un usuario creado después sigue existiendo y las contraseñas no vuelven atrás', function () {
    $co = $this->company();
    $backup = restRespaldar($co);

    $nueva = $this->staff($co, 'reception', null, 'Nueva Recepcionista');
    $clave = bcrypt('otra-clave-456');
    DB::table('users')->where('id', $co->owner->id)->update(['password_hash' => $clave]);

    Restorer::restore($backup, $co->owner);

    expect(User::find($nueva->id))->not->toBeNull()
        ->and(DB::table('users')->where('id', $co->owner->id)->value('password_hash'))->toBe($clave);
});

it('la cuenta del portal de un cliente queda como está hoy', function () {
    $co = $this->company();
    $clienta = $this->customer($co->tenant, 'Lucía', 'Portal');
    $backup = restRespaldar($co);

    $clave = bcrypt('clave-nueva-789');
    DB::table('customers')->where('id', $clienta->id)->update(['password_hash' => $clave, 'portal_enabled' => false, 'phone' => '999111222']);

    Restorer::restore($backup, $co->owner);

    $fila = DB::table('customers')->where('id', $clienta->id)->first();
    expect($fila->password_hash)->toBe($clave)
        ->and($fila->portal_enabled)->toBeFalse()
        ->and($fila->phone)->toBeNull();
});

it('un cliente suprimido después del respaldo sigue suprimido', function () {
    $co = $this->company();
    $clienta = $this->customer($co->tenant, 'Carmen', 'Privada');
    $backup = restRespaldar($co);

    $this->as($co->owner)->postJson("/api/customers/{$clienta->id}/anonymize", ['confirm' => 'BORRAR'])->assertOk();

    expect(DB::table('data_erasures')->where('tenant_id', $co->tenant->id)->where('table_name', 'customers')->where('row_id', $clienta->id)->count())->toBe(1);

    Restorer::restore($backup, $co->owner);

    $fila = DB::table('customers')->where('id', $clienta->id)->first();
    expect($fila->anonymized_at)->not->toBeNull()
        ->and($fila->first_name)->toBe('Cliente')
        ->and($fila->email)->toBeNull()
        ->and(DB::table('data_erasures')->where('row_id', $clienta->id)->count())->toBe(1);
});

it('restaurar la empresa A no cambia ni una fila de la empresa B, aunque B no existiera en el respaldo', function () {
    $a = $this->company();
    $restoA = restCliente($a->tenant->id, 'Ana');
    $backup = restRespaldar($a);

    $b = $this->company();
    $servicioB = $this->servicePriced($b->tenant, 50, 'Manicure');
    $proB = $this->professional($b);
    $clienteB = restCliente($b->tenant->id, 'Beto');
    restCita($this, $b, $clienteB, $servicioB, $proB);
    $pipeline = DB::table('pipelines')->where('tenant_id', $b->tenant->id)->value('id');
    if (!$pipeline) {
        $pipeline = (string) Str::uuid();
        DB::table('pipelines')->insert(['id' => $pipeline, 'tenant_id' => $b->tenant->id, 'name' => 'Embudo B']);
    }
    DB::table('pipeline_stages')->insert(['id' => (string) Str::uuid(), 'pipeline_id' => $pipeline, 'name' => 'Etapa B']);
    $nuevoA = restCliente($a->tenant->id, 'Después');

    $antes = restFotos($b->tenant->id);

    appRole();
    $resultado = Restorer::restore($backup, $a->owner);
    superRole();

    expect($resultado['restored'])->toBeTrue()
        ->and(restFotos($b->tenant->id))->toBe($antes)
        ->and(DB::table('customers')->where('id', $nuevoA)->exists())->toBeFalse()
        ->and(DB::table('customers')->where('id', $restoA)->exists())->toBeTrue();
});

it('si algo falla a la mitad la empresa queda igual que antes y sin solo lectura', function () {
    $co = $this->company();
    $servicio = $this->servicePriced($co->tenant, 90, 'Masaje');
    $marisol = restCliente($co->tenant->id, 'Marisol');
    $backup = restRespaldar($co);

    restReescribir($backup, function (array $data) use ($servicio) {
        foreach ($data['tables']['services'] as $i => $fila) {
            if ($fila['id'] === $servicio->id) {
                $data['tables']['services'][$i]['category_id'] = (string) Str::uuid();
            }
        }

        return $data;
    });

    DB::table('customers')->where('id', $marisol)->delete();
    restCliente($co->tenant->id, 'Rosa');
    DB::table('services')->where('id', $servicio->id)->update(['name' => 'Masaje relajante']);
    $antes = restFotos($co->tenant->id);

    appRole();
    $resultado = Restorer::restore($backup, $co->owner);
    superRole();

    expect($resultado['restored'])->toBeFalse()
        ->and($resultado['error'])->toBe(Restorer::FAILED)
        ->and(restFotos($co->tenant->id))->toBe($antes)
        ->and(DB::table('tenants')->where('id', $co->tenant->id)->value('restoring_since'))->toBeNull()
        ->and(Restorer::pausedTenants())->toBe([])
        ->and(DB::table('backups')->where('id', $backup->id)->value('status'))->toBe('ready')
        ->and(DB::table('backups')->where('id', $backup->id)->value('error'))->toBe(Restorer::FAILED)
        ->and(DB::table('audit_events')->where('tenant_id', $co->tenant->id)->where('action', 'backup.restore_failed')->count())->toBe(1);
});

it('un respaldo que no se puede restaurar queda marcado y no cambia nada', function () {
    $co = $this->company();
    restCliente($co->tenant->id, 'Marisol');
    $backup = restRespaldar($co);

    restReescribir($backup, function (array $data) {
        foreach ($data['tables']['customers'] as $i => $fila) {
            unset($data['tables']['customers'][$i]['first_name']);
        }

        return $data;
    });

    $rosa = restCliente($co->tenant->id, 'Rosa');
    $resultado = Restorer::restore($backup, $co->owner);

    expect($resultado['restored'])->toBeFalse()
        ->and(DB::table('backups')->where('id', $backup->id)->value('status'))->toBe('incompatible')
        ->and(DB::table('customers')->where('id', $rosa)->exists())->toBeTrue()
        ->and(DB::table('tenants')->where('id', $co->tenant->id)->value('restoring_since'))->toBeNull()
        ->and(DB::table('backups')->where('tenant_id', $co->tenant->id)->where('kind', 'pre_restore')->count())->toBe(0);
});

it('el administrador que restaura conserva su cuenta y su sesión aunque no existiera en el respaldo; las demás se cierran', function () {
    $co = $this->company();
    $clienta = $this->customer($co->tenant, 'Lucía', 'Portal');
    $backup = restRespaldar($co);

    $admin = $this->staff($co, 'owner', null, 'Admin Nueva');
    $suya = $admin->createToken('panel')->accessToken->id;
    $otra = $co->owner->createToken('panel')->accessToken->id;
    $delPortal = $clienta->createToken('portal')->accessToken->id;

    Restorer::restore($backup, $admin);

    expect(User::find($admin->id))->not->toBeNull()
        ->and(DB::table('personal_access_tokens')->where('id', $suya)->exists())->toBeTrue()
        ->and(DB::table('personal_access_tokens')->where('id', $otra)->exists())->toBeFalse()
        ->and(DB::table('personal_access_tokens')->where('id', $delPortal)->exists())->toBeFalse();
});

it('los mensajes ya enviados no se vuelven a encolar y siguen ligados a su cliente', function () {
    $co = $this->company();
    $marisol = restCliente($co->tenant->id, 'Marisol');
    $backup = restRespaldar($co);

    $mensaje = (string) Str::uuid();
    DB::table('messages')->insert(['id' => $mensaje, 'tenant_id' => $co->tenant->id, 'customer_id' => $marisol, 'channel' => 'email', 'kind' => 'reminder', 'status' => 'sent', 'body' => 'Te esperamos mañana', 'dedupe_key' => 'recordatorio-1']);
    $totalAntes = DB::table('messages')->where('tenant_id', $co->tenant->id)->count();

    Restorer::restore($backup, $co->owner);

    expect(DB::table('messages')->where('tenant_id', $co->tenant->id)->count())->toBe($totalAntes)
        ->and(DB::table('messages')->where('id', $mensaje)->value('status'))->toBe('sent')
        ->and(DB::table('messages')->where('id', $mensaje)->value('customer_id'))->toBe($marisol)
        ->and(Messaging::due($co->tenant->id)->count())->toBe(0);
});

it('mientras se restaura, los mensajes de esa empresa quedan en pausa', function () {
    $co = $this->company();
    $mensaje = (string) Str::uuid();
    DB::table('messages')->insert(['id' => $mensaje, 'tenant_id' => $co->tenant->id, 'channel' => 'email', 'kind' => 'reminder', 'status' => 'queued', 'body' => 'Hola']);

    DB::table('tenants')->where('id', $co->tenant->id)->update(['restoring_since' => now()]);
    expect(Messaging::due($co->tenant->id)->count())->toBe(0);

    DB::table('tenants')->where('id', $co->tenant->id)->update(['restoring_since' => null]);
    expect(Messaging::due($co->tenant->id)->count())->toBe(1);
});

it('si el trabajo muere, la empresa sale de solo lectura y el respaldo vuelve a estar listo', function () {
    $co = $this->company();
    $backup = restRespaldar($co);
    DB::table('tenants')->where('id', $co->tenant->id)->update(['restoring_since' => now()]);

    (new RunRestore($backup->id, $co->tenant->id, $co->owner->id))->failed(new RuntimeException('Se acabó el tiempo'));

    expect(DB::table('tenants')->where('id', $co->tenant->id)->value('restoring_since'))->toBeNull()
        ->and(DB::table('backups')->where('id', $backup->id)->value('status'))->toBe('ready')
        ->and(DB::table('backups')->where('id', $backup->id)->value('error'))->toBe(Restorer::INTERRUPTED);
});

it('una restauración colgada por más de dos horas se limpia sola', function () {
    $co = $this->company();
    $backup = restRespaldar($co);
    DB::table('backups')->where('id', $backup->id)->update(['updated_at' => now()->subHours(3)]);
    DB::table('tenants')->where('id', $co->tenant->id)->update(['restoring_since' => now()->subHours(3)]);

    TenantBackups::sweep($co->tenant);

    expect(DB::table('tenants')->where('id', $co->tenant->id)->value('restoring_since'))->toBeNull()
        ->and(DB::table('backups')->where('id', $backup->id)->value('status'))->toBe('ready');
});

it('mientras se restaura no se puede pedir otro respaldo, salvo el «antes de restaurar» de esa misma restauración', function () {
    $co = $this->company();
    $backup = restRespaldar($co);

    expect(fn () => TenantBackups::request($co->tenant, $co->owner, 'manual', false))->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class)
        ->and(fn () => TenantBackups::request($co->tenant, $co->owner, 'pre_restore', false, (string) Str::uuid()))->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class)
        ->and(fn () => TenantBackups::request($co->tenant, $co->owner, 'pre_restore', false))->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class);

    expect(TenantBackups::request($co->tenant, $co->owner, 'pre_restore', false, $backup->id)->kind)->toBe('pre_restore');
});

it('el administrador restaura desde la pantalla y la empresa vuelve al respaldo', function () {
    $co = $this->company();
    $marisol = restCliente($co->tenant->id, 'Marisol');
    $backup = restRespaldar($co);
    DB::table('backups')->where('id', $backup->id)->update(['status' => 'ready']);
    DB::table('customers')->where('id', $marisol)->delete();

    $this->as($co->owner)->postJson("/api/backups/{$backup->id}/restore", ['confirm_name' => $co->tenant->name, 'password' => 'clave-de-prueba-123'])->assertStatus(202);

    expect(DB::table('customers')->where('id', $marisol)->exists())->toBeTrue()
        ->and(DB::table('backups')->where('id', $backup->id)->value('status'))->toBe('ready')
        ->and(Customer::withoutGlobalScopes()->find($marisol)?->first_name)->toBe('Marisol');
});

it('un respaldo con una fila de otra empresa o de un catálogo común no cambia nada y avisa', function () {
    $a = $this->company();
    $b = $this->company();
    $clienteB = restCliente($b->tenant->id, 'Beto');
    $global = (array) DB::table('statuses')->whereNull('tenant_id')->first();
    $backup = restRespaldar($a);

    restReescribir($backup, function (array $data) use ($clienteB, $global, $a) {
        $copia = $data['tables']['customers'][0] ?? null;
        $data['tables']['customers'][] = ['id' => $clienteB, 'tenant_id' => $a->tenant->id, 'code' => 'CLI-ROBO', 'first_name' => 'Robado', 'last_name' => 'De B'] + ($copia ?? []);

        return $data;
    });

    $antesA = restFotos($a->tenant->id);
    $antesB = restFotos($b->tenant->id);

    appRole();
    $resultado = Restorer::restore($backup, $a->owner);
    superRole();

    expect($resultado['restored'])->toBeFalse()
        ->and($resultado['error'])->toBe(Restorer::FAILED)
        ->and(restFotos($a->tenant->id))->toBe($antesA)
        ->and(restFotos($b->tenant->id))->toBe($antesB)
        ->and(DB::table('customers')->where('id', $clienteB)->value('tenant_id'))->toBe($b->tenant->id);

    DB::table('backups')->where('id', $backup->id)->update(['status' => 'restoring']);
    restReescribir($backup, function (array $data) use ($global, $a) {
        $data['tables']['customers'] = array_values(array_filter($data['tables']['customers'], fn ($fila) => $fila['code'] !== 'CLI-ROBO'));
        $data['tables']['statuses'][] = ['tenant_id' => $a->tenant->id, 'name' => 'Tomado'] + $global;

        return $data;
    });

    $otraVez = Backup::withoutGlobalScopes()->find($backup->id);
    appRole();
    $resultado = Restorer::restore($otraVez, $a->owner);
    superRole();

    expect($resultado['restored'])->toBeFalse()
        ->and(DB::table('statuses')->where('id', $global['id'])->value('tenant_id'))->toBeNull()
        ->and(DB::table('statuses')->where('id', $global['id'])->value('name'))->toBe($global['name'])
        ->and(restFotos($a->tenant->id))->toBe($antesA);
});

it('con la caja abierta en el respaldo, cerrarla, abrir otra y cobrar: se restaura y la caja queda como hoy', function () {
    $co = $this->company();
    $primera = $this->openCash($co);
    $servicio = $this->servicePriced($co->tenant, 118, 'Limpieza');
    $backup = restRespaldar($co);

    $this->as($co->owner)->postJson("/api/cash/sessions/{$primera['id']}/close", ['counted_amount' => 100])->assertOk();
    $segunda = $this->openCash($co);
    $venta = $this->sell($co, [['type' => 'service', 'id' => $servicio->id]]);
    $this->pay($co, $venta['id'], ['method' => 'cash', 'amount' => 118])->assertOk();

    appRole();
    $resultado = Restorer::restore($backup, $co->owner);
    superRole();

    expect($resultado['restored'])->toBeTrue()
        ->and(DB::table('cash_sessions')->where('id', $primera['id'])->value('status'))->toBe('closed')
        ->and(DB::table('cash_sessions')->where('id', $segunda['id'])->value('status'))->toBe('open')
        ->and(DB::table('payments')->where('sale_id', $venta['id'])->where('cash_session_id', $segunda['id'])->exists())->toBeTrue();
});

it('un link de pago vigente de una reserva hecha después del respaldo se conserva con su cita', function () {
    $co = $this->company();
    $servicio = $this->servicePriced($co->tenant, 80, 'Corte');
    $pro = $this->professional($co);
    $backup = restRespaldar($co);

    $rosa = restCliente($co->tenant->id, 'Rosa');
    $cita = restCita($this, $co, $rosa, $servicio, $pro);
    $link = (string) Str::uuid();
    DB::table('payment_links')->insert([
        'id' => $link, 'tenant_id' => $co->tenant->id, 'token' => Str::random(24), 'purpose' => 'deposit', 'status' => 'pending',
        'amount' => 20, 'currency' => 'PEN', 'description' => 'Adelanto de la cita', 'customer_id' => $rosa, 'appointment_id' => $cita,
        'provider' => 'simulated', 'expires_at' => now()->addHour(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $vencido = (string) Str::uuid();
    DB::table('payment_links')->insert([
        'id' => $vencido, 'tenant_id' => $co->tenant->id, 'token' => Str::random(24), 'purpose' => 'deposit', 'status' => 'pending',
        'amount' => 20, 'currency' => 'PEN', 'description' => 'Adelanto vencido', 'provider' => 'simulated',
        'expires_at' => now()->subHour(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    Restorer::restore($backup, $co->owner);

    expect(DB::table('payment_links')->where('id', $link)->value('status'))->toBe('pending')
        ->and(DB::table('appointments')->where('id', $cita)->exists())->toBeTrue()
        ->and(DB::table('customers')->where('id', $rosa)->exists())->toBeTrue()
        ->and(DB::table('payment_links')->where('id', $vencido)->exists())->toBeFalse();
});

it('mientras se restaura, el aviso de la pasarela y la reserva pública piden reintentar', function () {
    $co = $this->company();
    $slug = DB::table('tenants')->where('id', $co->tenant->id)->value('slug');
    DB::table('tenants')->where('id', $co->tenant->id)->update(['restoring_since' => now()]);

    try {
        \App\Support\PaymentLinks::handle('simulated', ['event_id' => 'ev-1', 'type' => 'payment.approved', 'reference' => 'x'], $co->tenant->id);
        $codigo = null;
    } catch (Illuminate\Http\Exceptions\HttpResponseException $e) {
        $codigo = $e->getResponse()->getStatusCode();
        $cabecera = $e->getResponse()->headers->get('Retry-After');
    }

    expect($codigo)->toBe(503)->and($cabecera)->toBe('120')
        ->and(DB::table('payment_events')->where('event_id', 'ev-1')->exists())->toBeFalse();

    $this->postJson("/api/public/booking/{$slug}/appointments", [])->assertStatus(503)->assertJsonPath('code', 'TENANT_RESTORING');
});

it('una solo lectura de más de dos horas ya no bloquea a la empresa', function () {
    $co = $this->company();
    DB::table('tenants')->where('id', $co->tenant->id)->update(['restoring_since' => now()->subHours(3)]);

    $this->as($co->owner)->postJson('/api/customers', ['first_name' => 'Ana'])->assertStatus(422);
    expect(Restorer::pausedTenants())->toBe([]);
});

it('si no se puede leer el archivo, el respaldo vuelve a estar listo y no se marca como versión anterior', function () {
    $co = $this->company();
    $backup = restRespaldar($co);
    Files::disk()->put($backup->path, 'contenido dañado');

    $resultado = Restorer::restore($backup, $co->owner);

    expect($resultado['restored'])->toBeFalse()
        ->and($resultado['error'])->toBe(Restorer::READ_FAILED)
        ->and(DB::table('backups')->where('id', $backup->id)->value('status'))->toBe('ready')
        ->and(DB::table('tenants')->where('id', $co->tenant->id)->value('restoring_since'))->toBeNull();
});

it('con una empresa en restauración, la revisión de pagos en línea sigue con las demás empresas', function () {
    $a = $this->company();
    $b = $this->company();
    $links = [];

    foreach ([$a, $b] as $co) {
        $id = (string) Str::uuid();
        DB::table('payment_links')->insert([
            'id' => $id, 'tenant_id' => $co->tenant->id, 'token' => Str::random(24), 'purpose' => 'deposit', 'status' => 'pending',
            'amount' => 20, 'currency' => 'PEN', 'description' => 'Adelanto', 'provider' => 'mercadopago', 'external_id' => 'ext-' . Str::random(8),
            'expires_at' => now()->addHour(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $links[] = $id;
    }

    DB::table('tenants')->where('id', $a->tenant->id)->update(['restoring_since' => now()]);

    $this->artisan('billing:sync')->assertExitCode(0);

    expect(DB::table('payment_links')->where('id', $links[0])->value('checked_at'))->toBeNull()
        ->and(DB::table('payment_links')->where('id', $links[1])->value('checked_at'))->not->toBeNull();
});
