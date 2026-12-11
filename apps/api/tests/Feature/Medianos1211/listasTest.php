<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
});

describe('listas que se paginan en el servidor', function () {
    it('clientes: trae la página pedida, el total real y ordena por nombre', function () {
        foreach (range(1, 23) as $i) {
            $this->customer($this->co->tenant, sprintf('Persona%02d', $i), 'Lista');
        }

        $page = $this->as($this->co->owner)->getJson('/api/customers?page=2&per_page=10&sort=first_name&dir=asc')->assertOk()->json();

        expect($page['total'])->toBeGreaterThanOrEqual(23)
            ->and($page['current_page'])->toBe(2)
            ->and($page['data'])->toHaveCount(10);
        $this->assertContrato($page, 'clientes', 'CustomerPage');

        $names = collect($page['data'])->pluck('first_name')->all();
        $sorted = $names;
        sort($sorted, SORT_STRING | SORT_FLAG_CASE);
        expect($names)->toBe($sorted);

        $desc = $this->as($this->co->owner)->getJson('/api/customers?page=1&per_page=5&sort=first_name&dir=desc')->assertOk()->json('data');
        expect($desc[0]['first_name'] >= $desc[4]['first_name'])->toBeTrue();
    });

    it('clientes: el filtro de fecha de registro se aplica en el servidor', function () {
        $vieja = $this->customer($this->co->tenant, 'Antigua', 'Registro');
        DB::table('customers')->where('id', $vieja->id)->update(['created_at' => now()->subYear()]);
        $this->customer($this->co->tenant, 'Reciente', 'Registro');
        $hoy = now($this->co->tenant->zone())->toDateString();

        $ids = collect($this->as($this->co->owner)->getJson("/api/customers?page=1&per_page=100&search=Registro&created_at_from={$hoy}&created_at_to={$hoy}")->assertOk()->json('data'))->pluck('first_name')->all();

        expect($ids)->toContain('Reciente')->not->toContain('Antigua');
    });

    it('mensajes: página, conteos por estado y filtro por canal', function () {
        $clienta = $this->customer($this->co->tenant);
        DB::table('customers')->where('id', $clienta->id)->update(['email' => 'clienta.mensajes@prueba.test']);
        foreach (range(1, 7) as $i) {
            $this->as($this->co->owner)->postJson('/api/messages', ['customer_id' => $clienta->id, 'subject' => "Aviso {$i}", 'body' => 'Hola'])->assertCreated();
        }
        $this->as($this->co->owner)->postJson('/api/messages', ['customer_id' => $clienta->id, 'subject' => 'Para después', 'body' => 'Hola', 'scheduled_at' => now($this->co->tenant->zone())->addDays(2)->format('Y-m-d\TH:i')])->assertCreated();

        DB::table('messages')->where('subject', 'Para después')->update(['status' => 'scheduled', 'scheduled_at' => now()->addDays(2)]);
        DB::table('messages')->where('subject', 'Aviso 1')->update(['status' => 'sent']);

        $page = $this->as($this->co->owner)->getJson('/api/messages?page=1&per_page=5')->assertOk()->json();
        expect($page['data'])->toHaveCount(5)
            ->and($page['total'])->toBe($page['counts']['all'])
            ->and($page['counts']['scheduled'])->toBe(1)
            ->and($page['counts']['sent'])->toBe(1);
        $this->assertContrato($page, 'mensajes', 'MessagesPage');

        $programados = $this->as($this->co->owner)->getJson('/api/messages?page=1&per_page=25&view=scheduled')->assertOk()->json();
        expect($programados['total'])->toBe(1)->and($programados['data'][0]['subject'])->toBe('Para después');

        $buscado = $this->as($this->co->owner)->getJson('/api/messages?page=1&per_page=25&search=aviso 3')->assertOk()->json();
        expect($buscado['total'])->toBe(1);

        $problemas = $this->as($this->co->owner)->getJson('/api/messages?page=1&per_page=25&view=problems')->assertOk()->json();
        expect($problemas['total'])->toBe($page['counts']['problems']);

        $viejo = $this->as($this->co->owner)->getJson('/api/messages')->assertOk()->json();
        expect($viejo)->toHaveKey('messages');
    });

    it('ventas y pagos: sin tope de 500, con conteos del servidor y búsqueda', function () {
        $this->openCash($this->co);
        $corte = $this->servicePriced($this->co->tenant, 50, 'Corte');
        $clienta = $this->customer($this->co->tenant, 'Valeria', 'Compradora');
        $ventas = [];
        foreach (range(1, 4) as $i) {
            $ventas[] = $this->sell($this->co, [['type' => 'service', 'id' => $corte->id]], ['customer_id' => $clienta->id]);
        }
        $this->pay($this->co, $ventas[0]['id'], ['method' => 'cash', 'amount' => $ventas[0]['total']])->assertOk();
        $this->pay($this->co, $ventas[1]['id'], ['method' => 'cash', 'amount' => $ventas[1]['total']])->assertOk();

        $page = $this->as($this->co->owner)->getJson('/api/sales?page=1&per_page=3&sort=created_at&dir=desc')->assertOk()->json();
        expect($page['data'])->toHaveCount(3)
            ->and($page['total'])->toBe(4)
            ->and($page['counts']['paid'])->toBe(2)
            ->and($page['counts']['open'])->toBe(2)
            ->and($page['today']['count'])->toBe(4)
            ->and($page['open']['total'])->toEqual(100);
        $this->assertContrato($page, 'ventas', 'SalesPage');

        $pagadas = $this->as($this->co->owner)->getJson('/api/sales?page=1&per_page=25&view=paid')->assertOk()->json();
        expect($pagadas['total'])->toBe(2);

        $buscadas = $this->as($this->co->owner)->getJson('/api/sales?page=1&per_page=25&search=' . urlencode($ventas[2]['code']))->assertOk()->json();
        expect($buscadas['total'])->toBe(1)->and($buscadas['data'][0]['id'])->toBe($ventas[2]['id']);

        $porNombre = $this->as($this->co->owner)->getJson('/api/sales?page=1&per_page=25&search=valeria')->assertOk()->json();
        expect($porNombre['total'])->toBe(4);

        $pagos = $this->as($this->co->owner)->getJson('/api/payments?page=1&per_page=1')->assertOk()->json();
        expect($pagos['data'])->toHaveCount(1)
            ->and($pagos['total'])->toBe(2)
            ->and($pagos['today']['paid'])->toEqual(100)
            ->and($pagos['today']['by_method'][0]['method'])->toBe('cash');
        $this->assertContrato($pagos, 'ventas', 'PaymentsPage');

        expect($this->as($this->co->owner)->getJson('/api/sales')->assertOk()->json())->toHaveKey('sales');
    });

    it('lista de espera y controles: página y conteos de las tarjetas', function () {
        $servicio = $this->service($this->co->tenant);
        foreach (range(1, 3) as $i) {
            $clienta = $this->customer($this->co->tenant, "Espera{$i}");
            $this->as($this->co->owner)->postJson('/api/waitlist', [
                'customer_id' => $clienta->id, 'service_id' => $servicio->id, 'branch_id' => $this->co->branch->id, 'priority' => $i === 1, 'date_from' => now($this->co->tenant->zone())->toDateString(),
            ])->assertCreated();
            $this->as($this->co->owner)->postJson('/api/recalls', [
                'customer_id' => $clienta->id, 'label' => "Control {$i}", 'due_date' => now($this->co->tenant->zone())->addDays($i === 1 ? 2 : 30)->toDateString(),
            ])->assertCreated();
        }

        $espera = $this->as($this->co->owner)->getJson('/api/waitlist?page=1&per_page=2')->assertOk()->json();
        expect($espera['data'])->toHaveCount(2)->and($espera['total'])->toBe(3)->and($espera['counts']['priority'])->toBe(1);
        $this->assertContrato($espera, 'lista-espera', 'WaitlistPage');

        $prioritarios = $this->as($this->co->owner)->getJson('/api/waitlist?page=1&per_page=25&card=priority')->assertOk()->json();
        expect($prioritarios['total'])->toBe(1);

        $controles = $this->as($this->co->owner)->getJson('/api/recalls?page=1&per_page=25')->assertOk()->json();
        expect($controles['total'])->toBe(3)->and($controles['counts']['week'])->toBe(1)->and($controles['counts']['later'])->toBe(2);
        $this->assertContrato($controles, 'controles', 'RecallPage');

        $semana = $this->as($this->co->owner)->getJson('/api/recalls?page=1&per_page=25&card=week')->assertOk()->json();
        expect($semana['total'])->toBe(1)->and($semana['data'][0]['label'])->toBe('Control 1');
    });
});

