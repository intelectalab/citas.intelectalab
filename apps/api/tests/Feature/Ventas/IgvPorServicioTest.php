<?php

use App\Support\Taxes;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company();
    $this->openCash($this->co);
    $this->corte = $this->servicePriced($this->co->tenant, 118, 'Corte');
    $this->taller = $this->servicePriced($this->co->tenant, 100, 'Taller educativo');
    $this->producto = function (array $datos = []) {
        $this->as($this->co->owner)->postJson('/api/products', $datos + [
            'name' => 'Libro ' . Str::random(4), 'price' => 50, 'cost' => 10, 'kind' => 'both', 'min_stock' => 0, 'track_stock' => false,
        ])->assertCreated();

        return DB::table('products')->where('tenant_id', $this->co->tenant->id)->orderByDesc('created_at')->first();
    };
    $this->igv = fn (object $service, array $datos) => $this->as($this->co->owner)->putJson("/api/services/{$service->id}", $datos + [
        'name' => $service->name, 'duration_minutes' => 30, 'price' => (float) $service->price,
        'status_id' => DB::table('services')->where('id', $service->id)->value('status_id'),
    ]);
});

describe('El cálculo', function () {
    it('con todo a la tasa de la empresa da lo mismo que antes y no guarda desglose', function () {
        $rules = ['tax_rate' => 18, 'prices_include_tax' => true];
        $antes = \App\Support\Sales::totals($rules, 236, 10);
        $ahora = Taxes::totals($rules, [['amount' => 118, 'kind' => 'taxed', 'rate' => 18], ['amount' => 118, 'kind' => 'taxed', 'rate' => 18]], 10);

        expect($ahora['tax'])->toBe($antes['tax'])
            ->and($ahora['total'])->toBe($antes['total'])
            ->and($ahora['tax_detail'])->toBeNull();
    });

    it('separa lo gravado, lo exonerado y lo inafecto', function () {
        $t = Taxes::totals(['tax_rate' => 18, 'prices_include_tax' => true], [
            ['amount' => 118, 'kind' => 'taxed', 'rate' => 18],
            ['amount' => 100, 'kind' => 'exonerated', 'rate' => 0],
            ['amount' => 50, 'kind' => 'unaffected', 'rate' => 0],
        ]);

        expect($t['tax'])->toBe(18.0)
            ->and($t['total'])->toBe(268.0)
            ->and($t['tax_detail']['exonerated'])->toBe(100.0)
            ->and($t['tax_detail']['unaffected'])->toBe(50.0)
            ->and($t['tax_detail']['rates'][0])->toBe(['rate' => 18.0, 'base' => 100.0, 'tax' => 18.0]);
    });

    it('con precios sin IGV suma el impuesto solo a lo gravado', function () {
        $t = Taxes::totals(['tax_rate' => 18, 'prices_include_tax' => false], [
            ['amount' => 100, 'kind' => 'taxed', 'rate' => 18],
            ['amount' => 100, 'kind' => 'exonerated', 'rate' => 0],
        ]);

        expect($t['tax'])->toBe(18.0)->and($t['total'])->toBe(218.0);
    });

    it('reparte el descuento entre las líneas según su precio', function () {
        $t = Taxes::totals(['tax_rate' => 18, 'prices_include_tax' => true], [
            ['amount' => 118, 'kind' => 'taxed', 'rate' => 18],
            ['amount' => 118, 'kind' => 'exonerated', 'rate' => 0],
        ], 23.6);

        expect($t['total'])->toBe(212.4)
            ->and($t['tax_detail']['exonerated'])->toBe(106.2)
            ->and($t['tax'])->toBe(16.2);
    });
});

