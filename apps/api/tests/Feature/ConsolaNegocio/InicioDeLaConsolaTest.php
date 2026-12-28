<?php

use App\Support\LeadCrm;
use App\Support\PlatformHome;
use App\Support\PlatformInbox\Conversations;
use App\Support\Subscriptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__ . '/../Contrato/plataforma-helpers.php';

function inicioFresco($caso, string $rol = 'admin'): array
{
    PlatformHome::forget();
    $usuario = ctAdminPlataforma($rol);
    (fn () => $this->as($usuario))->call($caso);

    return $caso->getJson('/api/admin/home')->assertOk()->json();
}

function interesadoDePrueba(array $datos = []): string
{
    $id = (string) Str::uuid();
    DB::table('web_leads')->insert($datos + ['id' => $id, 'name' => 'Rosa Prueba', 'business' => 'Barbería Norte', 'phone' => '987654321', 'stage' => 'new', 'source' => 'manual', 'monthly_value' => 99, 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

beforeEach(function () {
    $this->co = $this->company(['plan' => self::PLAN_ESENCIAL]);
    $this->id = $this->co->tenant->id;
});

it('cada número del inicio coincide con su lista y cumple el contrato', function () {
    interesadoDePrueba();
    interesadoDePrueba(['stage' => 'demo', 'business' => 'Spa Sur', 'demo_at' => now()->addDay()]);
    $inicio = inicioFresco($this);
    $this->assertContrato($inicio, 'consola-inicio', 'PlatformHome');

    $lista = collect($this->getJson('/api/tenants')->assertOk()->json());
    $cobros = $this->getJson('/api/admin/billing/overdue')->assertOk()->json();
    $resumen = $this->getJson('/api/admin/reports/summary')->assertOk()->json();
    $ganancia = $this->getJson('/api/admin/message-margin')->assertOk()->json();

    expect($inicio['tenants']['totals'])->toBe([
        'all' => $lista->count(), 'risk' => $lista->where('standing.risk', true)->count(), 'owes' => $lista->where('standing.owes', true)->count(), 'trial' => $lista->where('standing.trial', true)->count(),
    ])
        ->and($inicio['counts']['trial'])->toBe($inicio['tenants']['totals']['trial'])
        ->and($inicio['counts']['due'])->toBe(count($cobros['overdue']))
        ->and((float) $inicio['counts']['due_amount'])->toBe(round((float) collect($cobros['overdue'])->sum('amount'), 2))
        ->and((float) $inicio['revenue']['monthly'])->toBe((float) $resumen['mrr']['amount'])
        ->and($inicio['counts']['closing'])->toBe(LeadCrm::summary()['open'])
        ->and($inicio['counts']['email_margin'])->toBe($ganancia['margin_net'])
        ->and(collect($inicio['sell']['items'])->pluck('title'))->toContain('Spa Sur');
});

it('al vencer un plan sube lo pendiente y al pagar baja', function () {
    $antes = inicioFresco($this);
    $fin = DB::table('subscriptions')->where('tenant_id', $this->id)->value('ends_at');
    DB::table('subscriptions')->where('tenant_id', $this->id)->update(['starts_at' => now()->subDays(32), 'ends_at' => now()->subDays(2)]);
    Subscriptions::forget($this->id);

    $debe = inicioFresco($this);
    expect($debe['counts']['due'])->toBe($antes['counts']['due'] + 1)
        ->and($debe['recover']['total'])->toBeGreaterThanOrEqual(1)
        ->and(collect($debe['tenants']['items']['owes'])->pluck('id'))->toContain($this->id)
        ->and(collect($debe['tenants']['items']['owes'])->firstWhere('id', $this->id)['reason'])->toContain('Su pago venció');

    $mensaje = $this->getJson("/api/admin/tenants/{$this->id}/contact")->assertOk()->json();
    $this->assertContrato($mensaje, 'consola-inicio', 'TenantContactDraft');
    expect($mensaje['kind'])->toBe('collect')->and($mensaje['text'])->toContain('/companies?tab=plan')->and($mensaje['text'])->toContain('venció');

    DB::table('subscriptions')->where('tenant_id', $this->id)->update(['ends_at' => $fin ?? now()->addMonth()]);
    Subscriptions::forget($this->id);
    expect(inicioFresco($this)['counts']['due'])->toBe($antes['counts']['due']);
});

it('responder baja el contador y el más antiguo va primero', function () {
    $antes = inicioFresco($this)['reply']['total'];
    $una = Conversations::open('whatsapp', '51911111111', ['contact_name' => 'Primera']);
    $dos = Conversations::open('whatsapp', '51922222222', ['contact_name' => 'Segunda']);
    foreach ([[$una, 50], [$dos, 20]] as [$fila, $minutos]) {
        Conversations::record($fila, ['direction' => 'in', 'body' => 'Hola, quiero información', 'status' => 'received', 'created_at' => Conversations::stamp(now()->subMinutes($minutos))]);
        DB::table('platform_conversations')->where('id', $fila->id)->update(['last_inbound_at' => now()->subMinutes($minutos)]);
    }

    $inicio = inicioFresco($this);
    expect($inicio['reply']['total'])->toBe($antes + 2)
        ->and($inicio['reply']['items'][0]['title'])->toBe('Primera')
        ->and($inicio['reply']['items'][0]['detail'])->toContain('Hola, quiero información')
        ->and($inicio['reply']['items'][0]['href'])->toBe('/admin/inbox/' . $una->id);

    $menu = $this->getJson('/api/admin/menu')->assertOk()->json();
    $this->assertContrato($menu, 'consola-inicio', 'PlatformMenu');
    expect($menu['inbox'])->toBe($antes + 2);

    Conversations::record($una, ['direction' => 'out', 'body' => 'Claro', 'status' => 'sent']);
    expect(inicioFresco($this)['reply']['total'])->toBe($antes + 1);
});

it('el equipo ve los pendientes pero ningún monto, y un negocio no entra', function () {
    $equipo = inicioFresco($this, 'soporte');
    $this->assertContrato($equipo, 'consola-inicio', 'PlatformHome');
    expect($equipo['revenue'])->toBeNull()
        ->and($equipo['counts']['due_amount'])->toBeNull()
        ->and($equipo['counts']['closing_amount'])->toBeNull()
        ->and($equipo['counts']['email_margin'])->toBeNull()
        ->and(collect($equipo['tenants']['items']['all'])->pluck('monthly')->filter())->toHaveCount(0);

    $this->as($this->co->owner);
    $this->getJson('/api/admin/home')->assertForbidden();
});

it('la lista de empresas dice el estado y el motivo con palabras', function () {
    $vencida = $this->company(['plan' => self::PLAN_ESENCIAL])->tenant->id;
    $this->company(['plan' => self::PLAN_ESENCIAL]);
    DB::table('subscriptions')->where('tenant_id', $vencida)->update(['starts_at' => now()->subDays(32), 'ends_at' => now()->subDays(2)]);
    $this->as(ctAdminPlataforma());
    $lista = $this->getJson('/api/tenants')->assertOk()->json();
    $this->assertContrato($lista[0], 'empresas-consola', 'TenantListed');
    expect($lista[0]['standing']['reason'])->not->toBeEmpty();
    $puntos = array_map(fn ($fila) => $fila['standing']['score'] ?? 0, $lista);
    $orden = $puntos;
    rsort($orden);
    expect(count($lista))->toBeGreaterThan(1)->and($puntos)->toBe($orden)->and($lista[0]['id'])->toBe($vencida);
    $ficha = $this->getJson("/api/tenants/{$this->id}")->assertOk()->json();
    $this->assertContrato($ficha, 'empresas-consola', 'TenantDetail');
    expect($ficha['standing']['id'])->toBe($this->id);
});

it('un negocio de ejemplo no aparece ni suma en la consola', function () {
    $this->company(['plan' => self::PLAN_ESENCIAL]);
    $ejemplo = $this->company(['plan' => self::PLAN_ESENCIAL])->tenant;
    $this->as(ctAdminPlataforma());
    $leer = fn () => [
        'empresas' => $this->getJson('/api/admin/reports?tab=tenants&period=30')->assertOk()->json('data'),
        'armado'   => $this->postJson('/api/admin/reports/query', ['group' => 'plan', 'metrics' => ['new_tenants'], 'period' => '365'])->assertOk()->json('totals.new_tenants'),
        'inicio'   => inicioFresco($this)['tenants']['totals']['all'],
        'saldos'   => count($this->getJson('/api/admin/message-wallets?search=' . urlencode($ejemplo->name))->assertOk()->json('items')),
        'lista'    => collect($this->getJson('/api/tenants')->assertOk()->json())->contains('id', $ejemplo->id),
    ];
    $antes = $leer();
    expect($antes['lista'])->toBeTrue()->and($antes['saldos'])->toBeGreaterThan(0);

    DB::table('subscriptions')->where('tenant_id', $ejemplo->id)->delete();
    DB::table('tenants')->where('id', $ejemplo->id)->update(['is_demo' => true, 'status' => 'demo']);
    $despues = $leer();

    expect($despues['empresas']['summary']['new'])->toBe($antes['empresas']['summary']['new'] - 1)
        ->and(array_sum(array_column($despues['empresas']['by_month'], 'value')))->toBe(array_sum(array_column($antes['empresas']['by_month'], 'value')) - 1)
        ->and((int) $despues['armado'])->toBe((int) $antes['armado'] - 1)
        ->and($despues['inicio'])->toBe($antes['inicio'] - 1)
        ->and($despues['saldos'])->toBe($antes['saldos'] - 1)
        ->and($despues['lista'])->toBeFalse();
});
