<?php

use App\Support\ReportBuilder;
use App\Support\ReportFiles;
use App\Support\ReportQuery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

const COLUMNAS = ['sales', 'completed', 'ticket', 'no_show', 'no_show_rate', 'customers', 'new_customers', 'commission'];

beforeEach(function () {
    Storage::fake('local');
    $this->co = $this->company(['modules_off' => [], 'rules' => ['pos.partial_payments' => true]]);
    $this->corte = $this->servicePriced($this->co->tenant, 100, 'Corte');
    $this->tinte = $this->servicePriced($this->co->tenant, 50, 'Tinte');
    $this->ana = $this->professional($this->co, 'Ana Reporte', 10);
    $this->beto = $this->professional($this->co, 'Beto Reporte', 20);
    $this->lucia = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    $this->maria = $this->customer($this->co->tenant, 'María', 'Quispe');
    $this->openCash($this->co);

    $this->cita = function (object $cliente, object $servicio, object $pro, string $estado, int $dias, string $hora = '10:00', array $mas = []) {
        $inicio = now('America/Lima')->subDays($dias)->setTimeFromTimeString($hora)->utc();
        $id = (string) Str::uuid();
        DB::table('appointments')->insert($mas + [
            'id' => $id, 'tenant_id' => $this->co->tenant->id, 'code' => 'C-' . Str::upper(Str::random(8)), 'branch_id' => $this->co->branch->id,
            'customer_id' => $cliente->id, 'service_id' => $servicio->id, 'professional_id' => $pro->id, 'status' => $estado, 'price' => $servicio->price ?? 100,
            'starts_at' => $inicio, 'ends_at' => $inicio->copy()->addMinutes(30), 'created_at' => $inicio, 'updated_at' => $inicio,
        ]);

        return $id;
    };

    $this->vender = function (array $lineas, array $pagos, ?object $cliente = null) {
        $venta = $this->sell($this->co, array_map(fn ($l) => ['type' => 'service', 'id' => $l[0]->id, 'quantity' => 1, 'professional_id' => $l[1]->id], $lineas), ['customer_id' => ($cliente ?? $this->lucia)->id]);
        foreach ($pagos as $medio => $monto) {
            $this->pay($this->co, $venta['id'], ['method' => $medio, 'amount' => $monto])->assertOk();
        }

        return $venta['id'];
    };

    $this->pedir = fn (array $consulta, $quien = null) => $this->as($quien ?? $this->co->owner)->postJson('/api/reports/query', $consulta + ['group' => 'day', 'metrics' => ['sales'], 'period' => '30']);
    $this->pestana = fn (string $tab, array $mas = []) => $this->as($this->co->owner)->getJson('/api/reports?' . http_build_query(['tab' => $tab, 'period' => '30'] + $mas))->assertOk()->json('data');

    $this->escenario = function () {
        ($this->cita)($this->lucia, $this->corte, $this->ana, 'completed', 20);
        ($this->cita)($this->lucia, $this->corte, $this->ana, 'completed', 5, '11:00');
        ($this->cita)($this->maria, $this->tinte, $this->beto, 'completed', 5, '16:00', ['source' => 'online', 'channel' => 'instagram']);
        ($this->cita)($this->maria, $this->tinte, $this->beto, 'no_show', 3, '16:00');
        ($this->cita)($this->maria, $this->tinte, $this->beto, 'cancelled', 2, '18:00');
        ($this->vender)([[$this->corte, $this->ana], [$this->tinte, $this->beto]], ['cash' => 50, 'yape' => 100]);
        $devuelta = ($this->vender)([[$this->tinte, $this->beto]], ['cash' => 50], $this->maria);
        $this->as($this->co->owner)->postJson("/api/sales/{$devuelta}/refunds", ['amount' => 20, 'method' => 'cash', 'reason' => 'Prueba de devolución'])->assertSuccessful();
        ($this->vender)([[$this->corte, $this->ana]], ['cash' => 100]);
    };
});