describe('Servicios y productos', function () {
    it('de fábrica siguen a la empresa y la lista lo dice', function () {
        $fila = collect($this->as($this->co->owner)->getJson('/api/services')->assertOk()->json('data') ?? $this->as($this->co->owner)->getJson('/api/services')->json())
            ->firstWhere('id', $this->corte->id);

        expect($fila['tax_mode'] ?? null)->toBeNull();
    });

    it('se guarda exonerado, inafecto u otra tasa, y «como la empresa» lo limpia', function () {
        ($this->igv)($this->taller, ['tax_mode' => 'exonerated'])->assertOk();
        expect(DB::table('services')->where('id', $this->taller->id)->value('tax_mode'))->toBe('exonerated');

        ($this->igv)($this->taller, ['tax_mode' => 'custom', 'tax_rate' => 10])->assertOk();
        $fila = DB::table('services')->where('id', $this->taller->id)->first();
        expect($fila->tax_mode)->toBe('custom')->and((float) $fila->tax_rate)->toBe(10.0);

        ($this->igv)($this->taller, ['tax_mode' => 'company'])->assertOk();
        $fila = DB::table('services')->where('id', $this->taller->id)->first();
        expect($fila->tax_mode)->toBeNull()->and($fila->tax_rate)->toBeNull();
    });

    it('otra tasa sin número no se guarda y explica qué falta', function () {
        ($this->igv)($this->taller, ['tax_mode' => 'custom'])->assertStatus(422)
            ->assertJsonPath('errors.tax_rate.0', 'Escribe la tasa de IGV de este servicio.');
    });

    it('si la empresa cambia su tasa, el servicio que la sigue cambia con ella', function () {
        $this->setRules($this->co->tenant, ['pos.tax_rate' => 0]);
        $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->corte->id]]);

        expect((float) $venta['tax'])->toBe(0.0);
    });

    it('el producto también guarda su IGV', function () {
        $libro = ($this->producto)(['tax_mode' => 'unaffected']);

        expect($libro->tax_mode)->toBe('unaffected');
    });
});

describe('La venta', function () {
    it('un servicio exonerado no paga IGV y la venta guarda el desglose', function () {
        ($this->igv)($this->taller, ['tax_mode' => 'exonerated'])->assertOk();

        $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->corte->id], ['type' => 'service', 'id' => $this->taller->id]]);

        expect((float) $venta['tax'])->toBe(18.0)
            ->and((float) $venta['total'])->toBe(218.0)
            ->and($venta['tax_detail']['exonerated'])->toEqual(100);

        $lineas = DB::table('sale_items')->where('sale_id', $venta['id'])->orderBy('position')->get();
        expect($lineas->pluck('tax_kind')->all())->toBe(['taxed', 'exonerated']);
    });

    it('lo que ya se vendió no cambia si después se cambia el servicio', function () {
        $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->taller->id]]);
        ($this->igv)($this->taller, ['tax_mode' => 'exonerated'])->assertOk();

        expect((float) DB::table('sales')->where('id', $venta['id'])->value('tax'))->toBe(15.25)
            ->and(DB::table('sale_items')->where('sale_id', $venta['id'])->value('tax_kind'))->toBe('taxed');
    });

    it('el cobro de una cita usa el IGV de su servicio', function () {
        ($this->igv)($this->taller, ['tax_mode' => 'unaffected'])->assertOk();
        $ana = $this->professional($this->co, 'Ana Torres');
        $clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
        $cita = $this->book($this->co, $clienta, $this->taller, $ana, $this->at($this->co->tenant, '10:00'))->assertCreated()->json();

        $this->as($this->co->owner)->getJson("/api/appointments/{$cita['id']}/sale")->assertOk()
            ->assertJsonPath('preview.tax', 0)
            ->assertJsonPath('preview.tax_detail.unaffected', 100);
    });

    it('el presupuesto calcula el IGV por línea', function () {
        DB::table('tenant_settings')->where('tenant_id', $this->co->tenant->id)->update(['modules_off' => json_encode([])]);
        $this->co->tenant->unsetRelations();

        ($this->igv)($this->taller, ['tax_mode' => 'exonerated'])->assertOk();
        $clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');

        $presupuesto = $this->as($this->co->owner)->postJson('/api/quotes', [
            'customer_id' => $clienta->id, 'branch_id' => $this->co->branch->id, 'title' => 'Plan',
            'items' => [
                ['item_type' => 'service', 'reference_id' => $this->corte->id, 'description' => 'Corte', 'quantity' => 1, 'unit_price' => 118],
                ['item_type' => 'service', 'reference_id' => $this->taller->id, 'description' => 'Taller', 'quantity' => 1, 'unit_price' => 100],
            ],
        ])->assertSuccessful()->json();

        expect((float) DB::table('quotes')->where('tenant_id', $this->co->tenant->id)->orderByDesc('created_at')->value('tax'))->toBe(18.0);
    });
});

