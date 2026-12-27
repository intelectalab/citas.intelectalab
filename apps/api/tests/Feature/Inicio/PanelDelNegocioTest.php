<?php

use App\Support\TenantKeys;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-23 11:20', 'America/Lima'));
    $this->co = $this->company(['modules_off' => []]);
    $this->svc = $this->service($this->co->tenant);
    $this->cli = $this->customer($this->co->tenant, 'Rosa', 'Quispe');
    $this->pro = $this->professional($this->co, 'Pía Profesional', 40);
    $this->otra = $this->professional($this->co, 'Olga Otra', 40);
    $this->cita = function (string $status, string $time, array $extra = [], int $days = 0) {
        $start = now('America/Lima')->startOfDay()->addDays($days)->setTimeFromTimeString($time);
        $id = (string) Str::uuid();
        DB::table('appointments')->insert($extra + [
            'id' => $id, 'tenant_id' => $this->co->tenant->id, 'code' => 'C-' . Str::upper(Str::random(6)),
            'branch_id' => $this->co->branch->id, 'customer_id' => $this->cli->id, 'service_id' => $this->svc->id,
            'professional_id' => $this->pro->id, 'starts_at' => $start->copy()->utc(), 'ends_at' => $start->copy()->addMinutes(30)->utc(),
            'status' => $status, 'source' => 'online', 'price' => 50, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    };
    $this->profesional = function () {
        $user = $this->staff($this->co, 'professional', null, 'Pía Cuenta');
        DB::table('professionals')->where('id', $this->pro->id)->update(['user_id' => $user->id]);

        return $user;
    };
    $this->veces = 0;
    $this->comentario = function (array $extra = []) {
        $cita = ($this->cita)('completed', sprintf('%02d:00', 6 + $this->veces++), ['professional_id' => $extra['professional_id'] ?? $this->pro->id]);
        DB::table('surveys')->insert($extra + [
            'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'appointment_id' => $cita, 'customer_id' => $this->cli->id,
            'service_id' => $this->svc->id, 'professional_id' => $this->pro->id, 'branch_id' => $this->co->branch->id, 'token' => Str::random(40),
            'status' => 'answered', 'score' => 10, 'comment' => 'Muy bien', 'publish_consent' => true, 'send_at' => now(), 'expires_at' => now()->addDays(7), 'answered_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    };
});

afterEach(fn () => Carbon::setTestNow());

it('el equipo ahora dice a quién atiende, hasta cuándo y quién sigue', function () {
    ($this->cita)('in_progress', '11:00');
    ($this->cita)('confirmed', '12:30');
    ($this->cita)('confirmed', '15:00', ['professional_id' => $this->otra->id]);

    $data = $this->as($this->co->owner)->getJson('/api/home')->assertOk()->json();
    $this->assertContrato($data, 'inicio', 'HomeData');
    $equipo = collect($data['team'])->keyBy('name');

    expect($data['scope'])->toBe('admin')
        ->and($equipo['Pía Profesional'])->toMatchArray(['state' => 'busy', 'until' => '11:30', 'who' => 'Rosa Quispe', 'count' => 2, 'next' => ['who' => 'Rosa Quispe', 'at' => '12:30'], 'give' => null])
        ->and($equipo['Olga Otra'])->toMatchArray(['state' => 'free', 'until' => '15:00'])
        ->and($equipo['Olga Otra']['give'])->toBe(['date' => '2026-12-23', 'time' => '11:30', 'branch_id' => $this->co->branch->id])
        ->and($data['team'][0]['state'])->toBe('busy')
        ->and($data['headline'])->toBe('Ahora se atiende a Rosa Quispe. La próxima en llegar es Rosa Quispe, a las 12:30.')
        ->and($data['figures']['appointments'])->toBe(3);
});

it('la frase cambia sin citas y con el día cerrado', function () {
    $frase = fn () => $this->as($this->co->owner)->getJson('/api/home')->assertOk()->json();

    expect($frase()['moment'])->toBe('empty');

    DB::table('holidays')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'date' => '2026-12-23', 'name' => 'Aniversario', 'closed' => true]);

    expect($frase()['moment'])->toBe('closed')->and($frase()['headline'])->toContain('Aniversario');
});

it('trae seis próximas y tres por confirmar, y confirmar baja el número', function () {
    foreach (['12:00', '12:30', '13:00', '13:30', '14:00', '14:30', '15:00'] as $hora) {
        $ultima = ($this->cita)('pending', $hora);
    }

    $data = $this->as($this->co->owner)->getJson('/api/home')->assertOk()->json();
    $porConfirmar = fn (array $d) => collect($d['pending'])->firstWhere('key', 'to_confirm')['count'];

    expect($data['upcoming'])->toHaveCount(6)->and($data['to_confirm'])->toHaveCount(3)->and($porConfirmar($data))->toBe(7)
        ->and(collect($data['pending'])->pluck('count'))->not->toContain(0);

    $this->postJson("/api/appointments/{$ultima}/status", ['status' => 'confirmed'])->assertOk();

    expect($porConfirmar($this->getJson('/api/home')->json()))->toBe(6);
});

it('un profesional ve solo lo suyo y ningún monto del negocio', function () {
    ($this->cita)('confirmed', '12:00');
    ($this->cita)('pending', '13:00', ['professional_id' => $this->otra->id]);
    DB::table('commission_entries')->where('tenant_id', $this->co->tenant->id)->delete();
    $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->svc->id, 'professional_id' => $this->otra->id]]);
    $this->pay($this->co, $venta['id'], ['method' => 'card', 'amount' => $venta['total']]);

    $data = $this->as(($this->profesional)())->getJson('/api/home')->assertOk()->json();
    $this->assertContrato($data, 'inicio', 'HomeData');

    expect($data['scope'])->toBe('own')->and($data['team'])->toBe([])->and($data['upcoming'])->toBe([])->and($data['to_confirm'])->toBe([])
        ->and($data['figures'])->toMatchArray(['appointments' => 1, 'collected' => null])
        ->and((float) $data['figures']['commission'])->toBe(0.0)
        ->and($data['opportunities'])->toBeNull()->and($data['progress'])->toBeFalse()
        ->and(json_encode($data))->not->toContain('Olga')
        ->and($data['my_day']['appointments'])->toHaveCount(1);

    $this->getJson('/api/home/growth')->assertForbidden();
    $this->putJson('/api/home/goal', ['month' => '2026-12', 'amount' => '1000'])->assertForbidden();
});