function filas(array $res): array
{
    return collect($res['rows'])->mapWithKeys(fn ($f) => [$f['label'] => $f['values']])->all();
}

function hojaArmada(string $contenido, int $hoja): string
{
    $tmp = tempnam(sys_get_temp_dir(), 'rep');
    file_put_contents($tmp, $contenido);
    $zip = new ZipArchive();
    $zip->open($tmp);
    $xml = (string) $zip->getFromName("xl/worksheets/sheet{$hoja}.xml");
    $zip->close();
    @unlink($tmp);

    return $xml;
}

function csvDe(string $id): array
{
    $texto = Storage::disk('local')->get(DB::table('data_exports')->where('id', $id)->value('file_path'));

    return array_map(fn ($l) => str_getcsv($l, ';', '"', ''), explode("\r\n", trim(substr($texto, 3))));
}

it('ventas, atendidas, ticket, faltas y comisión coinciden con las pestañas de siempre', function () {
    ($this->escenario)();
    $ventas = ($this->pestana)('sales')['summary'];
    $citas = ($this->pestana)('appointments')['summary'];
    $clientes = ($this->pestana)('customers')['summary'];
    $equipo = collect(($this->pestana)('pros')['rows'])->keyBy('id');
    $servicios = collect(($this->pestana)('catalog')['services'])->keyBy('id');

    foreach (ReportQuery::GROUPS as $grupo) {
        Cache::flush();
        $res = ($this->pedir)(['group' => $grupo, 'metrics' => COLUMNAS])->assertOk()->json();
        expect((float) $res['totals']['sales'])->toBe((float) $ventas['income'], $grupo)
            ->and((float) $res['totals']['ticket'])->toBe((float) $ventas['ticket'])
            ->and((int) $res['totals']['completed'])->toBe($citas['completed'])
            ->and((int) $res['totals']['no_show_rate'])->toBe($citas['no_show'])
            ->and((int) $res['totals']['customers'])->toBe($clientes['attended'])
            ->and(round(array_sum(array_map(fn ($f) => (float) $f['values']['sales'], $res['rows'])), 2))->toBe((float) $ventas['income'], $grupo);
    }

    foreach (($this->pedir)(['group' => 'professional', 'metrics' => COLUMNAS])->json('rows') as $fila) {
        if ($fila['key'] === 'none') {
            continue;
        }
        expect((float) $fila['values']['sales'])->toBe((float) $equipo[$fila['key']]['collected'])
            ->and((int) $fila['values']['completed'])->toBe($equipo[$fila['key']]['completed'])
            ->and((int) $fila['values']['no_show'])->toBe($equipo[$fila['key']]['no_show'])
            ->and((float) $fila['values']['commission'])->toBe((float) $equipo[$fila['key']]['commissions']);
    }

    foreach (($this->pedir)(['group' => 'service', 'metrics' => ['sales', 'completed']])->json('rows') as $fila) {
        expect((float) $fila['values']['sales'])->toBe((float) $servicios[$fila['key']]['collected'])
            ->and((int) $fila['values']['completed'])->toBe($servicios[$fila['key']]['quantity']);
    }

    $dias = collect(($this->pestana)('sales')['detail']['by_day'])->pluck('value', 'day');
    foreach (($this->pedir)(['group' => 'day'])->json('chart') as $punto) {
        expect((float) $punto['value'])->toBe((float) $dias[$punto['key']]);
    }
});

it('coincide también al elegir una sede', function () {
    ($this->escenario)();
    $otra = $this->branch($this->co);
    ($this->cita)($this->lucia, $this->corte, $this->ana, 'completed', 4, '09:00', ['branch_id' => $otra->id]);

    foreach ([$otra->id, $this->co->branch->id] as $sede) {
        $res = ($this->pedir)(['metrics' => ['sales', 'completed'], 'filters' => ['branch_id' => $sede]])->assertOk()->json('totals');
        expect((float) $res['sales'])->toBe((float) ($this->pestana)('sales', ['branch_id' => $sede])['summary']['income'])
            ->and((int) $res['completed'])->toBe(($this->pestana)('appointments', ['branch_id' => $sede])['summary']['completed']);
    }
});

