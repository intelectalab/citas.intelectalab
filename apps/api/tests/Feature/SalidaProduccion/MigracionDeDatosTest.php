<?php

use App\Support\CustomerCredit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->co = $this->company();
});

function migracionCsv(string $content, string $name = 'datos.csv'): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'mig');
    file_put_contents($path, $content);

    return new UploadedFile($path, $name, 'text/csv', null, true);
}

function migrar($test, string $kind, string $csv, string $mode = 'skip')
{
    return $test->postJson("/api/data-migration/{$kind}", ['file' => migracionCsv($csv), 'mode' => $mode]);
}

it('da la plantilla de cada tipo y rechaza un tipo que no existe', function () {
    $this->as($this->co->owner);

    foreach (['services', 'professionals', 'appointments', 'balances'] as $kind) {
        $this->getJson("/api/data-migration/{$kind}/template")->assertOk()->assertJsonStructure(['columns' => [['header', 'example']], 'notes']);
    }

    $this->getJson('/api/data-migration/sueldos/template')->assertNotFound();
    $this->as($this->staff($this->co, 'reception'))->getJson('/api/data-migration')->assertForbidden();
});

it('migra servicios con informe, sin duplicar al repetir y actualizando si se pide', function () {
    $this->as($this->co->owner);
    $csv = "Código anterior,Nombre,Duración (minutos),Precio,Categoría,Reserva en línea\n"
        . "S-1,Peeling migrado,50,95.50,Faciales migrados,Sí\n"
        . "S-2,Masaje migrado,60,\"120,00\",,No\n"
        . "S-3,,30,10,,\n"
        . "S-4,Sin precio,30,abc,,\n";

    $preview = $this->postJson('/api/data-migration/services/preview', ['file' => migracionCsv($csv)])->assertOk()->json();
    expect($preview['counts'])->toBe(['create' => 2, 'update' => 0, 'skip' => 0, 'error' => 2]);

    $res = migrar($this, 'services', $csv)->assertOk()->json('result');
    expect($res['created'])->toBe(2)->and(count($res['rejected']))->toBe(2)
        ->and($res['rejected'][0]['reason'])->toContain('nombre');

    $peeling = DB::table('services')->where('tenant_id', $this->co->tenant->id)->where('name', 'Peeling migrado')->first();
    expect((float) $peeling->price)->toBe(95.5)->and($peeling->duration_minutes)->toBe(50)
        ->and(DB::table('service_categories')->where('id', $peeling->category_id)->value('name'))->toBe('Faciales migrados');
    expect((bool) DB::table('services')->where('tenant_id', $this->co->tenant->id)->where('name', 'Masaje migrado')->value('online_booking'))->toBeFalse();

    $again = migrar($this, 'services', $csv)->assertStatus(422);
    expect(DB::table('services')->where('tenant_id', $this->co->tenant->id)->where('name', 'Peeling migrado')->count())->toBe(1);

    migrar($this, 'services', "Código anterior,Nombre,Duración (minutos),Precio\nS-1,Peeling migrado,50,110\n", 'update')->assertOk()->assertJsonPath('result.updated', 1);
    expect((float) DB::table('services')->where('id', $peeling->id)->value('price'))->toBe(110.0);

    $history = $this->getJson('/api/data-migration')->assertOk()->json('history');
    expect($history[0]['kind'])->toBe('services')->and($history[1]['rejected'])->toBe(2)
        ->and($history[1]['details'][0]['row'])->toBe(4);
    expect(DB::table('audit_events')->where('tenant_id', $this->co->tenant->id)->where('action', 'data.migrated')->count())->toBe(2);
});

it('migra profesionales enlazando sus servicios y reconoce a los que ya están', function () {
    $this->as($this->co->owner);
    $servicio = $this->service($this->co->tenant);
    $csv = "Nombre,Número de documento,Celular,Colegiatura,Servicios que atiende\n"
        . "Lucía Migrada,41234567,987111222,CMP 1,{$servicio->name}\n"
        . "Pedro Migrado,,,,Servicio que no existe\n";

    $res = migrar($this, 'professionals', $csv)->assertOk()->json('result');
    expect($res['created'])->toBe(1)->and($res['rejected'][0]['reason'])->toContain('Servicio que no existe');

    $lucia = DB::table('professionals')->where('tenant_id', $this->co->tenant->id)->where('display_name', 'Lucía Migrada')->first();
    expect($lucia->phone)->toBe('+51987111222')->and($lucia->user_id)->toBeNull()
        ->and(DB::table('service_professionals')->where('professional_id', $lucia->id)->where('service_id', $servicio->id)->exists())->toBeTrue();

    $preview = $this->postJson('/api/data-migration/professionals/preview', ['file' => migracionCsv("Nombre,Número de documento\nLucía M.,41234567\n")])->json();
    expect($preview['counts']['skip'])->toBe(1);
});

