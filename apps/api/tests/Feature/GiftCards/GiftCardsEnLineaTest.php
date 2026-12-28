<?php

use App\Support\Messaging;
use App\Support\OnlineGiftCards;
use App\Support\PaymentLinks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    config(['payments.simulation' => true]);
    $this->co = $this->company(['modules_off' => []]);
    $this->clienta = $this->customer($this->co->tenant);
    DB::table('tenant_integrations')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'kind' => 'email', 'provider' => 'simulated', 'mode' => 'simulated', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

    $this->ajustar = fn (array $datos = []) => $this->as($this->co->owner)->putJson('/api/loyalty/online-gift-cards', $datos + ['enabled' => true, 'amounts' => [50, 100, 200], 'free' => true, 'min' => 20, 'max' => 500, 'daily' => 1000, 'refund_days' => 7, 'branch_id' => null]);
    $this->comprar = fn (array $datos = [], $quien = null) => $this->as($quien ?? $this->clienta)->postJson('/api/portal/gift-cards', $datos + ['amount' => 100, 'sender_name' => 'Rosa', 'recipient_name' => 'Lucía', 'recipient_email' => 'lucia@correo.test', 'message' => 'Feliz cumpleaños']);
    $this->pagar = function (string $token) {
        app('auth')->forgetGuards();

        return $this->postJson("/api/pay/{$token}/simulate", ['result' => 'approved'])->assertOk();
    };
    $this->regalar = function (array $datos = []) {
        ($this->pagar)(($this->comprar)($datos)->assertCreated()->json('token'));

        return ($this->tarjeta)();
    };
    $this->tarjeta = fn () => DB::table('gift_cards')->where('tenant_id', $this->co->tenant->id)->orderByDesc('created_at')->first();
    $this->entrega = fn (string $id) => DB::table('messages')->where('entity_id', $id)->where('kind', 'gift_card_delivery')->orderByDesc('created_at')->first();
    $this->enlace = function (string $id) {
        preg_match('~/regalo/([A-Za-z0-9]{48})~', (string) ($this->entrega)($id)?->body, $m);

        return $m[1] ?? '';
    };
    $this->ver = function (string $token) {
        app('auth')->forgetGuards();

        return $this->getJson("/api/public/gift-cards/{$token}");
    };
    $this->cobrarCon = function (string $codigo, float $monto = 50) {
        if (!DB::table('cash_sessions')->where('tenant_id', $this->co->tenant->id)->where('status', 'open')->exists()) {
            $this->openCash($this->co);
        }

        $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->servicePriced($this->co->tenant, 200)->id, 'quantity' => 1]], ['customer_id' => $this->clienta->id]);

        return $this->pay($this->co, $venta['id'], ['method' => 'gift_card', 'amount' => $monto, 'reference' => $codigo]);
    };
    $this->liberar = fn (string $id) => DB::table('gift_cards')->where('id', $id)->update(['usable_from' => null]);
});

it('nace apagada y no se puede comprar', function () {
    $datos = $this->as($this->clienta)->getJson('/api/portal/gift-cards')->assertOk()->json();
    $this->assertContrato($datos, 'portal', 'PortalGiftCards');
    expect($datos['offer'])->toBeNull();
    expect($this->as($this->clienta)->getJson('/api/portal/overview')->assertOk()->json('modules'))->toContain('loyalty');
    ($this->comprar)()->assertStatus(422);
    expect(DB::table('sales')->count())->toBe(0);
});

it('no se enciende si falta el pago en línea o el correo', function () {
    config(['payments.simulation' => false]);
    ($this->ajustar)()->assertStatus(422)->assertJsonValidationErrors('enabled');
    config(['payments.simulation' => true]);
    DB::table('tenant_integrations')->where('kind', 'email')->delete();
    ($this->ajustar)()->assertStatus(422)->assertJsonValidationErrors('enabled');
});