it('reparte el pago mixto por medio y no suma dos veces a la misma persona', function () {
    ($this->escenario)();
    $medios = filas(($this->pedir)(['group' => 'payment'])->json());
    expect($medios['Efectivo']['sales'])->toBe('180.00')->and($medios['Yape']['sales'])->toBe('100.00');

    $dias = ($this->pedir)(['group' => 'day', 'metrics' => ['customers']])->json();
    expect(array_sum(array_map(fn ($f) => (int) $f['values']['customers'], $dias['rows'])))->toBe(3)->and($dias['totals']['customers'])->toBe('2');
});

it('cuenta como nuevo a quien tuvo su primera cita atendida en el periodo', function () {
    ($this->cita)($this->lucia, $this->corte, $this->ana, 'completed', 60);
    ($this->cita)($this->lucia, $this->corte, $this->ana, 'completed', 5);
    ($this->cita)($this->maria, $this->corte, $this->ana, 'no_show', 40);
    ($this->cita)($this->maria, $this->corte, $this->ana, 'completed', 5, '12:00');
    ($this->cita)($this->maria, $this->corte, $this->ana, 'completed', 2, '12:00');

    expect(($this->pedir)(['metrics' => ['customers', 'new_customers']])->json('totals'))->toBe(['customers' => '2', 'new_customers' => '1']);
});

it('sin ventas el ticket promedio queda sin dato y no en cero', function () {
    expect(($this->pedir)(['metrics' => ['sales', 'ticket']])->assertOk()->json('totals'))->toBe(['sales' => '0.00', 'ticket' => null]);
});

it('compara con el periodo anterior de igual duración', function () {
    ($this->cita)($this->lucia, $this->corte, $this->ana, 'completed', 3);
    ($this->cita)($this->lucia, $this->corte, $this->ana, 'completed', 9);
    ($this->cita)($this->maria, $this->corte, $this->ana, 'completed', 10);

    $res = ($this->pedir)(['metrics' => ['completed'], 'period' => '7', 'compare' => true])->json();
    expect($res['totals']['completed'])->toBe('1')->and($res['previous']['completed'])->toBe('2');
});

it('la suma del detalle exportado es igual al total de la pantalla', function (string $formato) {
    ($this->escenario)();
    $consulta = ['group' => 'service', 'metrics' => ['sales', 'completed', 'commission'], 'period' => '30'];
    $total = ($this->pedir)($consulta)->json('totals');
    $id = $this->as($this->co->owner)->postJson('/api/reports/export', ['query' => $consulta, 'kind' => 'detail', 'format' => $formato])->assertCreated()->json('export.id');
    expect(DB::table('data_exports')->where('id', $id)->value('status'))->toBe('ready');

    if ($formato === 'xlsx') {
        expect(hojaArmada(Storage::disk('local')->get(DB::table('data_exports')->where('id', $id)->value('file_path')), 1))->toContain('<v>' . (float) $total['sales'] . '</v>');

        return;
    }

    $lineas = collect(csvDe($id));
    $datos = $lineas->filter(fn ($l) => in_array($l[0], ['Cita', 'Cobro', 'Devolución', 'Comisión'], true) && count($l) === 12);
    expect(round($datos->sum(fn ($l) => (float) $l[10]), 2))->toBe((float) $total['sales'])
        ->and(round($datos->sum(fn ($l) => (float) $l[11]), 2))->toBe((float) $total['commission'])
        ->and($datos->where('0', 'Cita')->where('9', 'Atendida')->count())->toBe((int) $total['completed'])
        ->and((float) $lineas->last()[10])->toBe((float) $total['sales']);
})->with(['csv', 'xlsx']);