it('recepción ve al equipo sin pestañas ni montos', function () {
    $recepcion = $this->staff($this->co, 'reception', $this->co->branch, 'Recepción Prueba');
    $data = $this->as($recepcion)->getJson('/api/home')->assertOk()->json();

    expect($data['scope'])->toBe('team')->and($data['team'])->not->toBe([])->and($data['figures']['collected'])->toBeNull()->and($data['opportunities'])->toBeNull();
    $this->getJson('/api/home/growth')->assertForbidden();
});

it('cada sede ve lo suyo', function () {
    $dos = $this->branch($this->co, 'Sede Dos');
    ($this->cita)('confirmed', '12:00');
    ($this->cita)('confirmed', '13:00', ['branch_id' => $dos->id]);
    ($this->comentario)(['branch_id' => $dos->id]);

    $de = fn (string $id) => $this->as($this->co->owner)->getJson("/api/home?branch_id={$id}")->assertOk()->json();

    expect($de($dos->id)['upcoming'])->toHaveCount(1)
        ->and(collect($de($dos->id)['pending'])->firstWhere('key', 'comments')['count'])->toBe(1)
        ->and(collect($de($this->co->branch->id)['pending'])->firstWhere('key', 'comments'))->toBeNull();
});

it('el menú cuenta mensajes y comentarios sin responder según el permiso', function () {
    ($this->comentario)();
    ($this->comentario)(['reply' => 'Gracias']);
    ($this->comentario)(['publish_consent' => false]);
    foreach ([['open', 2], ['needs_human', 0], ['open', 0], ['closed', 3]] as $i => [$estado, $sinLeer]) {
        DB::table('whatsapp_conversations')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'phone' => '5199900000' . $i, 'status' => $estado, 'unread' => $sinLeer, 'created_at' => now(), 'updated_at' => now()]);
    }

    $menu = $this->as($this->co->owner)->getJson('/api/home/menu')->assertOk()->json();
    $this->assertContrato($menu, 'inicio', 'HomeMenu');
    expect($menu)->toMatchArray(['messages' => 2, 'comments' => 1]);

    $almacen = $this->staff($this->co, 'warehouse', $this->co->branch, 'Almacén Prueba');
    expect($this->as($almacen)->getJson('/api/home/menu')->assertOk()->json())->toMatchArray(['messages' => 0, 'comments' => 0]);
});

