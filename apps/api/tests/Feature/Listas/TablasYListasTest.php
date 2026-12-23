<?php

use App\Support\Access;
use App\Support\Surveys;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->clienta = $this->customer($this->co->tenant, 'Valeria', 'Compradora');
    $this->otra = $this->branch($this->co, 'Sede Dos');
    $this->base = Carbon::parse('2026-01-01 15:00:00', 'UTC');

    $this->llenar = function (string $table, int $cuantas, callable $fila) {
        foreach (array_chunk(range(1, $cuantas), 200) as $grupo) {
            DB::table($table)->insert(array_map(fn ($i) => $fila($i) + ['id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id], $grupo));
        }
    };

    $this->pagina = fn (string $url, $quien = null) => $this->as($quien ?? $this->co->owner)->getJson("/api{$url}")->assertOk()->json();

    $this->recorrer = function (string $url) {
        $ids = [];
        $n = 1;
        do {
            $res = ($this->pagina)("{$url}&page={$n}&per_page=500");
            array_push($ids, ...array_column($res['data'], 'id'));
        } while ($n++ < $res['last_page']);

        return $ids;
    };

    $this->sinPermiso = function (string $permiso) {
        $quien = $this->staff($this->co, 'reception');
        DB::table('user_permissions')->insert(['tenant_id' => $this->co->tenant->id, 'user_id' => $quien->id, 'permission_id' => Access::permissionIds()[$permiso], 'granted' => false]);

        return $quien;
    };

    $this->ajena = $this->company(['modules_off' => []]);
});

it('membresías y paquetes: quien trabaja en una sede ve los de su sede y los que no tienen sede', function () {
    $plan = (string) Str::uuid();
    DB::table('membership_plans')->insert(['id' => $plan, 'tenant_id' => $this->co->tenant->id, 'name' => 'Club Oro', 'price' => 90]);
    $sedes = [1 => $this->co->branch->id, 2 => $this->otra->id, 3 => $this->otra->id, 4 => null];
    $hoy = now($this->co->tenant->zone());
    ($this->llenar)('memberships', 4, fn ($i) => [
        'membership_plan_id' => $plan, 'customer_id' => $this->clienta->id, 'branch_id' => $sedes[$i], 'code' => "ME-{$i}", 'name' => $i === 2 ? 'Solo Dos' : 'Club Oro', 'price' => 90, 'currency' => 'PEN',
        'status' => 'active', 'benefits' => json_encode(['period' => 'monthly', 'months' => 1]), 'starts_at' => $hoy->toDateString(), 'ends_at' => $hoy->copy()->addDays(3)->toDateString(),
    ]);
    ($this->llenar)('customer_packages', 4, fn ($i) => ['code' => "PK-{$i}", 'customer_id' => $this->clienta->id, 'branch_id' => $sedes[$i], 'name' => 'Diez masajes', 'price' => 100, 'conditions' => '{}', 'status' => 'active', 'expires_at' => $hoy->copy()->addDays(20)->toIso8601String()]);
    $recepcion = $this->staff($this->co, 'reception');
    $codigos = fn (array $filas) => collect($filas)->pluck('code')->sort()->values()->all();

    $membresias = ($this->pagina)('/memberships?page=1', $recepcion);
    expect($codigos($membresias['data']))->toBe(['ME-1', 'ME-4'])
        ->and($membresias['counts']['active'])->toBe(2)->and($membresias['monthly'])->toEqual(180)
        ->and($membresias['plan_names'])->toBe(['Club Oro'])
        ->and($codigos(($this->pagina)('/memberships', $recepcion)['memberships']))->toBe(['ME-1', 'ME-4']);

    $paquetes = ($this->pagina)('/packages?page=1', $recepcion);
    expect($codigos($paquetes['data']))->toBe(['PK-1', 'PK-4'])->and($paquetes['counts']['active'])->toBe(2)
        ->and($codigos(($this->pagina)('/packages', $recepcion)['packages']))->toBe(['PK-1', 'PK-4']);

    foreach (['memberships', 'packages'] as $lista) {
        expect(($this->pagina)("/{$lista}?page=1")['total'])->toBe(4)
            ->and(($this->pagina)("/{$lista}?customer_id={$this->clienta->id}", $recepcion)[$lista])->toHaveCount(4)
            ->and($this->as($this->co->owner)->getJson("/api/{$lista}?page=1", ['X-Branch-Id' => $this->otra->id])->assertOk()->json('total'))->toBe(3);
    }
});

it('boletas y facturas: llega a la más antigua aunque haya más de 500', function () {
    $venta = DB::table('sales')->insertGetId([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'branch_id' => $this->co->branch->id, 'code' => 'V-90001', 'status' => 'paid', 'total' => 10, 'created_at' => $this->base,
    ], 'id');
    ($this->llenar)('invoices', 520, fn ($i) => [
        'branch_id' => $i % 2 ? $this->co->branch->id : $this->otra->id, 'sale_id' => $venta, 'doc_type' => $i % 10 === 0 ? 'nota_credito' : 'boleta', 'serie' => 'B009', 'number' => $i,
        'customer_name' => $i === 1 ? 'Ágata Primera' : "Persona {$i}", 'total' => $i, 'status' => $i % 5 === 0 ? 'voided' : 'issued', 'simulated' => false,
        'sunat_status' => $i <= 3 ? 'rejected' : 'accepted', 'issued_at' => $this->base->copy()->addMinutes($i)->toIso8601String(), 'created_at' => $this->base->toIso8601String(),
    ]);

    $ultima = ($this->pagina)('/invoices?page=87&per_page=6');
    expect($ultima['total'])->toBe(520)->and($ultima['last_page'])->toBe(87)
        ->and(end($ultima['data'])['number'])->toBe('B009-00000001')
        ->and($ultima['data'][0])->toHaveKeys(['sale_code', 'branch_name', 'has_refund'])
        ->and($ultima['counts'])->toMatchArray(['all' => 520, 'credit' => 52, 'voided' => 104, 'attention' => 3, 'rejected' => 3, 'accepted' => 413, 'today' => 0]);
    $this->assertContrato($ultima, 'ventas', 'InvoicesPage');

    expect(($this->pagina)('/invoices?page=1&search=agata')['total'])->toBe(1)
        ->and(($this->pagina)('/invoices?page=1&search=B009-00000001')['total'])->toBe(1)
        ->and(($this->pagina)('/invoices?page=1&view=attention')['total'])->toBe(3)
        ->and(($this->pagina)('/invoices?page=1&state=accepted')['total'])->toBe(413)
        ->and(($this->pagina)('/invoices?page=1&sort=total&dir=desc')['data'][0]['number'])->toBe('B009-00000520')
        ->and(($this->pagina)('/invoices?page=1&issued_at_from=2026-01-02')['total'])->toBe(0)
        ->and(array_unique(($this->recorrer)('/invoices?')))->toHaveCount(520);

    $recepcion = $this->staff($this->co, 'reception', $this->otra);
    $suya = ($this->pagina)('/invoices?page=1', $recepcion);
    expect($suya['total'])->toBe(260)->and($suya['counts']['all'])->toBe(260);
    expect(($this->pagina)('/invoices?page=1', $this->ajena->owner)['total'])->toBe(0);
    $this->as($this->professional($this->co)->user)->getJson('/api/invoices?page=1')->assertForbidden();
});

it('cierres de caja: más de 300, con tarjetas, filtros y sede', function () {
    $this->openCash($this->co);
    $caja = DB::table('cash_registers')->where('tenant_id', $this->co->tenant->id)->where('branch_id', $this->co->branch->id)->first();
    $caja2 = (string) Str::uuid();
    DB::table('cash_registers')->insert(['id' => $caja2, 'tenant_id' => $this->co->tenant->id, 'branch_id' => $this->otra->id, 'name' => 'Caja del fondo']);
    ($this->llenar)('cash_sessions', 320, fn ($i) => [
        'branch_id' => $i % 4 ? $this->co->branch->id : $this->otra->id, 'cash_register_id' => $i % 4 ? $caja->id : $caja2, 'status' => 'closed', 'opened_by' => $this->co->owner->id, 'closed_by' => $this->co->owner->id,
        'opening_amount' => 0, 'expected_amount' => 100, 'closing_amount' => 100 + ($i % 10 === 0 ? -$i : 0) + ($i % 10 === 0 ? $i - 5 : 0), 'difference' => $i % 10 === 0 ? -5 : 0,
        'review_status' => $i === 10 ? 'pending' : null, 'opened_at' => $this->base->copy()->addHours($i)->toIso8601String(), 'closed_at' => $this->base->copy()->addHours($i)->addMinutes(30)->toIso8601String(),
    ]);

    $ultima = ($this->pagina)('/cash?page=54&per_page=6');
    expect($ultima['total'])->toBe(320)->and($ultima['data'])->toHaveCount(2)
        ->and($ultima['counts'])->toBe(['all' => 320, 'squared' => 288, 'difference' => 32, 'review' => 1, 'reviewed' => 1])
        ->and($ultima['data'][1]['closed_at'])->toStartWith('2026-01-01T16:30');
    $this->assertContrato($ultima, 'ventas', 'CashSessionsPage');

    expect(($this->pagina)('/cash?page=1&card=difference')['total'])->toBe(32)
        ->and(($this->pagina)('/cash?page=1&card=review')['total'])->toBe(1)
        ->and(($this->pagina)("/cash?page=1&register_id={$caja2}")['total'])->toBe(80)
        ->and(($this->pagina)('/cash?page=1&search=fondo')['total'])->toBe(80)
        ->and(($this->pagina)('/cash?page=1&sort=difference&dir=desc')['data'][0]['difference'])->toEqual(-5)
        ->and(($this->pagina)('/cash?only=board')['sessions'])->toBe([])
        ->and(($this->pagina)('/cash')['sessions'])->toHaveCount(300);

    $encargada = $this->staff($this->co, 'manager', $this->otra);
    $suya = ($this->pagina)('/cash?page=1', $encargada);
    expect($suya['total'])->toBe($encargada->allows('cash.others') ? 80 : 0)->and($suya['counts']['all'])->toBe($suya['total']);
    $recepcion = $this->staff($this->co, 'reception');
    if ($recepcion->allows('cash.view') && !$recepcion->allows('cash.others')) {
        expect(($this->pagina)('/cash?page=1', $recepcion)['total'])->toBe($recepcion->allows('cash.approve') ? 1 : 0);
    }
    expect(($this->pagina)('/cash?page=1', $this->ajena->owner)['total'])->toBe(0);
    $this->as($this->professional($this->co)->user)->getJson('/api/cash?page=1')->assertForbidden();
});

it('gift cards: más de 300, con tarjetas, búsqueda y orden', function () {
    ($this->llenar)('gift_cards', 330, fn ($i) => [
        'code' => sprintf('GC-LISTA-%04d', $i), 'initial_amount' => 100, 'balance' => $i % 3 === 0 ? 0 : $i, 'status' => $i % 3 === 0 ? 'redeemed' : 'active', 'recipient_name' => $i === 1 ? 'Úrsula Regalada' : null,
        'purchaser_customer_id' => $i === 2 ? $this->clienta->id : null, 'recipient_customer_id' => null, 'expires_at' => ($i === 4 ? now()->addDays(10) : now()->addYear())->toIso8601String(), 'created_at' => $this->base->copy()->addMinutes($i)->toIso8601String(), 'updated_at' => $this->base->toIso8601String(),
    ]);

    $ultima = ($this->pagina)('/loyalty/gift-cards?page=55&per_page=6');
    expect($ultima['total'])->toBe(330)->and(end($ultima['data'])['code'])->toBe('GC-LISTA-0001')
        ->and($ultima['counts'])->toBe(['all' => 330, 'active' => 220, 'expiring' => 1, 'closed' => 110]);
    $this->assertContrato($ultima, 'fidelizacion', 'GiftCardsPage');

    expect(($this->pagina)('/loyalty/gift-cards?page=1&search=ursula')['total'])->toBe(1)
        ->and(($this->pagina)('/loyalty/gift-cards?page=1&search=valeria')['total'])->toBe(1)
        ->and(($this->pagina)('/loyalty/gift-cards?page=1&view=expiring')['data'][0]['code'])->toBe('GC-LISTA-0004')
        ->and(($this->pagina)('/loyalty/gift-cards?page=1&view=closed')['total'])->toBe(110)
        ->and(($this->pagina)('/loyalty/gift-cards?page=1&status=redeemed')['total'])->toBe(110)
        ->and(($this->pagina)('/loyalty/gift-cards?page=1&sort=balance&dir=desc')['data'][0]['balance'])->toEqual(329)
        ->and(($this->pagina)('/loyalty/gift-cards?page=1', $this->ajena->owner)['total'])->toBe(0);
    $this->as($this->professional($this->co)->user)->getJson('/api/loyalty/gift-cards?page=1')->assertForbidden();
});

it('encuestas: más de 1000, con pestañas, búsqueda y sede', function () {
    $servicio = $this->service($this->co->tenant);
    $pro = $this->professional($this->co, 'Lucía Peinados');
    $citas = [];
    ($this->llenar)('appointments', 1010, function ($i) use ($servicio, $pro, &$citas) {
        $citas[$i] = (string) Str::uuid();

        return ['id' => $citas[$i], 'branch_id' => $this->co->branch->id, 'customer_id' => $this->clienta->id, 'service_id' => $servicio->id, 'professional_id' => $pro->id, 'code' => "CE-{$i}", 'status' => 'cancelled',
            'starts_at' => $this->base->copy()->addHours($i)->toIso8601String(), 'ends_at' => $this->base->copy()->addHours($i)->addMinutes(30)->toIso8601String(), 'price' => 10];
    });
    ($this->llenar)('surveys', 1010, fn ($i) => [
        'appointment_id' => $citas[$i], 'customer_id' => $this->clienta->id, 'professional_id' => $pro->id, 'service_id' => $servicio->id, 'branch_id' => $i % 2 ? $this->co->branch->id : $this->otra->id,
        'token' => Str::random(40), 'status' => $i % 5 ? 'answered' : 'sent', 'score' => $i % 5 ? ($i <= 4 ? 3 : 10) : null, 'comment' => $i === 1 ? 'Llegué y no había nadie' : null, 'follow_up' => $i <= 4 ? 'pending' : null,
        'send_at' => now()->toIso8601String(), 'expires_at' => now()->addDays(5)->toIso8601String(), 'answered_at' => $i % 5 ? now()->toIso8601String() : null, 'created_at' => now()->subDays(2)->addSeconds($i)->toIso8601String(), 'updated_at' => now()->toIso8601String(),
    ]);

    $ultima = ($this->pagina)('/surveys?page=169&per_page=6&view=all');
    expect($ultima['total'])->toBe(1010)->and(end($ultima['data'])['comment'])->toBe('Llegué y no había nadie')
        ->and($ultima['counts'])->toBe(['all' => 1010, 'answered' => 808, 'recover' => 4, 'published' => 0]);
    $this->assertContrato($ultima, 'encuestas', 'SurveysPage');

    expect(($this->pagina)('/surveys?page=1&view=answered')['total'])->toBe(808)
        ->and(($this->pagina)('/surveys?page=1&view=recover')['total'])->toBe(4)
        ->and(($this->pagina)('/surveys?page=1&search=habia nadie')['total'])->toBe(1)
        ->and(($this->pagina)('/surveys?page=1&search=peinados')['total'])->toBe(1010)
        ->and(($this->pagina)('/surveys?page=1&sort=score&dir=asc')['data'][0]['score'])->toBe(3)
        ->and(($this->pagina)('/surveys?only=board'))->toMatchArray(['surveys' => []])
        ->and(array_unique(($this->recorrer)('/surveys?')))->toHaveCount(1010)
        ->and(($this->pagina)('/surveys?page=1', $this->ajena->owner)['total'])->toBe(0);

    $recepcion = $this->staff($this->co, 'reception', $this->otra);
    expect(($this->pagina)('/surveys?page=1', $recepcion)['total'])->toBe(505);
    $this->as($pro->user)->getJson('/api/surveys?page=1')->assertForbidden();
});

it('el aviso de mala calificación lleva a esa encuesta', function () {
    $servicio = $this->service($this->co->tenant);
    $cita = (string) Str::uuid();
    DB::table('appointments')->insert(['id' => $cita, 'tenant_id' => $this->co->tenant->id, 'branch_id' => $this->co->branch->id, 'customer_id' => $this->clienta->id, 'service_id' => $servicio->id, 'professional_id' => $this->professional($this->co)->id, 'code' => 'CE-1', 'status' => 'completed', 'starts_at' => $this->base->toIso8601String(), 'ends_at' => $this->base->copy()->addMinutes(30)->toIso8601String(), 'price' => 10]);
    $id = (string) Str::uuid();
    DB::table('surveys')->insert(['id' => $id, 'tenant_id' => $this->co->tenant->id, 'appointment_id' => $cita, 'customer_id' => $this->clienta->id, 'branch_id' => $this->co->branch->id, 'token' => Str::random(40), 'status' => 'sent', 'send_at' => now(), 'expires_at' => now()->addDays(3)]);

    Surveys::answer($this->co->tenant, DB::table('surveys')->where('id', $id)->first(), 2, null, false);

    expect(DB::table('user_notifications')->where('tenant_id', $this->co->tenant->id)->where('entity_type', 'survey')->pluck('link')->unique()->all())->toBe(["/surveys/{$id}"]);
});

it('membresías: más de 1000, con ingreso al mes y vencimientos', function () {
    $plan = (string) Str::uuid();
    DB::table('membership_plans')->insert(['id' => $plan, 'tenant_id' => $this->co->tenant->id, 'name' => 'Club Oro', 'price' => 90]);
    $hoy = now($this->co->tenant->zone())->startOfDay();
    ($this->llenar)('memberships', 1010, fn ($i) => [
        'membership_plan_id' => $plan, 'customer_id' => $this->clienta->id, 'code' => sprintf('ME-%05d', $i), 'name' => $i === 1 ? 'Club Antiguo' : 'Club Oro', 'price' => 90, 'currency' => 'PEN',
        'status' => $i <= 1000 ? 'cancelled' : 'active', 'benefits' => json_encode(['period' => 'quarterly', 'months' => 3]),
        'starts_at' => $hoy->copy()->subDays(5)->toDateString(), 'ends_at' => $hoy->copy()->addDays($i === 1001 ? 7 : 60)->toDateString(), 'created_at' => $this->base->copy()->addMinutes($i)->toIso8601String(), 'updated_at' => $this->base->toIso8601String(),
    ]);

    $ultima = ($this->pagina)('/memberships?page=169&per_page=6');
    expect($ultima['total'])->toBe(1010)->and(end($ultima['data'])['code'])->toBe('ME-00001')
        ->and($ultima['counts'])->toBe(['all' => 1010, 'active' => 10, 'expiring' => 1, 'grace' => 0, 'expired' => 0])
        ->and($ultima['monthly'])->toEqual(300)
        ->and($ultima['plan_names'])->toBe(['Club Antiguo', 'Club Oro']);
    $this->assertContrato($ultima, 'membresias', 'MembershipsPage');

    expect(($this->pagina)('/memberships?page=1&view=expiring')['data'][0]['code'])->toBe('ME-01001')
        ->and(($this->pagina)('/memberships?page=1&plan=Club Antiguo')['total'])->toBe(1)
        ->and(($this->pagina)('/memberships?page=1&status=cancelled')['total'])->toBe(1000)
        ->and(($this->pagina)('/memberships?page=1&search=valeria')['total'])->toBe(1010)
        ->and(($this->pagina)("/memberships?page=1&ends_at_to={$hoy->copy()->addDays(7)->toDateString()}")['total'])->toBe(1)
        ->and(($this->pagina)('/memberships?page=1&sort=ends_at&dir=asc')['data'][0]['code'])->toBe('ME-01001')
        ->and(($this->pagina)('/memberships?only=board')['memberships'])->toBe([])
        ->and(($this->pagina)('/memberships?page=1', $this->ajena->owner)['total'])->toBe(0);
    $this->as(($this->sinPermiso)('memberships.view'))->getJson('/api/memberships?page=1')->assertForbidden();
});

it('paquetes: más de 1000, con sesiones y dinero por atender', function () {
    $servicio = $this->service($this->co->tenant);
    $ids = [];
    ($this->llenar)('customer_packages', 1010, function ($i) use (&$ids) {
        $ids[$i] = (string) Str::uuid();

        return ['id' => $ids[$i], 'code' => sprintf('PK-%05d', $i), 'customer_id' => $this->clienta->id, 'name' => 'Diez masajes', 'price' => 100, 'conditions' => '{}', 'status' => $i <= 1000 ? 'cancelled' : 'active',
            'purchased_at' => $this->base->copy()->addMinutes($i)->toIso8601String(), 'expires_at' => now()->addDays($i === 1001 ? 20 : 200)->toIso8601String()];
    });
    ($this->llenar)('customer_package_items', 1010, fn ($i) => ['customer_package_id' => $ids[$i], 'service_id' => $servicio->id, 'sessions_total' => 10, 'sessions_used' => $i === 1010 ? 12 : ($i === 1002 ? 9 : 5), 'unit_price' => 10]);

    $ultima = ($this->pagina)('/packages?page=169&per_page=6');
    expect($ultima['total'])->toBe(1010)->and(end($ultima['data'])['code'])->toBe('PK-00001')
        ->and($ultima['counts'])->toBe(['all' => 1010, 'active' => 10, 'expiring' => 1, 'sessions' => 41])
        ->and($ultima['pending_value'])->toEqual(410);
    $this->assertContrato($ultima, 'paquetes', 'PackagesPage');

    expect(($this->pagina)('/packages?page=1&view=pending')['total'])->toBe(9)
        ->and(($this->pagina)('/packages?page=1&view=expiring')['data'][0]['code'])->toBe('PK-01001')
        ->and(($this->pagina)('/packages?page=1&view=active&sort=left&dir=asc')['data'][1]['code'])->toBe('PK-01002')
        ->and(($this->pagina)('/packages?page=1&search=PK-00001')['total'])->toBe(1)
        ->and(($this->pagina)('/packages?page=1&purchased_at_to=2025-12-31')['total'])->toBe(0)
        ->and(($this->pagina)('/packages?only=board')['packages'])->toBe([])
        ->and(($this->pagina)('/packages?page=1', $this->ajena->owner)['total'])->toBe(0);
    $this->as(($this->sinPermiso)('packages.view'))->getJson('/api/packages?page=1')->assertForbidden();
});

it('fichas: más de 300, cada profesional ve solo las suyas', function () {
    $lucia = $this->professional($this->co, 'Lucía Prueba');
    $marta = $this->professional($this->co, 'Marta Prueba', 0, $this->otra);
    ($this->llenar)('care_records', 320, fn ($i) => [
        'branch_id' => $i % 4 ? $this->co->branch->id : $this->otra->id, 'customer_id' => $this->clienta->id, 'professional_id' => $i % 4 ? $lucia->id : $marta->id, 'template_name' => $i === 1 ? 'Antigua' : 'Ficha general',
        'status' => $i % 5 === 0 ? 'draft' : 'signed', 'signed_at' => $i % 5 === 0 ? null : $this->base->toIso8601String(), 'created_at' => $this->base->copy()->addMinutes($i)->toIso8601String(), 'updated_at' => $this->base->toIso8601String(),
    ]);

    $ultima = ($this->pagina)('/care-records?page=54&per_page=6');
    expect($ultima['total'])->toBe(320)->and(end($ultima['data'])['template_name'])->toBe('Antigua')
        ->and($ultima['data'][0])->not->toHaveKey('data')
        ->and($ultima['counts'])->toBe(['all' => 320, 'draft' => 64, 'locked' => 256]);
    $this->assertContrato($ultima, 'fichas', 'CareRecordsPage');

    $borradores = ($this->pagina)('/care-records?page=1&status=draft');
    expect($borradores['total'])->toBe(64)->and($borradores['counts']['all'])->toBe(320)
        ->and(($this->pagina)('/care-records?page=1&search=valeria')['total'])->toBe(320)
        ->and(($this->pagina)('/care-records?page=1&created_at_from=2026-01-02')['total'])->toBe(0)
        ->and(($this->pagina)('/care-records?page=1&sort=template&dir=asc')['data'][0]['template_name'])->toBe('Antigua')
        ->and(($this->pagina)('/care-records'))->toHaveCount(300);

    expect(($this->pagina)('/care-records?page=1', $marta->user)['total'])->toBe(80)
        ->and(($this->pagina)('/care-records?page=1', $this->ajena->owner)['total'])->toBe(0);
});
