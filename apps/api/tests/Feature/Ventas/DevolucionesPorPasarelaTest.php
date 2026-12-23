<?php

use App\Support\PaymentLinks;
use App\Support\Payments\NiubizPaymentProvider;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company();
    $this->clienta = $this->customer($this->co->tenant, 'Rosa', 'Quispe');
    $this->servicio = $this->servicePriced($this->co->tenant, 118, 'Tratamiento');
    $this->pasarela = (object) ['mp' => 'ok', 'culqi' => 'ok', 'culqiDevuelto' => 0, 'pedidos' => []];
    $estado = $this->pasarela;

    foreach (['mercadopago', 'culqi'] as $proveedor) {
        DB::table('tenant_integrations')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'kind' => 'payments', 'provider' => $proveedor, 'mode' => 'sandbox',
            'credentials' => Crypt::encryptString(json_encode(['secret_key' => 'prueba', 'public_key' => 'prueba'])),
            'settings' => json_encode(['currency' => 'PEN']), 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    Http::fake(function (HttpRequest $pedido) use ($estado) {
        $ruta = parse_url($pedido->url(), PHP_URL_PATH);
        $responder = fn (string $modo, array $ok) => match ($modo) {
            'corte'   => throw new ConnectionException('cURL error 28: Operation timed out'),
            'rechazo' => Http::response(['message' => 'saldo insuficiente', 'user_message' => 'saldo insuficiente'], 400),
            default   => Http::response($ok, 201),
        };

        if (str_ends_with($ruta, '/refund')) {
            $estado->pedidos[] = ['mp', (float) ($pedido['transactions'][0]['amount'] ?? 0), $pedido->header('X-Idempotency-Key')[0] ?? null];

            return $responder($estado->mp, ['id' => 'ORD1', 'transactions' => ['refunds' => [['id' => 'REF' . count($estado->pedidos)]]]]);
        }

        if (str_ends_with($ruta, '/refunds')) {
            $estado->pedidos[] = ['culqi', $pedido['amount'] / 100, null];

            return $responder($estado->culqi, ['id' => 'ref_' . count($estado->pedidos)]);
        }

        if (str_contains($ruta, '/charges/')) {
            return Http::response(['id' => 'chr_1', 'amount' => 11800, 'amount_refunded' => $estado->culqiDevuelto]);
        }

        return Http::response(['id' => 'ORD1', 'status' => 'processed', 'total_paid_amount' => '999.00', 'transactions' => ['payments' => [['id' => 'PAY-1']]]]);
    });

    $this->cobrar = function (string $ventaId, string $proveedor, float $monto, string $referencia): array {
        $venta = DB::table('sales')->where('id', $ventaId)->first();
        $link = PaymentLinks::forSale($this->co->tenant, $venta, $this->co->owner, $monto);
        DB::table('payment_links')->where('id', $link->id)->update(['provider' => $proveedor, 'external_id' => $referencia]);

        return PaymentLinks::handle($proveedor, ['event_id' => 'evt-' . Str::random(8), 'type' => 'payment.approved', 'reference' => $referencia, 'external_id' => $referencia, 'amount' => $monto], $this->co->tenant->id);
    };

    $this->vender = fn () => $this->sell($this->co, [['type' => 'service', 'id' => $this->servicio->id]], ['customer_id' => $this->clienta->id]);
    $this->devolver = fn (string $id, float $monto, array $mas = []) => $this->as($this->co->owner)->postJson("/api/sales/{$id}/refunds", $mas + ['amount' => $monto, 'method' => 'gateway', 'reason' => 'Se arrepintió']);
    $this->terminar = fn (string $id, array $datos = []) => $this->as($this->co->owner)->postJson("/api/sales/{$id}/refunds/finish", $datos);
    $this->devuelto = fn (string $id) => money(DB::table('sale_refunds')->where('sale_id', $id)->sum('amount'));

    $this->fallar = (object) ['cuando' => 'nunca'];
    $falla = $this->fallar;
    DB::listen(function (QueryExecuted $consulta) use ($falla, $estado) {
        if (str_starts_with($consulta->sql, 'insert into "sale_refunds"') && ($falla->cuando === 'siempre' || ($falla->cuando === 'despues' && $estado->pedidos))) {
            throw new RuntimeException('Falla provocada al anotar.');
        }
    });
});

