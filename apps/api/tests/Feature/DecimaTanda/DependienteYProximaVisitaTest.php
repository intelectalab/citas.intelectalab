<?php

use Illuminate\Support\Facades\DB;

describe('mascota o dependiente completo en el detalle de la cita (37)', function () {
    it('la mascota trae especie, raza, sexo, edad, peso, color, esterilizado y microchip', function () {
        $co = $this->company(['business' => 'vet', 'modules_off' => []]);
        $servicio = $this->servicePriced($co->tenant, 100, 'Consulta general');
        $vet = $this->professional($co, 'Rosa Vet');
        $ana = $this->customer($co->tenant, 'Ana', 'Torres');

        $toby = $this->as($co->owner)->postJson("/api/customers/{$ana->id}/dependents", [
            'name' => 'Toby', 'species' => 'Perro', 'breed' => 'Beagle', 'biological_sex' => 'M',
            'birth_date' => now()->subYears(3)->subDays(10)->format('Y-m-d'), 'weight_kg' => 12.4,
            'color' => 'Tricolor', 'sterilized' => true, 'microchip' => '985112003456789',
            'relationship' => 'Hijo(a)', 'document_number' => '12345678',
        ])->assertCreated()->json('id');

        $cita = $this->book($co, $ana, $servicio, $vet, $this->at($co->tenant, '10:00'), ['customer_dependent_id' => $toby])->assertCreated()->json('id');

        $detalle = $this->as($co->owner)->getJson("/api/appointments/{$cita}")->assertOk()->json('dependent_detail');

        expect($detalle['kind'])->toBe('pet')
            ->and($detalle['sex'])->toBe('Macho')
            ->and($detalle['age'])->toBe('3 años')
            ->and($detalle['weight'])->toBe('12.4 kg')
            ->and($detalle['color'])->toBe('Tricolor')
            ->and($detalle['sterilized'])->toBeTrue()
            ->and($detalle['microchip'])->toBe('985112003456789')
            ->and($detalle['relationship'])->toBeNull()
            ->and($detalle['document'])->toBeNull();
    });

    it('una persona a cargo trae parentesco, sexo con palabras de persona y documento', function () {
        $co = $this->company(['business' => 'kids_therapy', 'modules_off' => []]);
        $servicio = $this->servicePriced($co->tenant, 80, 'Terapia de lenguaje');
        $pro = $this->professional($co, 'Lucía Terapeuta');
        $mama = $this->customer($co->tenant, 'Carla', 'Ríos');

        $hijo = $this->as($co->owner)->postJson("/api/customers/{$mama->id}/dependents", [
            'name' => 'Mateo', 'biological_sex' => 'M', 'birth_date' => now()->subMonths(8)->subDays(3)->format('Y-m-d'),
            'relationship' => 'Hijo(a)', 'document_number' => '78945612', 'color' => 'No aplica',
        ])->assertCreated()->json('id');

        $cita = $this->book($co, $mama, $servicio, $pro, $this->at($co->tenant, '11:00'), ['customer_dependent_id' => $hijo])->assertCreated()->json('id');

        $detalle = $this->as($co->owner)->getJson("/api/appointments/{$cita}")->assertOk()->json('dependent_detail');

        expect($detalle['kind'])->not->toBe('pet')
            ->and($detalle['sex'])->toBe('Masculino')
            ->and($detalle['age'])->toBe('8 meses')
            ->and($detalle['relationship'])->toBe('Hijo(a)')
            ->and($detalle['document'])->toBe('78945612')
            ->and($detalle['color'])->toBeNull()
            ->and($detalle['microchip'])->toBeNull();
    });
});

describe('próxima visita con fecha sugerida (153)', function () {
    beforeEach(function () {
        $this->co = $this->company(['modules_off' => []]);
        $this->clienta = $this->customer($this->co->tenant);
        $this->openCash($this->co);
        $this->servicio = $this->servicePriced($this->co->tenant, 60, 'Corte de cabello');
        $this->pro = $this->professional($this->co, 'Pedro Estilista');
        $this->visitaPasada = function (int $diasAtras) {
            $id = $this->book($this->co, $this->clienta, $this->servicio, $this->pro, $this->at($this->co->tenant, '10:00', 1 + $diasAtras % 5))->assertCreated()->json('id');
            DB::table('appointments')->where('id', $id)->update([
                'status' => 'completed',
                'starts_at' => now()->subDays($diasAtras)->setTime(15, 0)->utc(),
                'ends_at' => now()->subDays($diasAtras)->setTime(15, 30)->utc(),
            ]);
        };
        $this->cobrarServicio = function () {
            $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->servicio->id]], ['customer_id' => $this->clienta->id]);

            return $this->pay($this->co, $venta['id'], ['method' => 'cash', 'amount' => $venta['total']])->assertOk()->json('next_visit');
        };
    });

    it('sin días de regreso en el servicio, propone según cada cuánto vuelve esa clienta', function () {
        ($this->visitaPasada)(28);
        ($this->visitaPasada)(56);
        ($this->visitaPasada)(84);

        $visita = ($this->cobrarServicio)();

        expect($visita['suggested_from'])->toBe('history')
            ->and($visita['suggested_days'])->toBe(28)
            ->and($visita['suggested_date'])->toBe(now($this->co->tenant->zone())->addDays(28)->format('Y-m-d'));
    });

    it('los días del servicio mandan sobre la costumbre de la clienta', function () {
        DB::table('services')->where('id', $this->servicio->id)->update(['recall_days' => 21, 'recall_label' => 'Retoque']);
        ($this->visitaPasada)(28);
        ($this->visitaPasada)(56);

        $visita = ($this->cobrarServicio)();

        expect($visita['suggested_from'])->toBe('service')->and($visita['suggested_days'])->toBe(21);
    });

    it('con una sola visita anterior y sin días en el servicio no inventa una fecha', function () {
        ($this->visitaPasada)(30);

        $visita = ($this->cobrarServicio)();

        expect($visita['suggested_from'])->toBeNull()
            ->and($visita['suggested_days'])->toBeNull()
            ->and($visita['suggested_date'])->toBeNull()
            ->and($visita['service_id'])->toBe($this->servicio->id);
    });
});