it('compra, paga, entrega por correo sin el código y se ve al abrir el enlace', function () {
    $this->assertContrato(($this->ajustar)()->assertOk()->json(), 'fidelizacion', 'OnlineGiftCards');
    $token = ($this->comprar)()->assertCreated()->json('token');
    expect(DB::table('gift_cards')->count())->toBe(0);
    app('auth')->forgetGuards();
    expect($this->getJson("/api/pay/{$token}")->assertOk()->json('online_gift'))->toBeTrue();
    ($this->pagar)($token);
    $gc = ($this->tarjeta)();
    $correo = ($this->entrega)($gc->id);

    expect($gc->origin)->toBe('online')->and(money($gc->balance))->toBe(100.0)->and($gc->code)->toMatch('/^GC-[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}$/')
        ->and($correo->to_address)->toBe('lucia@correo.test')->and($correo->body)->not->toContain($gc->code)->and($correo->subject)->toContain('Rosa')
        ->and(DB::table('messages')->where('kind', 'gift_card_bought')->where('customer_id', $this->clienta->id)->count())->toBe(1);

    $vista = ($this->ver)(($this->enlace)($gc->id))->assertOk()->json();
    $this->assertContrato($vista, 'portal', 'PublicGiftCard');
    expect($vista['state'])->toBe('waiting')->and($vista['code'])->toBe($gc->code)->and($vista['message'])->toBe('Feliz cumpleaños');
});

it('si la pasarela avisa dos veces se crea una sola', function () {
    ($this->ajustar)();
    $token = ($this->comprar)()->json('token');
    ($this->pagar)($token);
    $this->postJson("/api/pay/{$token}/simulate", ['result' => 'approved']);
    expect(DB::table('gift_cards')->count())->toBe(1)->and(DB::table('payments')->where('status', 'confirmed')->count())->toBe(1);
});

it('quien compra ve si se entregó, pero no el código ni el saldo', function () {
    ($this->ajustar)();
    $gc = ($this->regalar)();
    $datos = $this->as($this->clienta)->getJson('/api/portal/gift-cards')->assertOk()->json();
    $this->assertContrato($datos, 'portal', 'PortalGiftCards');
    expect(json_encode($datos))->not->toContain($gc->code)->and($datos['bought'][0])->not->toHaveKey('balance');
    expect(json_encode($this->as($this->clienta)->getJson('/api/portal/benefits')->assertOk()->json()))->not->toContain($gc->code);
    Messaging::process($this->co->tenant->id);
    expect($this->as($this->clienta)->getJson('/api/portal/gift-cards')->json('bought.0.state'))->toBe('sent');
});

it('el servidor decide el monto y respeta los topes', function () {
    ($this->ajustar)(['max' => 300, 'daily' => 300]);
    ($this->comprar)(['amount' => 10])->assertStatus(422)->assertJsonValidationErrors('amount');
    ($this->comprar)(['amount' => 301])->assertStatus(422)->assertJsonValidationErrors('amount');
    ($this->pagar)(($this->comprar)(['amount' => 200, 'total' => 1])->assertCreated()->json('token'));
    expect(money(DB::table('sales')->value('total')))->toBe(200.0);
    ($this->comprar)(['amount' => 150, 'recipient_name' => 'Ana'])->assertStatus(422)->assertJsonValidationErrors('amount');
    ($this->ajustar)(['free' => false, 'daily' => 1000]);
    ($this->comprar)(['amount' => 77, 'recipient_name' => 'Ana'])->assertStatus(422)->assertJsonValidationErrors('amount');
});

it('el negocio no puede pasar el máximo de la plataforma y si esta lo baja, se aplica al momento', function () {
    ($this->ajustar)(['max' => 5000, 'daily' => 5000])->assertStatus(422)->assertJsonValidationErrors(['max', 'daily']);
    ($this->ajustar)()->assertOk();
    OnlineGiftCards::saveLimits(['max_amount' => 100, 'max_daily' => 100]);
    expect(OnlineGiftCards::config($this->co->tenant->fresh())['amounts'])->toEqual([50.0, 100.0]);
    ($this->comprar)(['amount' => 200])->assertStatus(422);
});