it('si algo falla después de que la pasarela aceptó, queda constancia y se termina sin pedir el dinero otra vez', function () {
    $venta = ($this->vender)();
    ($this->cobrar)($venta['id'], 'mercadopago', 118, 'ORD1');
    $this->fallar->cuando = 'despues';

    ($this->devolver)($venta['id'], 18)->assertStatus(409)->assertJsonPath('code', 'REFUND_NOT_REGISTERED');

    expect($this->pasarela->pedidos)->toHaveCount(1)
        ->and(($this->devuelto)($venta['id']))->toBe(0.0)
        ->and(DB::table('gateway_refunds')->where('sale_id', $venta['id'])->value('status'))->toBe('succeeded')
        ->and(DB::table('user_notifications')->where('type', 'payment.refund_unfinished')->where('user_id', $this->co->owner->id)->exists())->toBeTrue();

    $detalle = $this->as($this->co->owner)->getJson("/api/sales/{$venta['id']}")->assertOk()->json('refund_open');
    expect($detalle['state'])->toBe('to_register')->and($detalle['can_finish'])->toBeTrue();

    $this->fallar->cuando = 'nunca';
    ($this->devolver)($venta['id'], 18, ['method' => 'card'])->assertStatus(422);
    ($this->devolver)($venta['id'], 30)->assertStatus(422);
    ($this->terminar)($venta['id'])->assertOk()->assertJsonPath('refund_open', null);

    expect($this->pasarela->pedidos)->toHaveCount(1)
        ->and(($this->devuelto)($venta['id']))->toBe(18.0)
        ->and(money(DB::table('sales')->where('id', $venta['id'])->value('paid')))->toBe(100.0)
        ->and(DB::table('payments')->where('sale_id', $venta['id'])->where('method', 'gateway')->value('external_reference'))->toBe('REF1');
    ($this->terminar)($venta['id'])->assertStatus(409);
});

it('si la devolución no se podría anotar, no se pide el dinero a la pasarela', function () {
    $venta = ($this->vender)();
    ($this->cobrar)($venta['id'], 'mercadopago', 118, 'ORD1');
    $this->fallar->cuando = 'siempre';

    ($this->devolver)($venta['id'], 18)->assertStatus(500);

    expect($this->pasarela->pedidos)->toBe([])->and(DB::table('gateway_refunds')->count())->toBe(0);
});

it('Mercado Pago recibe la misma clave al reintentar y otra para una segunda devolución igual', function () {
    $venta = ($this->vender)();
    ($this->cobrar)($venta['id'], 'mercadopago', 118, 'ORD1');
    $this->pasarela->mp = 'corte';

    ($this->devolver)($venta['id'], 18)->assertStatus(409)->assertJsonPath('code', 'REFUND_UNCERTAIN');
    expect(($this->devuelto)($venta['id']))->toBe(0.0);

    $this->pasarela->mp = 'ok';
    ($this->devolver)($venta['id'], 18)->assertOk();
    ($this->devolver)($venta['id'], 18)->assertOk();
    $claves = array_column($this->pasarela->pedidos, 2);

    expect($claves)->toHaveCount(3)
        ->and($claves[0])->not->toBeNull()->toBe($claves[1])
        ->and($claves[2])->not->toBe($claves[0])
        ->and(($this->devuelto)($venta['id']))->toBe(36.0);
});

it('un reintento que la pasarela no acepta sigue siendo incierto, no un rechazo', function () {
    $venta = ($this->vender)();
    ($this->cobrar)($venta['id'], 'mercadopago', 118, 'ORD1');
    $this->pasarela->mp = 'corte';
    ($this->devolver)($venta['id'], 18)->assertStatus(409);
    $this->pasarela->mp = 'rechazo';
    ($this->terminar)($venta['id'])->assertStatus(409)->assertJsonPath('code', 'REFUND_UNCERTAIN');

    expect(DB::table('gateway_refunds')->where('sale_id', $venta['id'])->value('status'))->toBe('uncertain');
});

it('un corte con Culqi se consulta y nunca se vuelve a pedir solo', function () {
    $venta = ($this->vender)();
    ($this->cobrar)($venta['id'], 'culqi', 118, 'chr_1');
    $this->pasarela->culqi = 'corte';
    ($this->devolver)($venta['id'], 18)->assertStatus(409);
    ($this->terminar)($venta['id'])->assertStatus(409)->assertJsonPath('code', 'REFUND_UNCERTAIN');
    expect($this->pasarela->pedidos)->toHaveCount(1);

    $this->pasarela->culqiDevuelto = 1800;
    ($this->terminar)($venta['id'])->assertOk();

    expect($this->pasarela->pedidos)->toHaveCount(1)->and(($this->devuelto)($venta['id']))->toBe(18.0);
});

