<?php

use Illuminate\Foundation\Auth\User;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use WMS\Models\SalesOrder;
use WMS\Models\StockMovement;

it('lets nobody in without a login or an ability', function () {
    $this->getJson('api/wms/products')->assertUnauthorized();

    $this->loginWith([]);
    $this->getJson('api/wms/products')->assertForbidden();

    $this->loginWith(['wms.view']);
    $this->getJson('api/wms/products')->assertOk();
    $this->postJson('api/wms/products', ['sku' => 'A', 'name' => 'A'])->assertForbidden();
    $this->postJson('api/wms/inventory/adjust')->assertForbidden();
});

it('guards every route with one of the two abilities', function () {
    $routes = collect(app('router')->getRoutes())->filter(fn ($route) => str_starts_with($route->uri(), 'api/wms'));

    expect($routes)->toHaveCount(21);
    $routes->each(fn ($route) => expect($route->gatherMiddleware())
        ->toContain('auth', SubstituteBindings::class, in_array('GET', $route->methods()) ? 'can:wms.view' : 'can:wms.operate'));
});

it('is closed as long as the application has not defined the abilities', function () {
    $this->actingAs((new User)->forceFill(['id' => 1]));

    expect(Gate::has('wms.view'))->toBeFalse();
    $this->getJson('api/wms/inventory')->assertForbidden();
});

it('runs a day in the warehouse over HTTP', function () {
    $this->loginWith(['wms.view', 'wms.operate']);
    $north = warehouse('NORTH')->id;
    $south = warehouse('SOUTH')->id;

    $tea = $this->postJson('api/wms/products', ['sku' => 'TEA-100', 'name' => 'Green tea', 'reorder_point' => 6])
        ->assertCreated()->json('id');

    $po = $this->postJson('api/wms/purchase-orders', [
        'warehouse_id' => $north, 'items' => [['product_id' => $tea, 'quantity' => 20, 'unit_cost' => '1.20']],
    ])->assertCreated()->assertJsonPath('total_amount', '24.00')->json('id');
    $this->postJson("api/wms/purchase-orders/{$po}/confirm")->assertOk();
    $this->postJson("api/wms/purchase-orders/{$po}/receive", [
        'delivery_note' => 'DN-1', 'lines' => [['product_id' => $tea, 'quantity' => 20]],
    ])->assertOk()->assertJsonPath('order.status', 'received')->assertJsonPath('order.items.0.qty_received', 20)
        ->assertJsonPath('receipt.created_by', '7');

    $so = $this->postJson('api/wms/sales-orders', [
        'warehouse_id' => $north, 'customer_id' => 1, 'items' => [['product_id' => $tea, 'quantity' => 12, 'unit_price' => '2.99']],
    ])->assertCreated()->assertJsonPath('total_amount', '35.88')->json('id');
    $this->postJson("api/wms/sales-orders/{$so}/confirm")->assertOk()->assertJsonPath('status', 'confirmed');

    $this->postJson('api/wms/inventory/transfer', [
        'product_id' => $tea, 'from_warehouse_id' => $north, 'to_warehouse_id' => $south, 'quantity' => 9,
    ])->assertConflict()->assertJsonPath('available', 8);
    $this->postJson('api/wms/inventory/transfer', [
        'product_id' => $tea, 'from_warehouse_id' => $north, 'to_warehouse_id' => $south, 'quantity' => 3,
    ])->assertNoContent();

    $this->postJson("api/wms/sales-orders/{$so}/ship")->assertOk();
    $this->postJson("api/wms/sales-orders/{$so}/ship")->assertConflict();
    $this->postJson('api/wms/inventory/adjust', [
        'product_id' => $tea, 'warehouse_id' => $north, 'quantity' => -1, 'note' => 'wet carton',
    ])->assertNoContent();

    $this->getJson("api/wms/products/{$tea}/inventory")->assertOk()
        ->assertJsonPath('qty_on_hand', 7)->assertJsonPath('qty_available', 7)->assertJsonCount(2, 'warehouses');
    $this->getJson('api/wms/inventory/low-stock')->assertOk()->assertJsonCount(2);
    $this->getJson("api/wms/inventory?warehouse_id={$south}")->assertOk()->assertJsonPath('data.0.qty_on_hand', 3);
    $this->getJson("api/wms/inventory/movements?reference=so:{$so}")->assertOk()
        ->assertJsonCount(2, 'data')->assertJsonPath('data.0.movement_type', 'issue')->assertJsonPath('data.0.created_by', '7');
});