it('la consola cambia los topes y quien no es de la plataforma no', function () {
    $admin = \App\Models\User::forceCreate([
        'id' => (string) Str::uuid(), 'first_name' => 'Ana', 'last_name' => 'Plataforma', 'email' => 'topes.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
    $datos = $this->as($admin)->putJson('/api/admin/gift-card-limits', ['max_amount' => 800, 'max_daily' => 1500, 'hold_hours' => 12])->assertOk()->json();
    $this->assertContrato($datos, 'saldo', 'GiftCardLimits');
    expect($datos)->toEqual(['max_amount' => 800, 'max_daily' => 1500, 'hold_hours' => 12]);
    $this->as($admin)->putJson('/api/admin/gift-card-limits', ['max_amount' => 800, 'max_daily' => 100, 'hold_hours' => 12])->assertStatus(422);
    $this->as($this->co->owner)->getJson('/api/admin/gift-card-limits')->assertForbidden();
});

it('tocar dos veces comprar usa el mismo pago y cambiar los datos empieza otro', function () {
    ($this->ajustar)();
    $uno = ($this->comprar)()->assertCreated()->json('token');
    ($this->comprar)()->assertOk()->assertJsonPath('token', $uno)->assertJsonPath('reused', true);
    expect(($this->comprar)(['amount' => 50])->assertCreated()->json('token'))->not->toBe($uno)
        ->and(DB::table('payment_links')->where('status', 'pending')->count())->toBe(1)->and(DB::table('sales')->where('status', 'pending')->count())->toBe(1);
});

it('no acepta enlaces en el mensaje ni en los nombres', function () {
    ($this->ajustar)();
    ($this->comprar)(['message' => 'Mira https://malo.test'])->assertStatus(422)->assertJsonValidationErrors('message');
    ($this->comprar)(['sender_name' => 'www.malo.com'])->assertStatus(422)->assertJsonValidationErrors('sender_name');
    ($this->comprar)(['recipient_name' => '<b>Lucía</b>'])->assertStatus(422)->assertJsonValidationErrors('recipient_name');
});

it('con fecha de entrega espera hasta ese día y vence un año después de entregada', function () {
    ($this->ajustar)();
    $dia = now($this->co->tenant->zone())->addDays(10)->toDateString();
    ($this->comprar)(['deliver_on' => now()->addDays(120)->toDateString()])->assertStatus(422)->assertJsonValidationErrors('deliver_on');
    $gc = ($this->regalar)(['deliver_on' => $dia]);
    expect(($this->entrega)($gc->id))->toBeNull()->and(OnlineGiftCards::deliverDue())->toBe(0)
        ->and((int) round(\Illuminate\Support\Carbon::parse($gc->deliver_at)->diffInDays($gc->expires_at)))->toBe(365);
    $this->travel(11)->days();
    expect(OnlineGiftCards::deliverDue())->toBe(1)->and(OnlineGiftCards::deliverDue())->toBe(0)->and(($this->entrega)($gc->id))->not->toBeNull();
});

it('la primera compra espera y las de una clienta conocida se usan al instante', function () {
    ($this->ajustar)();
    $gc = ($this->regalar)();
    ($this->cobrarCon)($gc->code)->assertStatus(422)->assertJsonValidationErrors('reference');
    $this->travel(25)->hours();
    $otra = ($this->regalar)(['recipient_name' => 'Ana']);
    expect($otra->usable_from)->toBeNull();
    ($this->cobrarCon)($gc->code)->assertOk();
});

it('corregir el correo cambia el código y el enlace anterior deja de servir', function () {
    ($this->ajustar)();
    $gc = ($this->regalar)();
    $viejo = ($this->enlace)($gc->id);
    $this->travel(1)->minutes();
    $this->as($this->clienta)->postJson("/api/portal/gift-cards/{$gc->id}/resend", ['recipient_email' => 'lucia.bien@correo.test'])->assertOk();
    $ahora = ($this->tarjeta)();
    expect($ahora->code)->not->toBe($gc->code)->and(($this->entrega)($gc->id)->to_address)->toBe('lucia.bien@correo.test');
    ($this->ver)($viejo)->assertNotFound();
    ($this->ver)(($this->enlace)($gc->id))->assertOk()->assertJsonPath('code', $ahora->code);

    $ajena = $this->customer($this->co->tenant);
    $this->as($ajena)->postJson("/api/portal/gift-cards/{$gc->id}/resend", ['recipient_email' => 'x@correo.test'])->assertNotFound();
});

it('usada en parte no se pasa a otro correo', function () {
    ($this->ajustar)();
    $gc = ($this->regalar)();
    ($this->liberar)($gc->id);
    ($this->cobrarCon)($gc->code)->assertOk();
    $this->as($this->clienta)->postJson("/api/portal/gift-cards/{$gc->id}/resend", ['recipient_email' => 'otro@correo.test'])->assertStatus(422);
});

it('bloqueada no se usa ni muestra el código, y al desbloquearla vuelve', function () {
    ($this->ajustar)();
    $gc = ($this->regalar)();
    ($this->liberar)($gc->id);
    $token = ($this->enlace)($gc->id);
    $this->as($this->co->owner)->postJson("/api/loyalty/gift-cards/{$gc->id}/block", ['blocked' => true, 'reason' => 'Reclamo al banco'])->assertOk();
    ($this->ver)($token)->assertOk()->assertJsonPath('state', 'blocked')->assertJsonPath('code', null);
    ($this->cobrarCon)($gc->code)->assertStatus(422);
    $this->as($this->co->owner)->postJson("/api/loyalty/gift-cards/{$gc->id}/block", ['blocked' => false, 'reason' => 'Se resolvió'])->assertOk();
    ($this->cobrarCon)($gc->code)->assertOk();
});

it('sin usar se devuelve el pago y la tarjeta queda anulada', function () {
    ($this->ajustar)();
    $gc = ($this->regalar)();
    $token = ($this->enlace)($gc->id);
    $this->as($this->co->owner)->postJson("/api/sales/{$gc->sale_id}/refunds", ['amount' => 100, 'method' => 'gateway', 'reason' => 'Se arrepintió'])->assertSuccessful();
    expect(($this->tarjeta)()->status)->toBe('cancelled');
    ($this->ver)($token)->assertJsonPath('state', 'cancelled')->assertJsonPath('code', null);
});

it('usada aunque sea en parte no se devuelve y el saldo sigue sirviendo', function () {
    ($this->ajustar)();
    $gc = ($this->regalar)();
    ($this->liberar)($gc->id);
    ($this->cobrarCon)($gc->code, 40)->assertOk();
    $this->as($this->co->owner)->postJson("/api/sales/{$gc->sale_id}/refunds", ['amount' => 60, 'method' => 'gateway', 'reason' => 'Se arrepintió'])->assertStatus(422);
    $fila = ($this->tarjeta)();
    expect($fila->status)->toBe('active')->and(money($fila->balance))->toBe(60.0);
});

it('probar muchos códigos se frena', function () {
    ($this->ajustar)();
    $gc = ($this->regalar)();
    ($this->liberar)($gc->id);
    $this->openCash($this->co);
    $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->servicePriced($this->co->tenant, 200)->id, 'quantity' => 1]], ['customer_id' => $this->clienta->id]);
    foreach (range(1, 10) as $i) {
        $this->pay($this->co, $venta['id'], ['method' => 'gift_card', 'amount' => 50, 'reference' => "GC-MALO-{$i}"])->assertStatus(422);
    }
    $this->pay($this->co, $venta['id'], ['method' => 'gift_card', 'amount' => 50, 'reference' => $gc->code])->assertStatus(429);
    $this->pay($this->co, $venta['id'], ['method' => 'cash', 'amount' => 200])->assertOk();
});

