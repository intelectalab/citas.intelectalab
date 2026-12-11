<?php

use App\Support\Commissions;
use App\Support\SaleReceipts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->openCash($this->co);
    $this->corte = $this->servicePriced($this->co->tenant, 100, 'Corte');
    $this->tinte = $this->servicePriced($this->co->tenant, 200, 'Tinte');
    $this->clienta = $this->customer($this->co->tenant);

    $this->cupon = function (array $extra = []) {
        return $this->as($this->co->owner)->postJson('/api/coupons', $extra + [
            'code' => 'CUPON' . Str::upper(Str::random(4)), 'discount_type' => 'percent', 'discount_value' => 10,
        ])->assertCreated()->json();
    };

    $this->preview = fn (array $items, array $extra = [], $quien = null) => $this->as($quien ?? $this->co->owner)
        ->postJson('/api/pos/preview', ['branch_id' => $this->co->branch->id, 'items' => $items] + $extra);
});

describe('cupones por cliente, nuevos, servicio y sede', function () {
    it('un cupón de una vez por cliente no se usa dos veces, pero otra clienta sí puede', function () {
        $cupon = ($this->cupon)(['per_customer_limit' => 1]);
        expect($cupon['per_customer_limit'])->toBe(1);
        $this->assertContrato($cupon, 'cupones', 'Coupon');

        $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->corte->id]], ['customer_id' => $this->clienta->id, 'coupon_code' => $cupon['code']]);
        expect((float) $venta['discount'])->toBe(10.0);

        ($this->preview)([['type' => 'service', 'id' => $this->corte->id]], ['customer_id' => $this->clienta->id, 'coupon_code' => $cupon['code']])
            ->assertStatus(422)->assertJsonPath('errors.coupon_code.0', 'Este cliente ya usó ese cupón.');

        ($this->preview)([['type' => 'service', 'id' => $this->corte->id]], ['coupon_code' => $cupon['code']])
            ->assertStatus(422)->assertJsonPath('errors.coupon_code.0', 'Ese cupón es por cliente: elige primero al cliente.');

        $otra = $this->customer($this->co->tenant, 'Otra');
        ($this->preview)([['type' => 'service', 'id' => $this->corte->id]], ['customer_id' => $otra->id, 'coupon_code' => $cupon['code']])->assertOk();

        $this->as($this->co->owner)->postJson("/api/sales/{$venta['id']}/void", ['reason' => 'Error'])->assertOk();
        ($this->preview)([['type' => 'service', 'id' => $this->corte->id]], ['customer_id' => $this->clienta->id, 'coupon_code' => $cupon['code']])->assertOk();
    });

    it('el cupón de clientes nuevos no vale para quien ya compró', function () {
        $cupon = ($this->cupon)(['new_customers_only' => true]);

        ($this->preview)([['type' => 'service', 'id' => $this->corte->id]], ['customer_id' => $this->clienta->id, 'coupon_code' => $cupon['code']])->assertOk();

        $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->corte->id]], ['customer_id' => $this->clienta->id]);
        $this->pay($this->co, $venta['id'], ['method' => 'cash', 'amount' => $venta['total']])->assertOk();

        ($this->preview)([['type' => 'service', 'id' => $this->corte->id]], ['customer_id' => $this->clienta->id, 'coupon_code' => $cupon['code']])
            ->assertStatus(422)->assertJsonPath('errors.coupon_code.0', 'Ese cupón es solo para clientes nuevos, y este cliente ya compró antes.');
    });

    it('el cupón de un servicio descuenta solo esa línea, y el de una sede no vale en otra', function () {
        $cupon = ($this->cupon)(['service_ids' => [$this->tinte->id], 'discount_value' => 50]);
        $vista = ($this->preview)([['type' => 'service', 'id' => $this->corte->id], ['type' => 'service', 'id' => $this->tinte->id]], ['coupon_code' => $cupon['code']])->assertOk()->json();
        expect((float) $vista['totals']['discount'])->toBe(100.0);

        ($this->preview)([['type' => 'service', 'id' => $this->corte->id]], ['coupon_code' => $cupon['code']])
            ->assertStatus(422)->assertJsonPath('errors.coupon_code.0', 'Ese cupón vale solo para: Tinte.');

        $otraSede = $this->branch($this->co, 'Sede Norte');
        $deSede = ($this->cupon)(['branch_ids' => [$otraSede->id]]);
        ($this->preview)([['type' => 'service', 'id' => $this->corte->id]], ['coupon_code' => $deSede['code']])
            ->assertStatus(422)->assertJsonPath('errors.coupon_code.0', 'Ese cupón vale solo en Sede Norte.');
    });
});