it('los céntimos repartidos entre servicios suman siempre lo cobrado', function () {
    $tercero = $this->servicePriced($this->co->tenant, 33.33, 'Lavado');
    ($this->vender)([[$this->corte, $this->ana], [$this->tinte, $this->beto], [$tercero, $this->ana]], ['cash' => 61.11, 'yape' => 22.23]);
    foreach (['service', 'professional', 'channel'] as $grupo) {
        $res = ($this->pedir)(['group' => $grupo])->json();
        expect(round(array_sum(array_map(fn ($f) => (float) $f['values']['sales'], $res['rows'])), 2))->toBe(83.34);
    }
});

it('quien solo ve lo suyo recibe lo suyo aunque pida a otra persona', function () {
    ($this->escenario)();
    $consulta = ['group' => 'professional', 'metrics' => ['sales', 'completed', 'commission'], 'filters' => ['professional_id' => $this->beto->id]];
    $res = ($this->pedir)($consulta, $this->ana->user)->assertOk()->json();

    expect(array_column($res['rows'], 'key'))->toBe([$this->ana->id])
        ->and($res['query']['filters']['professional_id'])->toBe($this->ana->id)
        ->and($res['totals']['completed'])->toBe('2')
        ->and((float) $res['totals']['sales'])->toBe(200.0);

    $detalle = $this->as($this->ana->user)->postJson('/api/reports/query/rows', ['query' => ['group' => 'professional', 'metrics' => ['sales'], 'period' => '30', 'filters' => ['professional_id' => $this->beto->id]], 'key' => $this->beto->id])->assertOk()->json();
    expect($detalle['items'])->toBe([]);

    $opciones = $this->as($this->ana->user)->getJson('/api/reports?tab=build')->assertOk()->json('data.builder');
    expect(array_column($opciones['professionals'], 'value'))->toBe([$this->ana->id])->and($opciones['can_schedule'])->toBeFalse();
});

it('quien trabaja en una sede no ve las demás aunque pida otra', function () {
    $otra = $this->branch($this->co);
    ($this->cita)($this->lucia, $this->corte, $this->ana, 'completed', 4, '09:00', ['branch_id' => $otra->id]);
    ($this->cita)($this->lucia, $this->corte, $this->ana, 'completed', 4);
    $persona = $this->staff($this->co, 'manager');
    DB::table('roles')->where('tenant_id', $this->co->tenant->id)->where('slug', 'manager')->update(['scope' => 'branch', 'permissions_seeded_at' => now()]);

    $res = ($this->pedir)(['metrics' => ['completed'], 'filters' => ['branch_id' => $otra->id]], $persona)->assertOk()->json();
    expect($res['totals']['completed'])->toBe('1')->and($res['query']['filters']['branch_id'])->toBe($this->co->branch->id);
});

it('sin permiso de montos no llegan los importes y sin permiso de reportes no se entra', function () {
    ($this->escenario)();
    $gerente = $this->staff($this->co, 'manager');
    DB::table('user_permissions')->insert([
        'tenant_id' => $this->co->tenant->id, 'user_id' => $gerente->id, 'granted' => false,
        'permission_id' => DB::table('permissions')->where('name', 'reports.money')->value('id'),
    ]);

    expect(array_keys(($this->pedir)(['metrics' => ['sales', 'completed', 'commission']], $gerente)->assertOk()->json('totals')))->toBe(['completed']);
    ($this->pedir)(['metrics' => ['sales']], $gerente)->assertForbidden();
    $nadie = $this->staff($this->co, 'manager');
    foreach (['reports.view', 'reports.own'] as $permiso) {
        DB::table('user_permissions')->insert(['tenant_id' => $this->co->tenant->id, 'user_id' => $nadie->id, 'granted' => false, 'permission_id' => DB::table('permissions')->where('name', $permiso)->value('id')]);
    }
    ($this->pedir)([], $nadie)->assertForbidden();
});

