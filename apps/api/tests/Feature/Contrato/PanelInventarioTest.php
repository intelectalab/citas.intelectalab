<?php

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->as($this->co->owner);

    $this->categoria = $this->postJson('/api/product-categories', ['name' => 'Cuidado capilar'])->assertCreated()->json();
    $this->marca = $this->postJson('/api/product-brands', ['name' => 'Loreal'])->assertCreated()->json();
    $this->producto = $this->postJson('/api/products', [
        'name' => 'Shampoo reparador', 'price' => 30, 'cost' => 10, 'kind' => 'both', 'min_stock' => 2, 'track_stock' => true,
        'category_id' => $this->categoria['id'], 'brand_id' => $this->marca['id'], 'barcode' => '7750001112223',
    ])->assertCreated()->json();
    $this->sinDatos = $this->postJson('/api/products', ['name' => 'Toalla', 'price' => 5, 'kind' => 'retail'])->assertCreated()->json();

    $this->sede2 = $this->branch($this->co);
    $this->getJson('/api/inventory')->assertOk();
    $this->origen = DB::table('warehouses')->where('tenant_id', $this->co->tenant->id)->where('branch_id', $this->co->branch->id)->value('id');
    $this->destino = DB::table('warehouses')->where('tenant_id', $this->co->tenant->id)->where('branch_id', $this->sede2->id)->value('id');
});

it('la categoría, la marca y los productos creados siguen el contrato', function () {
    $this->assertContrato($this->categoria, 'inventario', 'NamedOption');
    $this->assertContrato($this->marca, 'inventario', 'NamedOption');
    $this->assertContrato($this->producto, 'inventario', 'Product');
    $this->assertContrato($this->sinDatos, 'inventario', 'Product');
    $this->assertContrato($this->putJson("/api/products/{$this->sinDatos['id']}", ['name' => 'Toalla grande', 'price' => 6, 'kind' => 'retail'])->assertOk()->json(), 'inventario', 'Product');
});

it('el catálogo y el detalle de un producto siguen el contrato', function () {
    $this->postJson('/api/inventory/movements', ['mode' => 'entry', 'warehouse_id' => $this->origen, 'product_id' => $this->producto['id'], 'quantity' => 5])->assertCreated();

    $catalogo = $this->getJson('/api/products')->assertOk()->json();
    expect($catalogo['products'])->toHaveCount(2)->and($catalogo['brands'])->not->toBeEmpty();
    $this->assertContrato($catalogo, 'inventario', 'ProductCatalog');

    $detalle = $this->getJson("/api/products/{$this->producto['id']}")->assertOk()->json();
    expect($detalle['movements'])->not->toBeEmpty()->and($detalle['warehouses'])->toHaveCount(2);
    $this->assertContrato($detalle, 'inventario', 'ProductDetail');
    $this->assertContrato($this->getJson("/api/products/{$this->sinDatos['id']}")->assertOk()->json(), 'inventario', 'ProductDetail');
});

it('el inventario y sus movimientos siguen el contrato en cada paso', function () {
    $board = $this->postJson('/api/inventory/movements', ['mode' => 'entry', 'warehouse_id' => $this->origen, 'product_id' => $this->producto['id'], 'quantity' => 10, 'unit_cost' => 12])->assertCreated()->json();
    $this->assertContrato($board, 'inventario', 'InventoryBoard');

    $board = $this->postJson('/api/inventory/transfers', ['from_warehouse_id' => $this->origen, 'to_warehouse_id' => $this->destino, 'items' => [['product_id' => $this->producto['id'], 'quantity' => 4]]])->assertCreated()->json();
    $this->assertContrato($board, 'inventario', 'InventoryBoard');
    $traslado = $board['transfers'][0]['id'];
    $this->assertContrato($this->postJson("/api/inventory/transfers/{$traslado}/receive", ['items' => [['product_id' => $this->producto['id'], 'received_quantity' => 4]]])->assertOk()->json(), 'inventario', 'InventoryBoard');

    $board = $this->postJson('/api/inventory/transfers', ['from_warehouse_id' => $this->origen, 'to_warehouse_id' => $this->destino, 'items' => [['product_id' => $this->producto['id'], 'quantity' => 1]]])->assertCreated()->json();
    $otro = collect($board['transfers'])->firstWhere('status', '!=', 'received')['id'];
    $board = $this->postJson("/api/inventory/transfers/{$otro}/cancel")->assertOk()->json();
    $this->assertContrato($board, 'inventario', 'InventoryBoard');

    expect($board['products'])->toHaveCount(2)
        ->and($board['movements'])->not->toBeEmpty()
        ->and($board['transfers'])->toHaveCount(2)
        ->and(collect($board['movements'])->pluck('reference_label')->filter())->not->toBeEmpty();
});