describe('venta sin cobro por cupón', function () {
    it('un cupón del 100 % cierra la venta como venta sin cobro, sin boleta ni factura', function () {
        $cupon = ($this->cupon)(['discount_value' => 100]);

        $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->corte->id]], ['customer_id' => $this->clienta->id, 'coupon_code' => $cupon['code']]);
        $fila = $this->sale($venta['id']);

        expect($fila->status)->toBe('paid')->and((float) $fila->total)->toBe(0.0)->and((float) $fila->balance)->toBe(0.0);

        $detalle = $this->as($this->co->owner)->getJson("/api/sales/{$venta['id']}")->assertOk()->json();
        expect($detalle['status_label'])->toBe('Venta sin cobro')->and($detalle['free'])->toBeTrue();
        $this->assertContrato($detalle, 'ventas', 'SaleDetail');

        $this->as($this->co->owner)->postJson("/api/sales/{$venta['id']}/invoice", ['doc_type' => 'boleta'])
            ->assertStatus(422)->assertJsonValidationErrors('doc_type');
        expect(DB::table('invoices')->where('sale_id', $venta['id'])->exists())->toBeFalse();
    });

    it('en el cobro rápido de una cita el cupón del 100 % manda al punto de venta', function () {
        $cupon = ($this->cupon)(['discount_value' => 100]);

        expect(fn () => \App\Support\Coupons::check($this->co->tenant->id, $cupon['code'], 100))
            ->toThrow(\Illuminate\Validation\ValidationException::class);
    });
});

describe('precio a mano y líneas fuera del catálogo', function () {
    it('quien tiene el permiso cambia el precio y cobra algo fuera del catálogo; recepción no', function () {
        $items = [
            ['type' => 'service', 'id' => $this->corte->id, 'price' => 80],
            ['type' => 'custom', 'id' => (string) Str::uuid(), 'description' => 'Arreglo extra', 'price' => 10, 'quantity' => 2],
        ];

        $vista = ($this->preview)($items)->assertOk()->json();
        expect((float) $vista['totals']['subtotal'])->toBe(100.0)
            ->and((float) $vista['lines'][0]['list_price'])->toBe(100.0)
            ->and($vista['lines'][1]['type'])->toBe('custom');
        $this->assertContrato($vista, 'ventas', 'CartPreview');

        $recepcion = $this->staff($this->co, 'reception');
        ($this->preview)($items, [], $recepcion)->assertStatus(422)->assertJsonValidationErrors('items.1');
        ($this->preview)([$items[1]], [], $recepcion)->assertStatus(422)->assertJsonValidationErrors('items.0');
        ($this->preview)([$items[0]], [], $recepcion)->assertStatus(422)->assertJsonValidationErrors(['items.0' => \App\Support\Cart::NO_PRICE_PERMISSION]);
        ($this->preview)([['type' => 'service', 'id' => $this->corte->id, 'price' => 100]], [], $recepcion)->assertOk();

        $gerente = $this->staff($this->co, 'manager');
        ($this->preview)($items, [], $gerente)->assertOk();

        $venta = $this->sell($this->co, $items);
        $lineas = DB::table('sale_items')->where('sale_id', $venta['id'])->orderBy('position')->get();
        expect((float) $lineas[0]->unit_price)->toBe(80.0)
            ->and($lineas[1]->item_type)->toBe('custom')
            ->and($lineas[1]->reference_id)->toBeNull();

        $cargada = $this->as($this->co->owner)->getJson("/api/pos/sales/{$venta['id']}")->assertOk()->json();
        $carrito = $cargada;
        expect(collect($carrito['items'])->pluck('price')->all())->toBe([80, 10])
            ->and($carrito['items'][1]['description'])->toBe('Arreglo extra');

        $this->as($recepcion)->putJson("/api/pos/sales/{$venta['id']}", ['items' => [
            ['type' => 'service', 'id' => $this->corte->id, 'price' => 80],
            ['type' => 'custom', 'id' => $carrito['items'][1]['id'], 'description' => 'Arreglo extra', 'price' => 10, 'quantity' => 1],
        ]])->assertOk();
    });

    it('la línea libre pide qué es y cuánto cuesta', function () {
        ($this->preview)([['type' => 'custom', 'id' => (string) Str::uuid(), 'description' => '', 'price' => 10]])->assertStatus(422);
        ($this->preview)([['type' => 'custom', 'id' => (string) Str::uuid(), 'description' => 'Algo', 'price' => 0]])->assertStatus(422);
    });
});