it('lo que no está en la lista responde 422', function (array $mal) {
    ($this->pedir)($mal)->assertStatus(422);
})->with([
    'agrupación' => [['group' => 'phone']],
    'agrupación con SQL' => [['group' => "day'; drop table sales; --"]],
    'agrupación que no es texto' => [['group' => ['day']]],
    'columna' => [['metrics' => ['profit']]],
    'columna que no es texto' => [['metrics' => [['sales']]]],
    'sin columnas' => [['metrics' => []]],
    'filtro' => [['filters' => ['customer_phone' => '999']]],
    'filtro que no es lista' => [['filters' => 'x']],
    'valor de filtro' => [['filters' => ['channel' => 'fax']]],
    'valor que no es id' => [['filters' => ['service_id' => "1' or '1'='1"]]],
    'estado' => [['filters' => ['status' => 'borrada']]],
    'orden' => [['sort' => 'random()']],
    'periodo' => [['period' => '9999']],
    'fecha' => [['period' => 'custom', 'from' => '2026-02-31', 'to' => '2026-03-01']],
    'más de un año' => [['period' => 'custom', 'from' => '2024-01-01', 'to' => '2026-01-01']],
    'página' => [['page' => 0]],
    'dato de más' => [['raw' => 'select 1']],
]);

it('la clave de la fila también se revisa y el cursor inventado no pasa', function () {
    $query = ['group' => 'day', 'metrics' => ['completed'], 'period' => '30'];
    $this->as($this->co->owner)->postJson('/api/reports/query/rows', ['query' => $query, 'key' => "x' or 1=1"])->assertStatus(422);
    $this->as($this->co->owner)->postJson('/api/reports/query/rows', ['query' => $query, 'key' => now()->toDateString(), 'cursor' => 'abc'])->assertStatus(422);
});

it('una fila abre las citas o los cobros que la forman, por partes y con enlace', function () {
    foreach (range(1, 53) as $n) {
        ($this->cita)($this->lucia, $this->corte, $this->ana, 'completed', 5, sprintf('%02d:%02d', intdiv($n, 3), $n % 3 * 20), ['ends_at' => now('America/Lima')->subDays(5)->setTime(intdiv($n, 3), $n % 3 * 20 + 10)->utc()]);
    }
    $dia = now('America/Lima')->subDays(5)->toDateString();
    $pide = fn (?string $cursor) => $this->as($this->co->owner)->postJson('/api/reports/query/rows', ['query' => ['group' => 'day', 'metrics' => ['completed'], 'period' => '30'], 'key' => $dia, 'cursor' => $cursor])->assertOk()->json();
    $una = $pide(null);
    $dos = $pide($una['next_cursor']);

    expect($una['summary']['count'])->toBe(53)->and($una['items'])->toHaveCount(50)->and($dos['items'])->toHaveCount(3)->and($dos['next_cursor'])->toBeNull()
        ->and(count(array_unique(array_column([...$una['items'], ...$dos['items']], 'id'))))->toBe(53)
        ->and($una['items'][0]['href'])->toBe('/agenda?cita=' . $una['items'][0]['id'])
        ->and($una['items'][0]['customer'])->toBe('Lucía Paredes');

    $venta = ($this->vender)([[$this->corte, $this->ana]], ['cash' => 100]);
    $cobros = $this->as($this->co->owner)->postJson('/api/reports/query/rows', ['query' => ['group' => 'payment', 'metrics' => ['sales'], 'period' => '30'], 'key' => 'cash'])->assertOk()->json();
    expect($cobros['items'][0]['href'])->toBe("/sales?venta={$venta}")->and($cobros['summary']['amount'])->toBe('100.00');
});