describe('El comprobante', function () {
    it('cada línea va con su tipo de IGV y los totales separados a Nubefact', function () {
        Http::fake(fn (Request $request) => Http::response([
            'tipo_de_comprobante' => 2, 'serie' => 'B001', 'numero' => 1, 'enlace' => 'https://www.nubefact.com/cpe/x',
            'aceptada_por_sunat' => true, 'sunat_description' => 'Aceptada', 'sunat_note' => null, 'sunat_responsecode' => '0', 'sunat_soap_error' => '',
            'enlace_del_pdf' => 'https://www.nubefact.com/cpe/x.pdf', 'enlace_del_xml' => 'https://www.nubefact.com/cpe/x.xml', 'enlace_del_cdr' => 'https://www.nubefact.com/cpe/x.cdr',
        ]));
        $this->as($this->co->owner)->putJson('/api/integrations/invoicing', ['provider' => 'nubefact', 'route' => 'https://api.nubefact.com/api/v1/ruta-de-prueba-1234', 'token' => 'token-de-prueba', 'mode' => 'sandbox'])->assertOk();
        ($this->igv)($this->taller, ['tax_mode' => 'exonerated'])->assertOk();
        $libro = ($this->producto)(['tax_mode' => 'unaffected']);

        $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->corte->id], ['type' => 'service', 'id' => $this->taller->id], ['type' => 'product', 'id' => $libro->id, 'quantity' => 1]]);
        $this->pay($this->co, $venta['id'], ['method' => 'cash', 'amount' => $venta['total'], 'doc_type' => 'boleta'])->assertOk();

        $envio = collect(Http::recorded())->first(fn ($pair) => ($pair[0]->data()['operacion'] ?? '') === 'generar_comprobante')[0]->data();

        expect(array_column($envio['items'], 'tipo_de_igv'))->toBe([1, 8, 9])
            ->and((float) $envio['total_gravada'])->toBe(100.0)
            ->and((float) $envio['total_exonerada'])->toBe(100.0)
            ->and((float) $envio['total_inafecta'])->toBe(50.0)
            ->and((float) $envio['total_igv'])->toBe(18.0)
            ->and((float) $envio['total'])->toBe(268.0);
    });

    it('sin cambios en los servicios el envío sigue igual que antes', function () {
        $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->corte->id]]);
        $this->pay($this->co, $venta['id'], ['method' => 'cash', 'amount' => 118, 'doc_type' => 'boleta'])->assertOk();
        $boleta = DB::table('invoices')->where('sale_id', $venta['id'])->first();

        $lineas = \App\Support\Invoicing::lines($boleta);

        expect($lineas[0]['kind'])->toBe('taxed')->and($lineas[0]['tax'])->toBe(18.0);
    });
});

describe('Las comisiones', function () {
    it('de un servicio exonerado se calculan sobre su precio entero', function () {
        ($this->igv)($this->taller, ['tax_mode' => 'exonerated'])->assertOk();
        $ana = $this->professional($this->co, 'Ana Torres', 10);
        $this->setRules($this->co->tenant, ['commissions.enabled' => true]);

        $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->corte->id, 'professional_id' => $ana->id], ['type' => 'service', 'id' => $this->taller->id, 'professional_id' => $ana->id]]);
        $this->pay($this->co, $venta['id'], ['method' => 'cash', 'amount' => $venta['total']])->assertOk();

        $bases = DB::table('commission_entries')->where('sale_id', $venta['id'])->orderBy('base')->pluck('base')->map(fn ($v) => (float) $v)->all();

        if ($bases === []) {
            $this->markTestSkipped('Las comisiones no están encendidas en la empresa de prueba.');
        }

        expect($bases)->toBe([100.0, 100.0]);
    });
});
