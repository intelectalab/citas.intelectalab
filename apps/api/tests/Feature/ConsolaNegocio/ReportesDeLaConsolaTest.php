<?php

use App\Models\Status;
use App\Support\PlatformMail;
use App\Support\PlatformRules;
use App\Support\PlatformSavedReports;
use App\Support\WalletTopups;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__ . '/../Contrato/plataforma-helpers.php';

function pagoDePlan(string $tenantId, float $monto, $cuando, ?string $motivo = null): string
{
    $suscripcion = DB::table('subscriptions')->where('tenant_id', $tenantId)->first();
    $pagado = Status::whereHas('module', fn ($q) => $q->where('name', 'payments'))->whereNull('tenant_id')->where('slug', 'paid')->value('id');
    $id = (string) Str::uuid();
    DB::table('subscription_invoices')->insert([
        'id' => $id, 'tenant_id' => $tenantId, 'subscription_id' => $suscripcion->id, 'amount' => $monto, 'currency' => 'PEN', 'status_id' => $pagado,
        'invoice_date' => $cuando, 'paid_at' => $cuando, 'period_start' => $cuando, 'period_end' => $cuando->copy()->addMonth(), 'billing_reason' => $motivo ?? 'subscription_cycle', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $id;
}

afterEach(function () {
    PlatformMail::$outbox = null;
});

beforeEach(function () {
    $this->uno = $this->company(['plan' => self::PLAN_ESENCIAL])->tenant;
    $this->dos = $this->company(['plan' => self::PLAN_ESENCIAL])->tenant;
    $this->admin = ctAdminPlataforma();
    $this->as($this->admin);
    $hoy = now('America/Lima')->setTime(0, 30);
    pagoDePlan($this->uno->id, 59, $hoy->copy());
    pagoDePlan($this->uno->id, 59, $hoy->copy()->subMonthNoOverflow());
    pagoDePlan($this->dos->id, 149.5, $hoy->copy()->subMonthsNoOverflow(2));
    pagoDePlan($this->dos->id, 30, $hoy->copy(), WalletTopups::INTENT);
});

it('las opciones y el resultado cumplen el contrato', function () {
    $opciones = $this->getJson('/api/admin/reports/options')->assertOk()->json();
    $this->assertContrato($opciones, 'consola-reportes', 'ConsoleReportOptions');
    expect($opciones['presets'])->toHaveCount(5);

    foreach ($opciones['presets'] as $listo) {
        $res = $this->postJson('/api/admin/reports/query', ['group' => $listo['group'], 'metrics' => $listo['metrics'], 'period' => $listo['period'], 'compare' => true])->assertOk()->json();
        $this->assertContrato($res, 'consola-reportes', 'ConsoleReportResult');
    }
});

it('los ingresos suman igual que los reportes de la plataforma en cada agrupación', function () {
    foreach (['30', 'month', '90'] as $periodo) {
        $oficial = $this->getJson("/api/admin/reports?period={$periodo}")->assertOk()->json('data.summary');

        foreach (['month', 'plan', 'business_type', 'channel', 'tenant', 'payment'] as $grupo) {
            $res = $this->postJson('/api/admin/reports/query', ['group' => $grupo, 'metrics' => ['revenue', 'payments', 'unpaid'], 'period' => $periodo])->assertOk()->json();
            expect((float) $res['totals']['revenue'])->toBe((float) $oficial['collected']['amount'])
                ->and((int) $res['totals']['payments'])->toBe($oficial['payments'])
                ->and(round(collect($res['rows'])->sum(fn ($r) => (float) $r['values']['revenue']), 2))->toBe((float) $oficial['collected']['amount']);

            if (in_array($grupo, ['plan', 'tenant'], true)) {
                expect((float) $res['totals']['unpaid'])->toBe((float) $oficial['owed']['amount']);
            }
        }
    }
});

it('por mes trae los doce meses y la fila abre sus pagos', function () {
    $consulta = ['group' => 'month', 'metrics' => ['revenue', 'payments'], 'period' => '365'];
    $res = $this->postJson('/api/admin/reports/query', $consulta)->assertOk()->json();
    expect($res['rows'])->toHaveCount(12)->and($res['chart'])->toHaveCount(12);

    $mes = now('America/Lima')->format('Y-m');
    $fila = collect($res['rows'])->firstWhere('key', $mes);
    $pagos = $this->postJson('/api/admin/reports/query/rows', ['query' => $consulta, 'key' => $mes])->assertOk()->json();
    $this->assertContrato($pagos, 'consola-reportes', 'ConsoleReportPayments');
    expect($pagos['total'])->toBe($fila['values']['revenue'])->and($pagos['count'])->toBe((int) $fila['values']['payments']);
});

it('filtra y no acepta valores fuera de las listas', function () {
    $base = ['group' => 'tenant', 'metrics' => ['revenue'], 'period' => '365'];
    $res = $this->postJson('/api/admin/reports/query', $base + ['filters' => ['plan' => WalletTopups::INTENT]])->assertOk()->json();
    expect(collect($res['rows'])->pluck('key')->all())->toBe([$this->dos->id])->and($res['totals']['revenue'])->toBe('30.00');

    $this->postJson('/api/admin/reports/query', ['group' => 'password'] + $base)->assertStatus(422);
    $this->postJson('/api/admin/reports/query', ['metrics' => ['revenue; drop table users']] + $base)->assertStatus(422);
    $this->postJson('/api/admin/reports/query', $base + ['filters' => ['plan' => 'otro']])->assertStatus(422);
    $this->postJson('/api/admin/reports/query', $base + ['filters' => ['tenant_id' => $this->uno->id]])->assertStatus(422);
    $this->postJson('/api/admin/reports/query', $base + ['sql' => 'x'])->assertStatus(422);
});

it('se descarga y queda en la bitácora', function () {
    $this->postJson('/api/admin/reports/query/export', ['query' => ['group' => 'plan', 'metrics' => ['revenue'], 'period' => '30']])->assertOk()
        ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    expect(DB::table('audit_events')->where('actor_user_id', $this->admin->id)->where('entity_type', 'platform.reports')->count())->toBe(1);
});

it('se guarda, se comparte y se envía por correo solo cuando toca', function () {
    $definicion = ['group' => 'plan', 'metrics' => ['revenue', 'payments'], 'period' => '30'];
    $guardado = $this->postJson('/api/admin/reports/saved', ['name' => 'Mis planes', 'definition' => $definicion])->assertCreated()->json();
    $this->assertContrato($guardado, 'consola-reportes', 'ConsoleSavedReport');

    $ruta = "/api/admin/reports/saved/{$guardado['id']}";
    $this->putJson("{$ruta}/schedule", ['frequency' => 'weekly', 'recipients' => ['fuera@ejemplo.test']])->assertStatus(422)->assertJsonValidationErrors('confirm_external');
    $listo = $this->putJson("{$ruta}/schedule", ['frequency' => 'weekly', 'recipients' => ['fuera@ejemplo.test'], 'confirm_external' => true])->assertOk()->json();
    $this->assertContrato($listo, 'consola-reportes', 'ConsoleSavedReport');

    PlatformMail::$outbox = [];
    expect(PlatformSavedReports::runDue()['sent'])->toBe(0);
    $this->travel(8)->days();
    expect(PlatformSavedReports::runDue()['sent'])->toBe(1)->and(PlatformSavedReports::runDue()['sent'])->toBe(0)
        ->and(json_encode(PlatformMail::$outbox))->toContain('<table');

    PlatformRules::save(['report_table' => false]);
    PlatformMail::$outbox = [];
    $this->travel(8)->days();
    PlatformSavedReports::runDue();
    expect(PlatformMail::$outbox)->toHaveCount(1)->and(json_encode(PlatformMail::$outbox))->toContain('Entra a la consola')->not->toContain('<table')->not->toContain('30.00');

    $this->as(ctAdminPlataforma());
    $this->getJson('/api/admin/reports/saved')->assertOk()->assertJsonCount(0, 'items');
    $this->deleteJson($ruta)->assertNotFound();
});

it('el equipo de soporte y las empresas no ven los ingresos', function () {
    $this->as(ctAdminPlataforma('soporte'));
    $this->getJson('/api/admin/reports/options')->assertForbidden();
    $this->postJson('/api/admin/reports/query', ['group' => 'month', 'metrics' => ['revenue'], 'period' => '30'])->assertForbidden();
});