it('la caja no puede crear una tarjeta en línea por su cuenta y emitir sin venta pide motivo', function () {
    $this->as($this->co->owner)->postJson('/api/loyalty/gift-cards', ['initial_amount' => 50])->assertStatus(422)->assertJsonValidationErrors('reason');
    $this->openCash($this->co);
    $this->sell($this->co, [['type' => 'gift_card', 'id' => (string) Str::uuid(), 'quantity' => 1, 'details' => ['amount' => 50, 'online' => true, 'sender_name' => 'X']]], ['customer_id' => $this->clienta->id]);
    expect(json_decode((string) DB::table('sale_items')->where('item_type', 'gift_card')->value('details'), true))->not->toHaveKey('online');
});

it('no se ve ni se compra desde otra empresa', function () {
    ($this->ajustar)();
    $gc = ($this->regalar)();
    $otra = $this->company(['modules_off' => []]);
    $this->as($otra->owner)->postJson("/api/loyalty/gift-cards/{$gc->id}/block", ['blocked' => true, 'reason' => 'Motivo'])->assertNotFound();
    $this->as($otra->owner)->postJson("/api/loyalty/gift-cards/{$gc->id}/resend")->assertNotFound();
    expect($this->as($this->customer($otra->tenant))->getJson('/api/portal/gift-cards')->json('bought'))->toBe([]);
});

it('avisa del saldo pendiente al dar de baja y si no paga, no queda ninguna tarjeta', function () {
    ($this->ajustar)();
    ($this->comprar)()->assertCreated();
    $this->travel(4)->days();
    PaymentLinks::expireDue($this->co->tenant->id);
    expect(DB::table('gift_cards')->count())->toBe(0)->and(DB::table('sales')->value('status'))->toBe('void');
    ($this->regalar)();
    expect(OnlineGiftCards::outstanding($this->co->tenant->id))->toBe(['count' => 1, 'amount' => 100.0]);
});
