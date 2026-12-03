<?php

use App\Support\Quotes;
use Illuminate\Support\Facades\DB;

describe('odontograma en el presupuesto', function () {
    it('en una clínica dental cada línea devuelve sus piezas y el detalle muestra el odontograma', function () {
        $co = $this->company(['business' => 'dental', 'modules_off' => []]);
        $clienta = $this->customer($co->tenant, 'Paciente', 'Piezas');
        $servicio = $this->servicePriced($co->tenant, 180, 'Curación con resina');
        $linea = fn (string $nombre, string $zona) => [
            'item_type' => 'service', 'reference_id' => $servicio->id, 'description' => $nombre,
            'quantity' => 1, 'unit_price' => 180, 'discount' => 0, 'zone' => $zona,
        ];

        $res = $this->as($co->owner)->postJson('/api/quotes', [
            'customer_id' => $clienta->id, 'branch_id' => $co->branch->id, 'title' => 'Plan de curaciones',
            'items' => [$linea('Curación 1', 'Piezas 16, 17'), $linea('Curación 2', 'Boca completa')],
        ])->assertOk();

        expect($res->json('rules.dental_chart'))->toBeTrue();
        $items = collect($res->json('quotes.0.items'))->keyBy('description');
        expect($items['Curación 1']['zone'])->toBe('Piezas 16, 17')
            ->and($items['Curación 1']['teeth'])->toBe(['17', '16'])
            ->and($items['Curación 2']['teeth'])->toBe([]);
    });

    it('en un salón no se muestra el odontograma', function () {
        $co = $this->company(['modules_off' => []]);

        $this->as($co->owner)->getJson('/api/quotes')->assertOk()->assertJsonPath('rules.dental_chart', false);
    });

    it('se muestra en otro rubro si una plantilla de ficha activa tiene odontograma', function () {
        $co = $this->company(['modules_off' => []]);
        $plantilla = [
            'tenant_id' => $co->tenant->id, 'name' => 'Evaluación dental', 'status' => 'active',
            'fields' => json_encode([['key' => 'piezas', 'label' => 'Piezas', 'type' => 'odontogram', 'required' => false]]),
        ];
        DB::table('record_templates')->insert(['status' => 'inactive', 'name' => 'Evaluación antigua'] + $plantilla);
        expect(Quotes::dentalChart($co->tenant->fresh()))->toBeFalse();

        DB::table('record_templates')->insert($plantilla);
        $this->as($co->owner)->getJson('/api/quotes')->assertOk()->assertJsonPath('rules.dental_chart', true);
    });

    it('solo reconoce piezas reales de la boca y las ordena como en el dibujo', function () {
        expect(Quotes::teethIn('Piezas 21, 11 y 19'))->toBe(['11', '21'])
            ->and(Quotes::teethIn('Pieza 36, 37, año 2024'))->toBe(['36', '37'])
            ->and(Quotes::teethIn('Hombro derecho'))->toBe([])
            ->and(Quotes::teethIn(null))->toBe([]);
    });
});
