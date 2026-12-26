<?php

use App\Support\PlatformMail;
use App\Support\ReportSchedules;
use App\Support\Rls;
use App\Support\SavedReports;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    PlatformMail::$outbox = [];
    $this->co = $this->company(['modules_off' => []]);
    $this->definicion = ['group' => 'day', 'metrics' => ['sales', 'completed'], 'period' => '7'];
    $this->guardar = fn ($quien = null, array $mas = []) => $this->as($quien ?? $this->co->owner)->postJson('/api/reports/saved', $mas + ['name' => 'Mi semana', 'definition' => $this->definicion]);
    $this->programar = fn (string $reporte, array $mas = [], $quien = null) => $this->as($quien ?? $this->co->owner)
        ->postJson('/api/reports/schedules', $mas + ['saved_report_id' => $reporte, 'frequency' => 'daily', 'format' => 'xlsx', 'recipients' => [($quien ?? $this->co->owner)->email]]);
    $this->quitar = function ($persona, string $permiso) {
        DB::table('user_permissions')->insert(['tenant_id' => $this->co->tenant->id, 'user_id' => $persona->id, 'granted' => false, 'permission_id' => DB::table('permissions')->where('name', $permiso)->value('id')]);
    };
    $this->correos = fn () => collect(PlatformMail::$outbox)->filter(fn ($c) => str_starts_with($c['subject'], 'Reporte: '))->values();
    $this->vencer = fn (string $id) => DB::table('report_schedules')->where('id', $id)->update(['next_run_at' => now()->subMinute()]);
});

afterEach(fn () => PlatformMail::$outbox = null);

it('guarda, cambia, comparte y borra; cada quien toca solo lo suyo', function () {
    $gerente = $this->staff($this->co, 'manager');
    $id = ($this->guardar)()->assertCreated()->json('id');
    $lista = fn ($quien) => $this->as($quien)->getJson('/api/reports/saved')->assertOk()->json('items');

    expect($lista($gerente))->toBe([])->and($lista($this->co->owner)[0]['mine'])->toBeTrue();
    $this->as($this->co->owner)->putJson("/api/reports/saved/{$id}", ['shared' => true, 'name' => 'Semana del equipo'])->assertOk();
    expect($lista($gerente)[0])->toMatchArray(['name' => 'Semana del equipo', 'mine' => false, 'shared' => true, 'by' => 'Dueña Prueba']);
    $this->as($gerente)->putJson("/api/reports/saved/{$id}", ['name' => 'Otro'])->assertForbidden();
    $this->as($gerente)->deleteJson("/api/reports/saved/{$id}")->assertForbidden();
    $otra = $this->company(['modules_off' => []]);
    $this->as($otra->owner)->putJson("/api/reports/saved/{$id}", ['name' => 'Otro'])->assertNotFound();
    expect($lista($otra->owner))->toBe([]);

    $envio = ($this->programar)($id)->assertCreated()->json('id');
    $this->as($this->co->owner)->deleteJson("/api/reports/saved/{$id}")->assertNoContent();
    expect(DB::table('report_schedules')->where('id', $envio)->exists())->toBeFalse();
});

it('no guarda lo que no está en las listas y para en 30', function () {
    ($this->guardar)(null, ['definition' => ['group' => 'phone', 'metrics' => ['sales'], 'period' => '7']])->assertStatus(422);
    ($this->guardar)(null, ['name' => '   '])->assertStatus(422);
    foreach (range(1, SavedReports::LIMIT) as $n) {
        SavedReports::create($this->co->owner, ['name' => "R{$n}", 'definition' => $this->definicion]);
    }
    ($this->guardar)()->assertStatus(422);
    ($this->guardar)($this->staff($this->co, 'manager'))->assertCreated();
});

it('las fechas: cada día, lunes o primero de mes a las 8 del negocio', function () {
    $lima = fn (string $f) => Carbon::parse($f, 'America/Lima');
    $sigue = fn (string $cada, string $desde) => ReportSchedules::next($this->co->tenant, $cada, $lima($desde))->setTimezone('America/Lima')->format('Y-m-d H:i');

    expect($sigue('daily', '2026-12-26 07:59'))->toBe('2026-12-26 08:00')
        ->and($sigue('daily', '2026-12-26 08:00'))->toBe('2026-12-27 08:00')
        ->and($sigue('weekly', '2026-12-26 09:00'))->toBe('2026-12-28 08:00')
        ->and($sigue('weekly', '2026-12-28 07:00'))->toBe('2026-12-28 08:00')
        ->and($sigue('monthly', '2026-12-26 09:00'))->toBe('2027-01-01 08:00')
        ->and($sigue('monthly', '2026-01-31 09:00'))->toBe('2026-02-01 08:00');
});

it('sale una sola vez aunque el comando corra dos veces y lleva un enlace que vence en 7 días', function (string $formato) {
    $envio = ($this->programar)(($this->guardar)()->json('id'), ['format' => $formato])->assertCreated()->json('id');
    expect(ReportSchedules::runDue()['sent'])->toBe(0);
    ($this->vencer)($envio);

    $this->artisan('reports:send')->assertSuccessful();
    $this->artisan('reports:send')->assertSuccessful();
    expect(Rls::asTenant($this->co->tenant->id, fn () => ReportSchedules::runOne($envio)))->toBeNull();

    $correos = ($this->correos)();
    $fila = DB::table('report_schedules')->where('id', $envio)->first();
    expect($correos)->toHaveCount(1)->and($correos[0]['to'])->toBe($this->co->owner->email)
        ->and(DB::table('data_exports')->where('tenant_id', $this->co->tenant->id)->count())->toBe(1)
        ->and(Carbon::parse($fila->next_run_at)->isFuture())->toBeTrue()->and($fila->last_error)->toBeNull();

    preg_match('/href="([^"]+data-exports[^"]+)"/', $correos[0]['body'], $m);
    $enlace = html_entity_decode($m[1]);
    $ruta = parse_url($enlace, PHP_URL_PATH) . '?' . parse_url($enlace, PHP_URL_QUERY);
    expect($this->get($ruta)->assertOk()->headers->get('content-disposition'))->toContain('.' . $formato);
    $this->travel(8)->days();
    $this->get($ruta)->assertForbidden();
})->with(['xlsx', 'pdf']);

