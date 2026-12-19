<?php

use App\Support\Files;
use App\Support\InvoiceFiles;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    $this->co = $this->company();
    $this->openCash($this->co);
    $this->servicio = $this->servicePriced($this->co->tenant, 118, 'Limpieza');
    $this->caido = false;
    $this->pdf = '%PDF-1.4 prueba';
    $this->host = 'https://www.nubefact.com';
    Http::fake(function (Request $request) {
        if ($request->method() === 'GET') {
            return $this->caido ? Http::response('', 500) : match (pathinfo($request->url(), PATHINFO_EXTENSION)) {
                'pdf'   => Http::response($this->pdf),
                'xml'   => Http::response('<?xml version="1.0"?><Invoice/>'),
                default => Http::response("PK\x03\x04constancia"),
            };
        }

        return Http::response([
            'aceptada_por_sunat' => true, 'sunat_description' => 'Aceptada', 'sunat_responsecode' => '0', 'enlace' => $this->host . '/cpe/a',
            'enlace_del_pdf' => $this->host . '/cpe/a.pdf', 'enlace_del_xml' => $this->host . '/cpe/a.xml', 'enlace_del_cdr' => $this->host . '/cpe/a.cdr',
            'serie' => $request->data()['serie'] ?? 'B001', 'numero' => $request->data()['numero'] ?? 1,
        ]);
    });
    $this->as($this->co->owner)->putJson('/api/integrations/invoicing', ['provider' => 'nubefact', 'route' => 'https://api.nubefact.com/api/v1/ruta-copias-1234', 'token' => 'token-copias-9876', 'mode' => 'sandbox'])->assertOk();
    $this->boleta = function () {
        $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->servicio->id]]);
        $this->pay($this->co, $venta['id'], ['method' => 'cash', 'amount' => 118, 'doc_type' => 'boleta'])->assertOk();

        return DB::table('invoices')->where('sale_id', $venta['id'])->first();
    };
    $this->leer = fn ($id) => DB::table('invoices')->where('id', $id)->first();
});

it('guarda PDF, XML y constancia en la carpeta de la empresa y los entrega aunque el proveedor no responda', function () {
    $boleta = ($this->boleta)();
    expect($boleta->pdf_path)->toBeNull();

    expect(InvoiceFiles::sweep())->toBe(3);
    $boleta = ($this->leer)($boleta->id);
    $carpeta = "care-records/{$this->co->tenant->id}/comprobantes/" . now('America/Lima')->format('Y/m');

    expect($boleta->pdf_path)->toBe("{$carpeta}/boleta-B001-00000001.pdf")
        ->and($boleta->xml_path)->toBe("{$carpeta}/boleta-B001-00000001.xml")
        ->and($boleta->cdr_path)->toBe("{$carpeta}/boleta-B001-00000001-constancia.zip");
    Files::disk()->assertExists([$boleta->pdf_path, $boleta->xml_path, $boleta->cdr_path]);
    expect(InvoiceFiles::sweep())->toBe(0);

    $this->caido = true;
    $fila = collect($this->as($this->co->owner)->getJson('/api/invoices')->json('invoices'))->firstWhere('id', $boleta->id);

    foreach (['pdf' => 'application/pdf', 'cdr' => 'application/zip'] as $kind => $type) {
        $url = parse_url($fila[$kind . '_url']);
        $this->get($url['path'] . '?' . $url['query'])->assertOk()->assertHeader('Content-Type', $type);
    }
});

it('si el proveedor falla lo intenta más tarde y no guarda una página de error como si fuera el PDF', function () {
    $this->pdf = '<html>Error</html>';
    $boleta = ($this->boleta)();

    expect(InvoiceFiles::sweep())->toBe(2);
    $fila = ($this->leer)($boleta->id);
    expect($fila->pdf_path)->toBeNull()->and($fila->files_attempts)->toBe(1)->and($fila->files_next_at)->not->toBeNull();

    $this->pdf = '%PDF-1.4 prueba';
    expect(InvoiceFiles::sweep())->toBe(0);
    $this->travel(11)->minutes();
    expect(InvoiceFiles::sweep())->toBe(1)->and(($this->leer)($boleta->id)->files_attempts)->toBe(0);
});

it('no descarga de direcciones que no son del proveedor ni copia comprobantes simulados', function () {
    $this->host = 'https://otro-sitio.com';
    ($this->boleta)();
    expect(InvoiceFiles::sweep())->toBe(0);
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'otro-sitio.com'));

    DB::table('invoices')->update(['simulated' => true, 'files_next_at' => null, 'pdf_url' => 'https://www.nubefact.com/cpe/a.pdf']);
    expect(InvoiceFiles::sweep())->toBe(0);
});
