<?php

use App\Support\PaymentLinks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->co = $this->company();
    DB::table('companies')->where('tenant_id', $this->co->tenant->id)->update(['tax_id' => '20123456789']);
    $this->servicio = $this->servicePriced($this->co->tenant, 80, 'Limpieza facial');
    $this->clienta = $this->customer($this->co->tenant, 'Rosa', 'Quispe');

    $this->linkFor = function () {
        $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->servicio->id]], ['customer_id' => $this->clienta->id]);
        $link = $this->as($this->co->owner)->postJson("/api/sales/{$venta['id']}/links")->assertCreated()->json();
        $this->app['auth']->forgetGuards();

        return [$venta, DB::table('payment_links')->where('id', $link['id'])->first()];
    };
});

describe('modo simulado', function () {
    it('aprobar deja el pago por confirmar y el aviso simulado lo confirma después, como una pasarela real', function () {
        [$venta, $link] = ($this->linkFor)();
        expect($link->provider)->toBe('simulated');

        $res = $this->postJson("/api/pay/{$link->token}/simulate", ['result' => 'approved'])->assertOk();
        expect($res->json('result.status'))->toBe('confirming')
            ->and($res->json('link.status'))->toBe('confirming')
            ->and($res->json('link.status_label'))->toBe('Pago recibido: por confirmar');

        expect(DB::table('payment_links')->where('id', $link->id)->value('status'))->toBe('paid')
            ->and(DB::table('payments')->where('sale_id', $venta['id'])->where('status', 'confirmed')->count())->toBe(1);

        $aviso = DB::table('payment_webhooks')->where('tenant_id', $this->co->tenant->id)->where('provider', 'simulated')->first();
        expect($aviso)->not->toBeNull()
            ->and($aviso->status)->toBe('processed')
            ->and(DB::table('payment_events')->where('payment_link_id', $link->id)->pluck('event')->all())->toContain('payment.received', 'payment.approved');
    });

    it('un aviso repetido no duplica el pago', function () {
        [$venta, $link] = ($this->linkFor)();
        $event = ['event_id' => 'evt_repetido_1', 'type' => 'payment.approved', 'reference' => $link->token, 'amount' => 80.0];
        PaymentLinks::markConfirming($link, 'simulated', $event);

        $first = PaymentLinks::sendSimulatedNotice($this->co->tenant->id, $event);
        $second = PaymentLinks::sendSimulatedNotice($this->co->tenant->id, $event);

        expect($first['status'])->toBe('paid')
            ->and($second['status'])->toBe('duplicate')
            ->and(DB::table('payments')->where('sale_id', $venta['id'])->count())->toBe(1)
            ->and((int) DB::table('payment_webhooks')->where('provider', 'simulated')->where('event_key', 'evt_repetido_1')->value('repeats'))->toBe(1);
    });

    it('un aviso con firma falsa se rechaza y no confirma nada', function () {
        [, $link] = ($this->linkFor)();
        PaymentLinks::markConfirming($link, 'simulated', ['event_id' => 'evt_x', 'type' => 'payment.approved', 'reference' => $link->token, 'amount' => 80.0]);

        $this->postJson("/api/webhooks/payments/simulated/{$this->co->tenant->id}", ['event_id' => 'evt_falso', 'type' => 'payment.approved', 'reference' => $link->token, 'amount' => 80], ['X-Signature' => 'mala'])
            ->assertStatus(400);

        expect(DB::table('payment_links')->where('id', $link->id)->value('status'))->toBe('confirming')
            ->and(DB::table('payment_webhooks')->where('event_key', 'evt_falso')->value('status'))->toBe('rejected');
    });

    it('rechazar sigue siendo inmediato y deja el link esperando', function () {
        [, $link] = ($this->linkFor)();
        $this->postJson("/api/pay/{$link->token}/simulate", ['result' => 'rejected'])->assertOk()->assertJsonPath('result.status', 'rejected');
        expect(DB::table('payment_links')->where('id', $link->id)->value('status'))->toBe('pending');
    });
});