describe('links de pago en Ventas', function () {
    it('lista los links con su estado, venta y cliente', function () {
        $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->corte->id]], ['customer_id' => $this->clienta->id]);
        $link = $this->as($this->co->owner)->postJson("/api/sales/{$venta['id']}/links")->assertCreated()->json();

        $vencida = $this->sell($this->co, [['type' => 'service', 'id' => $this->tinte->id]], ['customer_id' => $this->clienta->id]);
        $otro = $this->as($this->co->owner)->postJson("/api/sales/{$vencida['id']}/links")->assertCreated()->json();
        DB::table('payment_links')->where('id', $otro['id'])->update(['expires_at' => now()->subHour()]);

        $lista = $this->as($this->co->owner)->getJson('/api/payment-links')->assertOk()->json();
        $this->assertContrato($lista, 'ventas', 'PaymentLinksList');

        $fila = collect($lista['links'])->firstWhere('id', $link['id']);
        expect($fila['status'])->toBe('pending')
            ->and($fila['sale']['code'])->toBe($venta['code'])
            ->and($fila['customer']['id'])->toBe($this->clienta->id)
            ->and(collect($lista['links'])->firstWhere('id', $otro['id'])['status'])->toBe('expired')
            ->and($lista['can_cancel'])->toBeTrue();

        $profesional = $this->professional($this->co, 'Sin Ventas');
        $this->as($profesional->user)->getJson('/api/payment-links')->assertForbidden();
    });
});

describe('comprobante en PDF', function () {
    it('arma el PDF del comprobante, se descarga y va adjunto en el correo de comprobante', function () {
        $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->corte->id]], ['customer_id' => $this->clienta->id]);
        $this->pay($this->co, $venta['id'], ['method' => 'cash', 'amount' => $venta['total']])->assertOk();

        $descarga = $this->as($this->co->owner)->get("/api/sales/{$venta['id']}/receipt-pdf")->assertOk();
        expect($descarga->headers->get('Content-Type'))->toBe('application/pdf')
            ->and(str_starts_with($descarga->getContent(), '%PDF'))->toBeTrue();

        $adjunto = SaleReceipts::attachment((object) ['kind' => 'receipt', 'entity_type' => 'sale', 'entity_id' => $venta['id'], 'tenant_id' => $this->co->tenant->id]);
        expect($adjunto['mime'])->toBe('application/pdf')
            ->and($adjunto['name'])->toEndWith('.pdf')
            ->and(str_starts_with($adjunto['data'], '%PDF'))->toBeTrue()
            ->and(SaleReceipts::attachment((object) ['kind' => 'reminder', 'entity_type' => 'appointment', 'entity_id' => $venta['id'], 'tenant_id' => $this->co->tenant->id]))->toBeNull();
    });
});