it('vender más trae oportunidades con su acción y solo quien puede recibir', function () {
    ($this->comentario)();
    DB::table('customers')->where('id', $this->cli->id)->update(['birth_date' => '1990-12-05', 'email' => 'rosa@correo.test']);
    DB::table('customer_consents')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'customer_id' => $this->cli->id, 'channel' => 'email', 'granted' => true, 'source' => 'staff', 'created_at' => now(), 'updated_at' => now()]);
    $sinPermiso = $this->customer($this->co->tenant, 'Sin', 'Permiso');
    DB::table('customers')->where('id', $sinPermiso->id)->update(['birth_date' => '1990-12-06', 'email' => 'sin@correo.test']);

    $data = $this->as($this->co->owner)->getJson('/api/home/growth')->assertOk()->json();
    $this->assertContrato($data, 'inicio', 'HomeGrowth');
    $por = collect($data['opportunities'])->keyBy('key');

    expect($por['birthday_month'])->toMatchArray(['count' => 1, 'channel' => 'email', 'approximate' => false, 'href' => '/campaigns?grupo=birthday_month&canal=email'])
        ->and($por['free_hours']['count'])->toBeGreaterThan(0)->and($por['free_hours']['href'])->toBe('/off-peak')
        ->and($por['comments'])->toMatchArray(['count' => 1, 'href' => '/surveys'])
        ->and(count($data['opportunities']))->toBeLessThanOrEqual(4)
        ->and($data['sources'][0])->toMatchArray(['key' => 'online', 'count' => 1])
        ->and($data['heat'])->toBe([])
        ->and(collect($this->getJson('/api/home')->json('opportunities'))->sort()->values()->all())->toBe($por->keys()->sort()->values()->all());
});

it('la meta se guarda por sede y se compara con lo vendido menos devoluciones', function () {
    $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->svc->id, 'professional_id' => $this->pro->id]]);
    $this->pay($this->co, $venta['id'], ['method' => 'card', 'amount' => $venta['total']])->assertOk();
    $pago = DB::table('payments')->where('sale_id', $venta['id'])->first();
    DB::table('payments')->insert(['id' => (string) Str::uuid(), 'amount' => -10, 'status' => 'refunded', 'external_reference' => null] + (array) $pago);
    $dos = $this->branch($this->co, 'Sede Dos');

    $this->assertContrato($this->as($this->co->owner)->putJson('/api/home/goal', ['month' => '2026-12', 'amount' => '1200.50'])->assertOk()->json(), 'inicio', 'HomeGoalSaved');
    $this->putJson('/api/home/goal', ['month' => '2026-12', 'amount' => '300', 'branch_id' => $dos->id])->assertOk();
    $this->putJson('/api/home/goal', ['month' => '2026-11', 'amount' => '300'])->assertUnprocessable();
    $this->putJson('/api/home/goal', ['month' => '2026-12', 'amount' => '0'])->assertUnprocessable();

    $todas = $this->getJson('/api/home/growth')->assertOk()->json();
    expect($todas['goal'])->toMatchArray(['amount' => '1200.50', 'sold' => number_format($venta['total'] - 10, 2, '.', '')])
        ->and($todas['week'])->toHaveCount(7)->and($todas['week'][6]['amount'])->toBe($todas['goal']['sold'])
        ->and($this->getJson("/api/home/growth?branch_id={$dos->id}")->json('goal'))->toMatchArray(['amount' => '300.00', 'sold' => '0.00']);
});