it('una persona confirma si el dinero salió o no cuando la pasarela no lo dice', function () {
    $sale = ($this->vender)();
    ($this->cobrar)($sale['id'], 'culqi', 118, 'chr_1');
    $this->pasarela->culqi = 'corte';
    ($this->devolver)($sale['id'], 18)->assertStatus(409);
    ($this->terminar)($sale['id'], ['gone' => false])->assertOk()->assertJsonPath('refund_open', null);
    expect(($this->devuelto)($sale['id']))->toBe(0.0);

    ($this->devolver)($sale['id'], 20)->assertStatus(409);
    ($this->terminar)($sale['id'], ['gone' => true])->assertOk()->assertJsonPath('refund_open', null);

    expect(($this->devuelto)($sale['id']))->toBe(20.0)
        ->and($this->pasarela->pedidos)->toHaveCount(2)
        ->and(DB::table('audit_events')->where('entity_id', $sale['id'])->where('action', 'refund.checked')->count())->toBe(2);
});

it('reparte la devolución entre los cobros, cada uno con su pasarela y hasta su saldo', function () {
    $venta = ($this->vender)();
    ($this->cobrar)($venta['id'], 'culqi', 50, 'chr_1');
    $this->travel(1)->minutes();
    ($this->cobrar)($venta['id'], 'mercadopago', 68, 'ORD1');

    ($this->devolver)($venta['id'], 60)->assertOk();
    ($this->devolver)($venta['id'], 58)->assertOk();

    expect(array_map(fn ($p) => [$p[0], $p[1]], $this->pasarela->pedidos))->toEqual([['mp', 60.0], ['mp', 8.0], ['culqi', 50.0]])
        ->and($this->sale($venta['id'])->status)->toBe('refunded')
        ->and(DB::table('payments')->where('sale_id', $venta['id'])->where('method', 'gateway')->count())->toBe(3)
        ->and(money(PaymentLinks::gatewayPaid($venta['id'])))->toBe(0.0);
});

it('si una parte sale y otra no, anota lo que salió y dice cuánto falta', function () {
    $venta = ($this->vender)();
    ($this->cobrar)($venta['id'], 'culqi', 50, 'chr_1');
    $this->travel(1)->minutes();
    ($this->cobrar)($venta['id'], 'mercadopago', 68, 'ORD1');
    $this->pasarela->culqi = 'rechazo';

    $respuesta = ($this->devolver)($venta['id'], 118)->assertOk()->json();

    expect($respuesta['refund_notice'])->toContain('68')->toContain('Faltan')->toContain('50')
        ->and($respuesta['refund_open'])->toBeNull()
        ->and(($this->devuelto)($venta['id']))->toBe(68.0)
        ->and($this->sale($venta['id'])->status)->toBe('partially_refunded');

    $this->pasarela->culqi = 'ok';
    ($this->devolver)($venta['id'], 50)->assertOk();
    expect($this->sale($venta['id'])->status)->toBe('refunded');
});

it('una devolución por aprobar que quedó a medias no se rechaza y se termina al aprobarla', function () {
    $this->setRules($this->co->tenant, ['pos.refund_approval_over' => 10]);
    $venta = ($this->vender)();
    ($this->cobrar)($venta['id'], 'mercadopago', 118, 'ORD1');
    $gerente = $this->staff($this->co, 'manager');
    $pedido = $this->as($gerente)->postJson("/api/sales/{$venta['id']}/refunds", ['amount' => 18, 'method' => 'gateway', 'reason' => 'x'])->assertStatus(202)->json('refund_requests.0.id');
    $this->fallar->cuando = 'despues';

    $this->as($this->co->owner)->postJson("/api/refund-requests/{$pedido}/approve")->assertStatus(409);
    $this->fallar->cuando = 'nunca';
    $this->as($this->co->owner)->postJson("/api/refund-requests/{$pedido}/reject", ['notes' => 'no'])->assertStatus(409);
    $this->as($gerente)->postJson("/api/sales/{$venta['id']}/refunds/finish")->assertForbidden();
    ($this->terminar)($venta['id'])->assertOk();

    expect($this->pasarela->pedidos)->toHaveCount(1)
        ->and(DB::table('refund_requests')->where('id', $pedido)->value('status'))->toBe('approved')
        ->and(($this->devuelto)($venta['id']))->toBe(18.0);
});