describe('exportar a PDF', function () {
    it('arma el PDF de la lista y lo deja registrado', function () {
        $response = $this->as($this->co->owner)->postJson('/api/data-exports/pdf', [
            'screen' => 'sales', 'title' => 'Ventas', 'format' => 'pdf', 'scope' => 'filtered', 'rows' => 2,
            'filters' => ['Pestaña: Todas'],
            'table' => [
                'headers' => ['Venta', 'Cliente', 'Total'],
                'align'   => ['left', 'left', 'right'],
                'rows'    => [['V-1', 'Ana', 'S/ 10.00'], ['V-2', 'Luis', 'S/ 20.00']],
                'totals'  => ['Total', '', 'S/ 30.00'],
            ],
        ])->assertOk();

        expect($response->headers->get('Content-Type'))->toBe('application/pdf')
            ->and(substr($response->getContent(), 0, 4))->toBe('%PDF');

        $log = $this->as($this->co->owner)->getJson('/api/data-exports')->assertOk()->json('exports.0');
        expect($log['format'])->toBe('pdf')->and($log['rows'])->toBe(2);
    });

    it('no acepta un PDF de más filas que el tope', function () {
        $this->as($this->co->owner)->postJson('/api/data-exports/pdf', [
            'screen' => 'sales', 'title' => 'Ventas', 'format' => 'pdf', 'scope' => 'filtered', 'rows' => 2001,
            'table' => ['headers' => ['A'], 'rows' => array_fill(0, 2001, ['x'])],
        ])->assertStatus(422);
    });

});