describe('Culqi', function () {
    beforeEach(function () {
        $this->charge = null;
        Http::fake(['https://api.culqi.com/v2/*' => fn ($r) => $this->charge
            ? Http::response($this->charge, $r->method() === 'POST' ? 201 : 200)
            : Http::response(['object' => 'list', 'data' => []])]);
        $this->as($this->co->owner)->putJson('/api/integrations/payments', ['provider' => 'culqi', 'public_key' => 'pk_test_abc', 'secret_key' => 'sk_test_abc'])->assertOk();
        $this->app['auth']->forgetGuards();
    });

    it('el cobro aprobado queda por confirmar y solo el aviso de Culqi lo confirma, sin duplicar', function () {
        [$venta, $link] = ($this->linkFor)();
        $this->charge = ['object' => 'charge', 'id' => 'chr_test_aviso', 'amount' => 8000, 'outcome' => ['type' => 'venta_exitosa']];

        $this->postJson("/api/pay/{$link->token}/culqi", ['token' => 'tkn_test_1'])->assertOk()->assertJsonPath('result.status', 'confirming');
        expect(DB::table('payment_links')->where('id', $link->id)->value('status'))->toBe('confirming')
            ->and(DB::table('payments')->where('sale_id', $venta['id'])->count())->toBe(0);

        $this->postJson("/api/pay/{$link->token}/check")->assertOk();
        expect(DB::table('payment_links')->where('id', $link->id)->value('status'))->toBe('confirming');

        $aviso = ['id' => 'evt_culqi_1', 'type' => 'charge.creation.succeeded', 'data' => json_encode($this->charge)];
        $this->postJson("/api/webhooks/payments/culqi/{$this->co->tenant->id}", $aviso)->assertOk()->assertJsonPath('status', 'paid');
        $this->postJson("/api/webhooks/payments/culqi/{$this->co->tenant->id}", $aviso)->assertOk()->assertJsonPath('status', 'duplicate');

        expect(DB::table('payment_links')->where('id', $link->id)->value('status'))->toBe('paid')
            ->and(DB::table('payments')->where('sale_id', $venta['id'])->where('status', 'confirmed')->count())->toBe(1);
    });

    it('si el aviso no llega, la revisión automática lo confirma pasada media hora', function () {
        [$venta, $link] = ($this->linkFor)();
        $this->charge = ['object' => 'charge', 'id' => 'chr_test_tarde', 'amount' => 8000, 'outcome' => ['type' => 'venta_exitosa']];
        $this->postJson("/api/pay/{$link->token}/culqi", ['token' => 'tkn_test_2'])->assertOk();

        expect(PaymentLinks::checkConfirming())->toBe(0);
        $this->travel(PaymentLinks::CONFIRM_GRACE_MINUTES + 1)->minutes();
        expect(PaymentLinks::checkConfirming())->toBe(1)
            ->and(DB::table('payment_links')->where('id', $link->id)->value('status'))->toBe('paid')
            ->and(DB::table('payments')->where('sale_id', $venta['id'])->count())->toBe(1);
    });
});

