<?php

use App\Models\BusinessType;
use Illuminate\Http\UploadedFile;

require_once __DIR__ . '/plataforma-helpers.php';

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->as($this->co->owner);
    $this->csv = function (string $contenido): UploadedFile {
        $ruta = tempnam(sys_get_temp_dir(), 'ctm');
        file_put_contents($ruta, $contenido);

        return new UploadedFile($ruta, 'servicios.csv', 'text/csv', null, true);
    };
});

it('el catálogo de un rubro sigue el contrato al revisar y agregar', function () {
    $rubro = BusinessType::where('status', 'active')->where('slug', '!=', 'salon')->value('id');

    $this->assertContrato($this->getJson("/api/company/catalog-import?business_type_id={$rubro}")->assertOk()->json(), 'empresa', 'CatalogPreview');
    $this->assertContrato($this->postJson('/api/company/catalog-import', ['business_type_id' => $rubro])->assertOk()->json(), 'empresa', 'CatalogImported');
});

it('la migración de datos sigue el contrato con plantilla, revisión, migración e historial', function () {
    $this->assertContrato($this->getJson('/api/data-migration')->assertOk()->json(), 'empresa', 'MigrationIndex');
    $this->assertContrato($this->getJson('/api/data-migration/services/template')->assertOk()->json(), 'empresa', 'MigrationTemplate');

    $archivo = "Código anterior,Nombre,Duración (minutos),Precio\nS-1,Masaje,60,90\nS-2,Sin precio,30,\n";
    $vista = $this->postJson('/api/data-migration/services/preview', ['file' => ($this->csv)($archivo)])->assertOk()->json();
    expect($vista['counts']['create'])->toBe(1)->and($vista['counts']['error'])->toBe(1);
    $this->assertContrato($vista, 'empresa', 'MigrationPreview');

    $this->assertContrato($this->postJson('/api/data-migration/services', ['file' => ($this->csv)($archivo), 'mode' => 'skip'])->assertOk()->json(), 'empresa', 'MigrationDone');

    $historial = $this->getJson('/api/data-migration')->assertOk()->json();
    expect($historial['history'])->toHaveCount(1);
    $this->assertContrato($historial, 'empresa', 'MigrationIndex');
});

it('el contrato de la empresa está completo y sus rutas existen', function () {
    ctRutasDelContrato('empresa');
});