describe('comisiones por asistente y propinas', function () {
    it('la regla de categoría con monto fijo paga S/ 12 por cada asistente cobrado', function () {
        $yoga = $this->servicePriced($this->co->tenant, 35, 'Yoga');
        DB::table('services')->where('id', $yoga->id)->update(['kind' => 'group', 'capacity' => 5, 'duration_minutes' => 60]);
        $categoria = DB::table('services')->where('id', $yoga->id)->value('category_id');
        $ana = $this->professional($this->co, 'Ana Instructora');
        DB::table('commission_rules')->insert(['tenant_id' => $this->co->tenant->id, 'name' => 'Clases: S/ 12 por asistente', 'kind' => 'service', 'category_id' => $categoria, 'percent' => 0, 'fixed' => 12, 'active' => true]);
        DB::table('commission_rules')->insert(['tenant_id' => $this->co->tenant->id, 'name' => 'Corte', 'kind' => 'service', 'service_id' => $this->corte->id, 'percent' => 0, 'fixed' => 0, 'active' => true]);
        Commissions::flush();

        $clase = $this->as($this->co->owner)->postJson('/api/classes', [
            'service_id' => $yoga->id, 'professional_id' => $ana->id, 'branch_id' => $this->co->branch->id,
            'date' => $this->workday($this->co->tenant)->format('Y-m-d'), 'time' => '18:00',
        ])->assertCreated()->json('class');

        foreach (['Uno', 'Dos'] as $nombre) {
            $alumna = $this->customer($this->co->tenant, $nombre);
            $this->as($this->co->owner)->postJson("/api/classes/{$clase['id']}/enrollments", ['customer_id' => $alumna->id])->assertCreated();
            $id = DB::table('class_enrollments')->where('class_session_id', $clase['id'])->where('customer_id', $alumna->id)->value('id');
            $venta = $this->as($this->co->owner)->postJson("/api/class-enrollments/{$id}/charge")->assertOk()->json('result.sale');
            $this->pay($this->co, $venta['id'], ['method' => 'cash', 'amount' => $venta['total']])->assertOk();
        }

        $comisiones = DB::table('commission_entries')->where('professional_id', $ana->id)->where('source', 'sale')->get();
        expect($comisiones)->toHaveCount(2)
            ->and($comisiones->pluck('amount')->map(fn ($v) => (float) $v)->all())->toBe([12.0, 12.0]);
    });

    it('la propina va al profesional que atendió y aparece en sus comisiones', function () {
        $this->setRules($this->co->tenant, ['pos.tips_enabled' => true]);
        $beto = $this->professional($this->co, 'Beto Barbero', 40);
        $cami = $this->professional($this->co, 'Cami Colorista', 40);

        $vista = ($this->preview)([['type' => 'service', 'id' => $this->corte->id, 'professional_id' => $beto->id]], ['tip' => 10])->assertOk()->json();
        expect($vista['tip_professional']['id'])->toBe($beto->id);

        $venta = $this->sell($this->co, [
            ['type' => 'service', 'id' => $this->corte->id, 'professional_id' => $beto->id],
            ['type' => 'service', 'id' => $this->tinte->id, 'professional_id' => $cami->id],
        ], ['tip' => 15, 'tip_professional_id' => $cami->id]);
        expect($this->sale($venta['id'])->tip_professional_id)->toBe($cami->id);

        $this->pay($this->co, $venta['id'], ['method' => 'cash', 'amount' => $venta['total']])->assertOk();

        $propina = DB::table('commission_entries')->where('sale_id', $venta['id'])->where('source', 'tip')->first();
        expect($propina->professional_id)->toBe($cami->id)
            ->and((float) $propina->amount)->toBe(15.0)
            ->and($propina->kind)->toBe('tip');

        $detalle = $this->as($this->co->owner)->getJson("/api/sales/{$venta['id']}")->assertOk()->json();
        expect($detalle['tip_professional']['name'])->toBe('Cami Colorista');

        $lista = $this->as($this->co->owner)->getJson('/api/commissions')->assertOk()->json();
        $this->assertContrato($lista, 'comisiones', 'CommissionsData');

        $otraSede = $this->branch($this->co, 'Sede Lejos');
        $lejos = $this->professional($this->co, 'Lejos', 0, $otraSede);
        ($this->preview)([['type' => 'service', 'id' => $this->corte->id]], ['tip' => 5, 'tip_professional_id' => $lejos->id])
            ->assertStatus(422)->assertJsonValidationErrors('tip_professional_id');
    });
});

it('los reportes de Caja e Inventario se ven sin Analítica avanzada', function () {
    $co = $this->company(['modules_off' => ['reports_adv']]);
    $datos = $this->as($co->owner)->getJson('/api/reports?tab=cash')->assertOk()->json();
    expect($datos['tab'])->toBe('cash')->and($datos['locked'])->toBeFalse()->and($datos['data'])->not->toBeNull();

    $pestanas = collect($datos['tabs'])->keyBy('key');
    expect($pestanas['cash']['locked'])->toBeFalse()
        ->and($pestanas['customers']['locked'])->toBeTrue();
});