it('migra citas pasadas como historial y futuras como confirmadas, sin duplicar ni chocar', function () {
    $this->as($this->co->owner);
    $servicio = $this->service($this->co->tenant);
    $pro = $this->professional($this->co, 'Rita Migrada');
    $clienta = $this->customer($this->co->tenant, 'Olga', 'Migrada');
    DB::table('customers')->where('id', $clienta->id)->update(['document_number' => '70112233']);
    $futuro = now($this->co->tenant->zone())->addDays(5)->format('d/m/Y');
    $pasado = now($this->co->tenant->zone())->subDays(40)->format('d/m/Y');

    $csv = "Código anterior,Fecha,Hora,Cliente (documento / celular / correo),Servicio,Profesional,Estado,Precio\n"
        . "C-1,{$pasado},10:00,70112233,{$servicio->name},Rita Migrada,,\n"
        . "C-2,{$futuro},11:00,{$clienta->email},{$servicio->name},Rita Migrada,,55\n"
        . "C-3,{$futuro},11:00,70112233,{$servicio->name},Rita Migrada,Confirmada,\n"
        . "C-4,{$futuro},12:00,99999999,{$servicio->name},Rita Migrada,,\n"
        . "C-5,{$futuro},15:00,70112233,{$servicio->name},Rita Migrada,Atendida,\n";

    $res = migrar($this, 'appointments', $csv)->assertOk()->json('result');
    expect($res['created'])->toBe(2);
    $motivos = collect($res['rejected'])->keyBy('row');
    expect($motivos[4]['reason'])->toContain('Choca')
        ->and($motivos[5]['reason'])->toContain('No encontramos al cliente')
        ->and($motivos[6]['reason'])->toContain('futura');

    $citas = DB::table('appointments')->where('tenant_id', $this->co->tenant->id)->where('customer_id', $clienta->id)->orderBy('starts_at')->get();
    expect($citas->pluck('status')->all())->toBe(['completed', 'confirmed'])
        ->and($citas[0]->source)->toBe('import')
        ->and((float) $citas[1]->price)->toBe(55.0)
        ->and($citas[0]->notes)->toContain('C-1');

    migrar($this, 'appointments', $csv)->assertStatus(422);
    expect(DB::table('appointments')->where('customer_id', $clienta->id)->count())->toBe(2);
});

it('migra saldo a favor y puntos una sola vez por cliente', function () {
    $this->as($this->co->owner);
    $clienta = $this->customer($this->co->tenant, 'Nora', 'Saldo');
    DB::table('customers')->where('id', $clienta->id)->update(['phone' => '+51987000111']);
    $csv = "Cliente (documento / celular / correo),Saldo a favor,Puntos\n987000111,45.50,120\n{$clienta->email},10,\nnadie@correo.test,5,\n";

    $res = migrar($this, 'balances', $csv)->assertOk()->json('result');
    expect($res['created'])->toBe(1)->and(count($res['rejected']))->toBe(2);

    expect(CustomerCredit::balance($this->co->tenant->id, $clienta->id))->toBe(45.5)
        ->and((int) DB::table('loyalty_transactions')->where('customer_id', $clienta->id)->sum('points'))->toBe(120);

    migrar($this, 'balances', "Cliente (documento / celular / correo),Saldo a favor\n987000111,45.50\n")->assertStatus(422);
    expect(CustomerCredit::balance($this->co->tenant->id, $clienta->id))->toBe(45.5);
});

it('la importación de clientes también queda en el historial de migración', function () {
    $this->as($this->co->owner);
    $this->postJson('/api/customers/import', ['file' => migracionCsv("Nombres,Apellidos,Celular\nAna,Uno,987123001\n,SinNombre,\n", 'clientes.csv')])->assertOk();

    $history = $this->getJson('/api/data-migration')->json('history');
    expect($history[0]['kind'])->toBe('customers')->and($history[0]['label'])->toBe('Clientes')
        ->and($history[0]['created'])->toBe(1)->and($history[0]['rejected'])->toBe(1);
});

it('no ve ni reutiliza las claves de migración de otra empresa', function () {
    $otra = $this->company();
    $this->as($otra->owner);
    migrar($this, 'services', "Código anterior,Nombre,Duración (minutos),Precio\nS-9,Servicio de la otra,30,20\n")->assertOk();

    $this->as($this->co->owner);
    expect($this->getJson('/api/data-migration')->json('history'))->toBe([]);
    migrar($this, 'services', "Código anterior,Nombre,Duración (minutos),Precio\nS-9,Servicio propio,30,20\n")->assertOk()->assertJsonPath('result.created', 1);
});