it('un correo de fuera pide confirmar y queda en la auditoría', function () {
    $reporte = ($this->guardar)()->json('id');
    $datos = ['recipients' => [$this->co->owner->email, 'Contador@Fuera.test']];
    ($this->programar)($reporte, $datos)->assertStatus(422)->assertJsonValidationErrors('confirm_external');
    $envio = ($this->programar)($reporte, $datos + ['confirm_external' => true])->assertCreated()->json();
    expect($envio['recipients'])->toBe([$this->co->owner->email, 'contador@fuera.test']);
    $evento = json_decode(DB::table('audit_events')->where('tenant_id', $this->co->tenant->id)->where('action', ReportSchedules::AUDIT)->value('after_data'), true);
    expect($evento['outside'])->toBe(['contador@fuera.test']);

    $cambio = ['saved_report_id' => $reporte, 'frequency' => 'daily', 'format' => 'xlsx', 'recipients' => $envio['recipients'], 'active' => false];
    $this->as($this->co->owner)->putJson("/api/reports/schedules/{$envio['id']}", $cambio)->assertOk()->assertJson(['active' => false]);
    $this->as($this->co->owner)->putJson("/api/reports/schedules/{$envio['id']}", ['recipients' => ['nuevo@fuera.test']] + $cambio)->assertStatus(422);
    ($this->programar)($reporte, ['recipients' => array_map(fn ($n) => "p{$n}@fuera.test", range(1, 6)), 'confirm_external' => true])->assertStatus(422);
});

it('si pierde el permiso, se desactiva o dejan de compartirlo, se detiene y avisa al dueño', function (string $caso) {
    $gerente = $this->staff($this->co, 'manager');
    DB::table('user_permissions')->insert(['tenant_id' => $this->co->tenant->id, 'user_id' => $gerente->id, 'granted' => true, 'permission_id' => DB::table('permissions')->where('name', 'data.export')->value('id')]);
    $reporte = ($this->guardar)(null, ['shared' => true])->json('id');
    $envio = ($this->programar)($reporte, [], $gerente)->assertCreated()->json('id');
    DB::table('user_permissions')->where('user_id', $gerente->id)->delete();
    match ($caso) {
        'permiso'   => ($this->quitar)($gerente, 'reports.view'),
        'cuenta'    => DB::table('users')->where('id', $gerente->id)->update(['status' => 'inactive']),
        'compartir' => DB::table('saved_reports')->where('id', $reporte)->update(['shared' => false]),
    };
    ($this->vencer)($envio);

    expect(ReportSchedules::runDue()['stopped'])->toBe(1)->and(($this->correos)())->toHaveCount(0)
        ->and((bool) DB::table('report_schedules')->where('id', $envio)->value('active'))->toBeFalse()
        ->and(DB::table('user_notifications')->where('user_id', $this->co->owner->id)->where('type', 'report.schedule_stopped')->count())->toBe(1);
})->with(['permiso', 'cuenta', 'compartir']);

it('se calcula con los permisos de quien lo programó', function () {
    $gerente = $this->staff($this->co, 'manager');
    DB::table('user_permissions')->insert(['tenant_id' => $this->co->tenant->id, 'user_id' => $gerente->id, 'granted' => true, 'permission_id' => DB::table('permissions')->where('name', 'data.export')->value('id')]);
    ($this->quitar)($gerente, 'reports.money');
    $envio = ($this->programar)(($this->guardar)(null, ['shared' => true])->json('id'), [], $gerente)->assertCreated()->json('id');
    ($this->vencer)($envio);
    ReportSchedules::runDue();
    $params = json_decode(DB::table('data_exports')->where('requested_by', $gerente->id)->value('params'), true);
    expect($params['query']['metrics'])->toBe(['completed']);
});

it('programar pide ver reportes y descargar, y no acepta fechas fijas', function () {
    $pro = $this->professional($this->co, 'Pía Propia');
    $suyo = ($this->guardar)($pro->user)->assertCreated()->json('id');
    ($this->programar)($suyo, [], $pro->user)->assertForbidden();
    $fijo = ($this->guardar)(null, ['definition' => ['group' => 'day', 'metrics' => ['sales'], 'period' => 'custom', 'from' => '2026-01-01', 'to' => '2026-01-31']])->json('id');
    ($this->programar)($fijo)->assertStatus(422);
    ($this->programar)($suyo)->assertStatus(422);
});

it('quien programó ve y quita sus envíos; nadie más los toca', function () {
    $envio = ($this->programar)(($this->guardar)()->json('id'))->json('id');
    $gerente = $this->staff($this->co, 'manager');
    expect($this->as($this->co->owner)->getJson('/api/reports/schedules')->json('items'))->toHaveCount(1)
        ->and($this->as($gerente)->getJson('/api/reports/schedules')->json('items'))->toBe([]);
    $this->as($gerente)->deleteJson("/api/reports/schedules/{$envio}")->assertForbidden();
    $this->as($this->company(['modules_off' => []])->owner)->deleteJson("/api/reports/schedules/{$envio}")->assertNotFound();
    $this->as($this->co->owner)->deleteJson("/api/reports/schedules/{$envio}")->assertNoContent();
});