it('los proveedores y las compras siguen el contrato', function () {
    $board = $this->postJson('/api/inventory/suppliers', ['name' => 'Distribuidora Sol'])->assertCreated()->json();
    $this->assertContrato($board, 'inventario', 'InventoryBoard');
    $proveedor = $board['suppliers'][0]['id'];
    $this->assertContrato($this->putJson("/api/inventory/suppliers/{$proveedor}", ['name' => 'Distribuidora Sol SAC', 'phone' => '987654321'])->assertOk()->json(), 'inventario', 'InventoryBoard');

    $board = $this->postJson('/api/inventory/purchases', ['supplier_id' => $proveedor, 'warehouse_id' => $this->origen, 'expected_at' => now()->addDays(3)->format('Y-m-d'), 'items' => [['product_id' => $this->producto['id'], 'quantity' => 10, 'unit_cost' => 7.5]]])->assertCreated()->json();
    $this->assertContrato($board, 'inventario', 'InventoryBoard');
    $orden = $board['purchases'][0];
    $this->assertContrato($this->postJson("/api/inventory/purchases/{$orden['id']}/receive", ['items' => [['id' => $orden['items'][0]['id'], 'receive_quantity' => 4]]])->assertOk()->json(), 'inventario', 'InventoryBoard');

    $board = $this->postJson('/api/inventory/purchases', ['supplier_id' => $proveedor, 'warehouse_id' => $this->origen, 'items' => [['product_id' => $this->producto['id'], 'quantity' => 1, 'unit_cost' => 1]]])->assertCreated()->json();
    $nueva = collect($board['purchases'])->firstWhere('id', '!=', $orden['id'])['id'];
    $this->assertContrato($this->postJson("/api/inventory/purchases/{$nueva}/cancel")->assertOk()->json(), 'inventario', 'InventoryBoard');

    $sinCompras = collect($this->postJson('/api/inventory/suppliers', ['name' => 'Sin compras'])->assertCreated()->json('suppliers'))->firstWhere('name', 'Sin compras')['id'];
    $board = $this->deleteJson("/api/inventory/suppliers/{$sinCompras}")->assertOk()->json();
    $this->assertContrato($board, 'inventario', 'InventoryBoard');
    expect($board['purchases'])->toHaveCount(2);
});

it('los insumos de un servicio siguen el contrato', function () {
    $servicio = $this->servicePriced($this->co->tenant, 50, 'Tinte');

    $this->assertContrato($this->getJson('/api/inventory/services/new/supplies')->assertOk()->json(), 'inventario', 'ServiceSupplies');
    $guardado = $this->putJson("/api/inventory/services/{$servicio->id}/supplies", ['supplies' => [['product_id' => $this->producto['id'], 'quantity' => 1.5]]])->assertOk()->json();
    expect($guardado['supplies'])->toHaveCount(1);
    $this->assertContrato($guardado, 'inventario', 'ServiceSupplies');
    $this->assertContrato($this->getJson("/api/inventory/services/{$servicio->id}/supplies")->assertOk()->json(), 'inventario', 'ServiceSupplies');
});

it('eliminar un producto sigue el contrato con y sin historia', function () {
    $this->postJson('/api/inventory/movements', ['mode' => 'entry', 'warehouse_id' => $this->origen, 'product_id' => $this->producto['id'], 'quantity' => 1])->assertCreated();

    $conHistoria = $this->deleteJson("/api/products/{$this->producto['id']}")->assertOk()->json();
    $sinHistoria = $this->deleteJson("/api/products/{$this->sinDatos['id']}")->assertOk()->json();

    $this->assertContrato($conHistoria, 'inventario', 'ProductDeleted');
    $this->assertContrato($sinHistoria, 'inventario', 'ProductDeleted');
    expect($conHistoria['kept'])->toBeTrue()->and($sinHistoria['kept'])->toBeFalse();
});

it('el contrato de inventario está completo y sus rutas existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/inventario.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});