describe('foto del profesional', function () {
    it('sube, muestra y quita la foto', function () {
        Storage::fake('local');
        $pro = $this->professional($this->co);
        $foto = UploadedFile::fake()->image('foto.png', 200, 200);

        $url = $this->as($this->co->owner)->post("/api/professionals/{$pro->id}/photo", ['photo' => $foto], ['Accept' => 'application/json'])->assertOk()->json('photo_url');
        expect($url)->toStartWith("/professionals/{$pro->id}/photo");

        $detalle = $this->as($this->co->owner)->getJson("/api/professionals/{$pro->id}")->assertOk()->json();
        expect($detalle['photo_url'] ?? $detalle['professional']['photo_url'] ?? null)->toBe($url);

        $this->as($this->co->owner)->get("/api/professionals/{$pro->id}/photo")->assertOk();

        $this->as($this->co->owner)->deleteJson("/api/professionals/{$pro->id}/photo")->assertOk()->assertJsonPath('photo_url', null);
        $this->as($this->co->owner)->get("/api/professionals/{$pro->id}/photo")->assertNotFound();
    });

    it('no acepta una foto muy pequeña ni un archivo que no es imagen', function () {
        Storage::fake('local');
        $pro = $this->professional($this->co);

        $this->as($this->co->owner)->post("/api/professionals/{$pro->id}/photo", ['photo' => UploadedFile::fake()->image('mini.png', 20, 20)], ['Accept' => 'application/json'])->assertStatus(422);
        $this->as($this->co->owner)->post("/api/professionals/{$pro->id}/photo", ['photo' => UploadedFile::fake()->create('doc.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertStatus(422);
    });
});

describe('catálogo de módulos en la base', function () {
    it('el catálogo público trae grupo, ayuda y qué pasa al apagarlo', function () {
        $modules = collect($this->getJson('/api/modules')->assertOk()->json())->keyBy('key');

        expect($modules['booking']['group_key'])->toBe('agenda')
            ->and($modules['booking']['group_title'])->toBe('Agenda')
            ->and($modules['booking']['hint'])->not->toBeEmpty()
            ->and($modules['pos']['off_effect'])->not->toBeEmpty()
            ->and($modules['agenda']['is_core'])->toBeTrue()
            ->and($modules->has('blog'))->toBeTrue();
    });
});