describe('Niubiz (sin avisos: consulta de estado)', function () {
    beforeEach(function () {
        $this->niubiz = 'https://apisandbox.vnforappstest.com';
        Http::fake([$this->niubiz . '/api.security/v1/security' => Http::response('eyJ.token.niubiz', 201)]);
        $this->as($this->co->owner)->putJson('/api/integrations/payments', [
            'provider' => 'niubiz', 'mode' => 'sandbox', 'public_key' => '456879852', 'username' => 'integraciones@niubiz.com.pe', 'secret_key' => '_7z3@8fF',
        ])->assertOk();
        $this->app['auth']->forgetGuards();
    });

    it('tras autorizar consulta el estado a Niubiz y recién ahí confirma', function () {
        [$venta, $link] = ($this->linkFor)();
        $this->postJson("/api/pay/{$link->token}/start")->assertOk();
        $purchase = DB::table('payment_links')->where('id', $link->id)->value('external_id');

        $authorized = ['order' => ['purchaseNumber' => $purchase, 'amount' => 80, 'transactionId' => '993200077'], 'dataMap' => ['ACTION_CODE' => '000', 'STATUS' => 'Authorized', 'TRANSACTION_ID' => '993200077']];
        Http::fake([
            $this->niubiz . '/api.security/v1/security' => Http::response('eyJ.token.niubiz', 201),
            $this->niubiz . '/api.authorization/v3/authorization/ecommerce/456879852' => Http::response($authorized),
            $this->niubiz . '/api.authorization/v3/retrieve/purchase/456879852/' . $purchase => Http::response($authorized),
        ]);

        $this->post("/api/pay/{$link->token}/niubiz", ['transactionToken' => 'ABCDEF1234567890ABCDEF1234567890'])->assertRedirect();

        Http::assertSent(fn ($r) => str_contains($r->url(), 'retrieve/purchase') && $r->method() === 'GET');
        expect(DB::table('payment_links')->where('id', $link->id)->value('status'))->toBe('paid')
            ->and(DB::table('payments')->where('sale_id', $venta['id'])->value('external_reference'))->toBe('993200077');
    });

    it('si la consulta todavía no lo confirma, queda por confirmar y la revisión de cada minuto lo cierra', function () {
        [$venta, $link] = ($this->linkFor)();
        $this->postJson("/api/pay/{$link->token}/start")->assertOk();
        $purchase = DB::table('payment_links')->where('id', $link->id)->value('external_id');
        $authorized = ['order' => ['purchaseNumber' => $purchase, 'amount' => 80, 'transactionId' => '993200088'], 'dataMap' => ['ACTION_CODE' => '000', 'STATUS' => 'Authorized', 'TRANSACTION_ID' => '993200088']];

        Http::fake([
            $this->niubiz . '/api.security/v1/security' => Http::response('eyJ.token.niubiz', 201),
            $this->niubiz . '/api.authorization/v3/authorization/ecommerce/456879852' => Http::response($authorized),
            $this->niubiz . '/api.authorization/v3/retrieve/purchase/*' => Http::sequence()->push(['errorCode' => 404], 404)->push($authorized),
        ]);

        $this->post("/api/pay/{$link->token}/niubiz", ['transactionToken' => 'ABCDEF1234567890ABCDEF1234567890'])->assertRedirect();
        expect(DB::table('payment_links')->where('id', $link->id)->value('status'))->toBe('confirming')
            ->and(DB::table('payments')->where('sale_id', $venta['id'])->count())->toBe(0);

        expect(PaymentLinks::checkConfirming())->toBe(1)
            ->and(DB::table('payment_links')->where('id', $link->id)->value('status'))->toBe('paid');
    });
});

describe('adelanto al reservar', function () {
    it('mientras el pago se confirma, el horario sigue apartado aunque pasen los 10 minutos, y el aviso confirma la cita', function () {
        DB::table('services')->where('id', $this->servicio->id)->update(['duration_minutes' => 60, 'online_booking' => true, 'requires_deposit' => true, 'deposit_type' => 'percent', 'deposit_value' => 30]);
        $ana = $this->professional($this->co, 'Ana Torres');
        $marta = $this->customer($this->co->tenant, 'Marta', 'Quispe');
        $dia = substr($this->at($this->co->tenant, '10:00'), 0, 10);
        $reservar = fn ($quien) => $this->as($quien)->postJson('/api/portal/appointments', [
            'service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'professional_id' => $ana->id, 'starts_at' => "{$dia}T10:00",
        ]);

        $token = $reservar($this->clienta)->assertStatus(202)->json('deposit.token');
        $this->app['auth']->forgetGuards();
        $link = DB::table('payment_links')->where('token', $token)->first();
        $event = ['event_id' => 'evt_adelanto_1', 'type' => 'payment.approved', 'reference' => $token, 'amount' => (float) $link->amount];
        PaymentLinks::markConfirming($link, 'simulated', $event);

        $this->travel(20)->minutes();
        $reservar($marta)->assertStatus(409);
        $this->app['auth']->forgetGuards();

        PaymentLinks::sendSimulatedNotice($this->co->tenant->id, $event);
        expect(DB::table('appointments')->where('customer_id', $this->clienta->id)->value('status'))->toBe('confirmed');
    });
});