it('sin permiso de montos no hay cómo voy', function () {
    $gerente = $this->staff($this->co, 'manager', $this->co->branch, 'Gerente Prueba');
    expect($this->as($gerente)->getJson('/api/home')->json('progress'))->toBeTrue();

    $rol = DB::table('user_roles')->where('user_id', $gerente->id)->value('role_id');
    $permiso = DB::table('permissions')->where('name', 'reports.money')->value('id');
    DB::table('role_permissions')->where('role_id', $rol)->where('permission_id', $permiso)->delete();

    $data = $this->as($gerente->fresh())->getJson('/api/home')->assertOk()->json();
    $vistas = $this->getJson('/api/home/growth')->assertOk()->json();
    expect($data['progress'])->toBeFalse()->and($data['figures']['collected'])->toBeNull()
        ->and($vistas['goal'])->toBeNull()->and($vistas['week'])->toBeNull()->and($vistas['heat'])->toBeNull()->and($vistas['wallet'])->toBeNull();
});

it('el mapa de horas aparece desde veinte citas', function () {
    for ($i = 1; $i <= 20; $i++) {
        ($this->cita)('completed', '10:00', [], -$i);
    }

    $mapa = collect($this->as($this->co->owner)->getJson('/api/home/growth')->assertOk()->json('heat'));
    expect($mapa)->not->toBeEmpty()->and($mapa->max('percent'))->toBeGreaterThan(0)->and($mapa->max('percent'))->toBeLessThanOrEqual(100);
});

it('las vistas se guardan diez minutos por persona y sede', function () {
    $this->as($this->co->owner)->getJson('/api/home/growth')->assertOk();
    $clave = TenantKeys::for($this->co->tenant->id, 'home-growth', $this->co->owner->id, 'all', 'opportunities', 'money');

    expect(Cache::has($clave))->toBeTrue();
    Carbon::setTestNow(now()->addMinutes(11));
    expect(Cache::has($clave))->toBeFalse();
});

it('sin el complemento ofrece sumarlo con el número real y solo a quien maneja la suscripción', function () {
    ($this->cita)('completed', '10:00', [], -90);
    $todo = collect($this->as($this->co->owner)->getJson('/api/home/growth')->assertOk()->json('opportunities'));
    expect($todo->firstWhere('key', 'growth_offer'))->toBeNull();

    $plan = DB::table('subscriptions')->where('tenant_id', $this->co->tenant->id)->value('plan_id');
    $quitar = function (array $lista) use (&$quitar) {
        $limpia = array_map(fn ($uno) => is_array($uno) ? $quitar($uno) : $uno, array_filter($lista, fn ($uno) => !in_array($uno, ['marketing', 'automations'], true)));

        return array_is_list($lista) ? array_values($limpia) : $limpia;
    };
    $modulos = json_decode((string) DB::table('saas_plans')->where('id', $plan)->value('modules'), true);
    DB::table('saas_plans')->where('id', $plan)->update(['modules' => json_encode($quitar($modulos))]);
    DB::table('saas_addons')->where('code', 'crece')->update(['status' => 'inactive']);
    Cache::flush();
    $apagado = collect($this->as($this->co->owner->fresh())->getJson('/api/home/growth')->assertOk()->json('opportunities'));
    expect($apagado->firstWhere('key', 'growth_offer'))->toBeNull();

    DB::table('saas_addons')->where('code', 'crece')->update(['status' => 'active']);
    Cache::flush();

    $data = $this->as($this->co->owner->fresh())->getJson('/api/home/growth')->assertOk()->json();
    $this->assertContrato($data, 'inicio', 'HomeGrowth');
    $oferta = collect($data['opportunities'])->firstWhere('key', 'growth_offer');
    $precio = (float) DB::table('saas_addons')->where('code', 'crece')->value('monthly_price');

    expect($oferta)->toMatchArray(['count' => 1, 'href' => '/companies?tab=plan'])
        ->and((float) $oferta['offer']['price'])->toBe($precio)
        ->and(collect($data['opportunities'])->firstWhere('key', 'inactive'))->toBeNull();

    $gerente = $this->staff($this->co, 'manager', $this->co->branch, 'Gerente Prueba');
    expect(collect($this->as($gerente)->getJson('/api/home/growth')->json('opportunities'))->firstWhere('key', 'growth_offer'))->toBeNull();
});