it('si la devolución automática falla, avisa al personal y no le dice al cliente que ya se devolvió', function (string $modo) {
    $venta = ($this->vender)();
    $link = PaymentLinks::forSale($this->co->tenant, DB::table('sales')->where('id', $venta['id'])->first(), $this->co->owner);
    DB::table('payment_links')->where('id', $link->id)->update(['provider' => 'mercadopago', 'external_id' => 'ORD1']);
    $this->pay($this->co, $venta['id'], ['method' => 'card', 'amount' => 118])->assertOk();
    $this->pasarela->mp = $modo;

    $resultado = PaymentLinks::handle('mercadopago', ['event_id' => 'evt-x', 'type' => 'payment.approved', 'reference' => 'ORD1', 'external_id' => 'ORD1', 'amount' => 118], $this->co->tenant->id);
    $aviso = DB::table('user_notifications')->where('type', 'payment.refund_by_hand')->where('user_id', $this->co->owner->id)->first();

    expect($resultado['status'])->toBe('to_refund')
        ->and($resultado['message'])->not->toContain('se devolvió')
        ->and($aviso?->body)->toContain('Mercado Pago')
        ->and($aviso->entity_id)->toBe($venta['id']);
})->with(['rechazo', 'corte']);

it('la serie empieza en el número elegido y no vuelve atrás', function () {
    $guardar = fn (array $datos) => $this->as($this->co->owner)->putJson('/api/integrations/invoicing/series/number', $datos + ['key' => 'boleta', 'serie' => 'B001']);
    $guardar(['next_number' => 1501])->assertOk();

    $venta = ($this->vender)();
    $this->pay($this->co, $venta['id'], ['method' => 'card', 'amount' => 118])->assertOk();
    expect((int) DB::table('invoices')->where('sale_id', $venta['id'])->value('number'))->toBe(1501);

    $guardar(['next_number' => 1501])->assertStatus(422)->assertJsonValidationErrors('next_number');
    $guardar(['next_number' => 10])->assertStatus(422);
    $guardar(['next_number' => 5, 'serie' => 'B999'])->assertStatus(422)->assertJsonValidationErrors('serie');

    DB::table('invoice_series')->where('tenant_id', $this->co->tenant->id)->where('serie', 'B001')->update(['next_number' => 1]);
    $guardar(['next_number' => 900])->assertStatus(422);

    $boleta = collect($this->as($this->co->owner)->getJson('/api/integrations/invoicing')->json('numbering'))->firstWhere('key', 'boleta');
    expect($boleta['next_number'])->toBe(1502)
        ->and(DB::table('audit_events')->where('tenant_id', $this->co->tenant->id)->where('action', 'settings.changed')->where('entity_label', 'Series de comprobantes')->count())->toBe(1);
});

it('avisa a otros sistemas de cada pago, también los parciales, y del comprobante aceptado', function () {
    DB::table('webhook_endpoints')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'url' => 'https://ejemplo.test/aviso', 'secret' => Crypt::encryptString('x'),
        'events' => json_encode(['payment.succeeded', 'invoice.accepted', 'sale.paid']), 'active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $venta = ($this->vender)();
    ($this->cobrar)($venta['id'], 'mercadopago', 50, 'ORD1');
    $this->pay($this->co, $venta['id'], ['method' => 'card', 'amount' => 68])->assertOk();

    $avisos = DB::table('webhook_deliveries')->where('tenant_id', $this->co->tenant->id)->get()->groupBy('event');
    $pagos = $avisos['payment.succeeded']->map(fn ($a) => json_decode($a->payload, true)['data']);

    expect($pagos->pluck('amount')->map(fn ($m) => (float) $m)->sort()->values()->all())->toBe([50.0, 68.0])
        ->and($pagos->pluck('sale_id')->unique()->all())->toBe([$venta['id']])
        ->and($avisos['sale.paid'])->toHaveCount(1)
        ->and($avisos['invoice.accepted'])->toHaveCount(1)
        ->and(json_decode($avisos['invoice.accepted'][0]->payload, true)['data'])->toMatchArray(['doc_type' => 'boleta', 'simulated' => true]);
});

it('los números de compra de Niubiz no se repiten ni en el mismo segundo', function () {
    $this->freezeTime();
    $numeros = collect(range(1, 300))->map(fn () => NiubizPaymentProvider::purchaseNumber());

    expect($numeros->unique()->count())->toBe(300)->and($numeros->every(fn ($n) => preg_match('/^\d{12}$/', $n) === 1))->toBeTrue();
});

it('el texto del adelanto va en minúscula dentro de una frase y en mayúscula cuando va solo', function () {
    $venta = ($this->vender)();
    $link = PaymentLinks::forSale($this->co->tenant, DB::table('sales')->where('id', $venta['id'])->first(), $this->co->owner, 20);

    expect($link->description)->toStartWith('adelanto de la venta')->and(PaymentLinks::present($link)['description'])->toStartWith('Adelanto de la venta');
});