it('un cliente llamado =1+1 sale como texto en CSV y en Excel', function () {
    $raro = $this->customer($this->co->tenant, '=1+1', '');
    ($this->cita)($raro, $this->corte, $this->ana, 'completed', 2);
    $consulta = ['group' => 'customer', 'metrics' => ['completed'], 'period' => '30'];
    $baja = fn (string $tipo, string $formato) => $this->as($this->co->owner)->postJson('/api/reports/export', ['query' => $consulta, 'kind' => $tipo, 'format' => $formato])->assertCreated()->json('export.id');

    $texto = Storage::disk('local')->get(DB::table('data_exports')->where('id', $baja('summary', 'csv'))->value('file_path'));
    expect(str_starts_with($texto, "\xEF\xBB\xBF"))->toBeTrue()->and($texto)->toContain("\r\n'=1+1;1\r\n")->toContain('Periodo;')->toContain('Preparado para;');
    expect(collect(csvDe($baja('detail', 'csv')))->flatten()->contains("'=1+1"))->toBeTrue();
    expect(hojaArmada(Storage::disk('local')->get(DB::table('data_exports')->where('id', $baja('summary', 'xlsx'))->value('file_path')), 1))
        ->toContain('t="inlineStr"><is><t xml:space="preserve">=1+1')->not->toContain('<f>');
    expect(Storage::disk('local')->get(DB::table('data_exports')->where('id', $baja('summary', 'pdf'))->value('file_path')))->toStartWith('%PDF');
});

it('protege todo texto que Excel tomaría como fórmula y deja los números como números', function () {
    foreach (['=1', '+51', '-3', '@x', "\t=1", ' =1'] as $texto) {
        expect(ReportFiles::safeText($texto))->toStartWith("'");
    }
    expect(ReportFiles::safeText('Ana-María'))->toBe('Ana-María')
        ->and(ReportFiles::csv([['Empresa', 'X']], ['headers' => ['a', 'b'], 'rows' => [['q;"z', -12.5]], 'totals' => ['Total', null]]))->toContain('"q;""z";-12.50');
});

it('el detalle no se da en PDF y un reporte grande va a la cola', function () {
    $query = ['group' => 'day', 'metrics' => ['completed'], 'period' => '30'];
    ($this->cita)($this->lucia, $this->corte, $this->ana, 'completed', 2);
    $this->as($this->co->owner)->postJson('/api/reports/export', ['query' => $query, 'kind' => 'detail', 'format' => 'pdf'])->assertStatus(422);
    config(['reports.queue_after' => 0]);
    $res = $this->as($this->co->owner)->postJson('/api/reports/export', ['query' => $query, 'kind' => 'detail', 'format' => 'csv'])->assertStatus(202)->json();
    expect(DB::table('user_notifications')->where('entity_id', $res['export']['id'])->where('type', 'report.export_ready')->exists())->toBeTrue();
    config(['reports.max_rows' => 0]);
    $this->as($this->co->owner)->postJson('/api/reports/export', ['query' => $query])->assertStatus(422);
});

it('descargar pide permiso y sin exportar clientes no salen los nombres', function () {
    ($this->cita)($this->lucia, $this->corte, $this->ana, 'completed', 2);
    $query = ['group' => 'customer', 'metrics' => ['completed'], 'period' => '30'];
    $this->as($this->ana->user)->postJson('/api/reports/export', ['query' => $query])->assertForbidden();

    $gerente = $this->staff($this->co, 'manager');
    foreach (['data.export' => true, 'customers.export' => false, 'reports.view' => true] as $permiso => $si) {
        DB::table('user_permissions')->insert(['tenant_id' => $this->co->tenant->id, 'user_id' => $gerente->id, 'granted' => $si, 'permission_id' => DB::table('permissions')->where('name', $permiso)->value('id')]);
    }
    $id = $this->as($gerente)->postJson('/api/reports/export', ['query' => $query, 'format' => 'csv'])->assertCreated()->json('export.id');
    expect(collect(csvDe($id))->flatten()->contains('Lucía Paredes'))->toBeFalse()->and(collect(csvDe($id))->flatten()->contains($this->lucia->code))->toBeTrue();
});