it('answers bad input with 422 and unknown records with 404', function (string $method, string $uri, array $data, int $status) {
    $this->loginWith(['wms.view', 'wms.operate']);
    stock(product(), 5);

    $this->json($method, "api/wms/{$uri}", $data)->assertStatus($status);
    expect(shelf())->toBe('5/0');
})->with([
    'sku taken' => ['POST', 'products', ['sku' => 'TEA-100', 'name' => 'x'], 422],
    'negative reorder point' => ['PUT', 'products/1', ['reorder_point' => -1], 422],
    'adjust without note' => ['POST', 'inventory/adjust', ['product_id' => 1, 'warehouse_id' => 1, 'quantity' => 1], 422],
    'adjust in unknown warehouse' => ['POST', 'inventory/adjust', ['product_id' => 1, 'warehouse_id' => 99, 'quantity' => 1, 'note' => 'x'], 422],
    'transfer to itself' => ['POST', 'inventory/transfer', ['product_id' => 1, 'from_warehouse_id' => 1, 'to_warehouse_id' => 1, 'quantity' => 1], 422],
    'transfer to itself, once as text' => ['POST', 'inventory/transfer', ['product_id' => 1, 'from_warehouse_id' => 1, 'to_warehouse_id' => '1', 'quantity' => 1], 422],
    'filter with an array' => ['GET', 'inventory?product_id[]=1', [], 422],
    'unknown product' => ['GET', 'products/999', [], 404],
    'number too large for the database' => ['GET', 'products/99999999999999999999', [], 404],
    'unknown order' => ['POST', 'sales-orders/999/confirm', [], 404],
    'lines as text' => ['POST', 'sales-orders', ['warehouse_id' => 1, 'items' => 'TEA'], 422],
]);

it('does not fill the error log with sold out products', function () {
    Log::spy();
    $this->loginWith(['wms.operate']);
    stock(product(), 5);

    $this->postJson('api/wms/inventory/adjust', ['product_id' => 1, 'warehouse_id' => 1, 'quantity' => -6, 'note' => 'x'])
        ->assertConflict()->assertExactJson([
            'message' => 'Product 1: 6 requested, 5 available in warehouse 1.',
            'product_id' => 1, 'warehouse_id' => 1, 'requested' => 6, 'available' => 5,
        ]);
    Log::shouldNotHaveReceived('error');
});

it('ignores fields that are not up to the caller', function () {
    $this->loginWith(['wms.view', 'wms.operate']);
    stock(product(), 5);

    $this->postJson('api/wms/sales-orders', [
        'warehouse_id' => warehouse()->id, 'status' => 'shipped', 'total_amount' => 0, 'so_number' => 'FREE',
        'items' => [['product_id' => product()->id, 'quantity' => 1, 'unit_price' => 5, 'qty_ordered' => 99]],
    ])->assertCreated();

    expect(SalesOrder::first()->only('status', 'total_amount', 'so_number'))
        ->toBe(['status' => 'pending', 'total_amount' => '5.00', 'so_number' => 'SO-000001'])
        ->and(SalesOrder::first()->items->first()->qty_ordered)->toBe(1)
        ->and(StockMovement::count())->toBe(1);

    $this->postJson('api/wms/purchase-orders', [
        'warehouse_id' => warehouse()->id, 'status' => 'received', 'created_by' => 'somebody else',
        'items' => [['product_id' => product()->id, 'quantity' => 1, 'unit_cost' => 5, 'qty_received' => 1]],
    ])->assertCreated()->assertJsonPath('created_by', '7')->assertJsonPath('status', 'draft')->assertJsonPath('items.0.qty_received', 0);
});

it('keeps the sku when a product is saved unchanged and searches it', function () {
    $this->loginWith(['wms.view', 'wms.operate']);
    $id = product()->id;
    product('CUP-1');

    $this->putJson("api/wms/products/{$id}", ['sku' => 'TEA-100', 'name' => 'Black tea'])->assertOk()->assertJsonPath('name', 'Black tea');
    $this->getJson('api/wms/products?search=tea')->assertJsonCount(1, 'data');
    $this->getJson('api/wms/products?is_active=0')->assertJsonCount(0, 'data');
});