it('sin Analítica avanzada solo salen los reportes listos de ventas y citas', function () {
    $basica = $this->company(['modules_off' => ['reports_adv']]);
    $pide = fn (array $q) => $this->as($basica->owner)->postJson('/api/reports/query', $q + ['period' => '30']);

    foreach (ReportBuilder::PRESETS as $listo) {
        $pide(['group' => $listo['group'], 'metrics' => $listo['metrics']])->assertStatus($listo['free'] ? 200 : 403);
    }
    $pide(['group' => 'day', 'metrics' => ['sales'], 'filters' => ['channel' => 'instagram']])->assertForbidden();
    expect($pide(['group' => 'day', 'metrics' => ['sales'], 'compare' => true])->assertOk()->json('previous'))->toBeNull();
    $this->as($basica->owner)->getJson('/api/reports/saved')->assertForbidden();
    $this->as($basica->owner)->postJson('/api/reports/export', ['query' => ['group' => 'service', 'metrics' => ['sales'], 'period' => '30']])->assertForbidden();
});

it('no se cruza con otra empresa', function () {
    ($this->escenario)();
    $otra = $this->company(['modules_off' => []]);
    foreach (ReportQuery::GROUPS as $grupo) {
        expect(($this->pedir)(['group' => $grupo, 'metrics' => COLUMNAS], $otra->owner)->assertOk()->json('rows'))->toBe([]);
    }
    expect(($this->pedir)(['group' => 'service', 'filters' => ['service_id' => $this->corte->id]], $otra->owner)->json('totals.sales'))->toBe('0.00');
});

it('todos los filtros y órdenes funcionan en todas las agrupaciones', function () {
    ($this->escenario)();
    $filtros = ['branch_id' => $this->co->branch->id, 'professional_id' => $this->ana->id, 'service_id' => $this->corte->id, 'category_id' => (string) Str::uuid(), 'channel' => 'instagram', 'payment' => 'cash', 'status' => 'completed'];
    $dueno = $this->co->owner;

    foreach (ReportQuery::GROUPS as $grupo) {
        foreach ($filtros as $clave => $valor) {
            $res = ReportBuilder::query($dueno, ['group' => $grupo, 'metrics' => COLUMNAS, 'period' => '30', 'filters' => [$clave => $valor], 'compare' => true])->run();
            expect($res['totals'])->toHaveKeys(COLUMNAS);
            if (!in_array($clave, ['payment'], true) && $grupo !== 'payment') {
                expect(round(array_sum(array_map(fn ($f) => (float) $f['values']['sales'], $res['rows'])), 2))->toBe((float) $res['totals']['sales'], "{$grupo} {$clave}");
            }
        }
        foreach (['label', ...COLUMNAS] as $orden) {
            ReportBuilder::query($dueno, ['group' => $grupo, 'metrics' => COLUMNAS, 'period' => '30', 'sort' => $orden, 'desc' => true])->run();
        }
        foreach (ReportQuery::DETAIL_KINDS as $tipo) {
            ReportBuilder::query($dueno, ['group' => $grupo, 'metrics' => COLUMNAS, 'period' => '30'])->detail($tipo);
        }
    }
    $porMedio = ReportBuilder::query($dueno, ['group' => 'service', 'metrics' => COLUMNAS, 'period' => '30', 'filters' => ['payment' => 'cash']])->run();
    expect($porMedio['totals']['commission'])->toBeNull()->and($porMedio['totals']['sales'])->toBe('180.00');
});

it('guarda la respuesta cinco minutos por persona y corta tras 30 consultas por minuto', function () {
    ($this->cita)($this->lucia, $this->corte, $this->ana, 'completed', 2);
    expect(($this->pedir)(['metrics' => ['completed']])->json('totals.completed'))->toBe('1');
    ($this->cita)($this->lucia, $this->corte, $this->ana, 'completed', 3);
    expect(($this->pedir)(['metrics' => ['completed']])->json('totals.completed'))->toBe('1');
    $this->travel(301)->seconds();
    expect(($this->pedir)(['metrics' => ['completed']])->json('totals.completed'))->toBe('2');

    foreach (range(1, 29) as $n) {
        ($this->pedir)(['metrics' => ['completed']])->assertOk();
    }
    ($this->pedir)(['metrics' => ['completed']])->assertStatus(429);
});
