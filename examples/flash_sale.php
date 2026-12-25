<?php

/*
 * Twenty customers, eight pieces, everybody clicks at once. Run it from the repository:
 *
 *     php examples/flash_sale.php
 *
 * Each customer is a PHP process of its own, all on one SQLite file in the temporary folder.
 */

use Illuminate\Support\Facades\Artisan;
use Orchestra\Testbench\Foundation\Application;
use Symfony\Component\Process\Process;
use WMS\Exceptions\InsufficientStock;
use WMS\Models\Product;
use WMS\Models\SalesOrder;
use WMS\Models\StockMovement;
use WMS\Models\Warehouse;
use WMS\Services\InventoryService;
use WMS\Services\PurchaseOrderService;
use WMS\Services\SalesOrderService;
use WMS\WMSServiceProvider;

require __DIR__.'/../vendor/autoload.php';

[, $file, $orderId, $start] = $argv + [1 => null, null, null];
$isCustomer = $file !== null;
$file ??= tempnam(sys_get_temp_dir(), 'flash-sale-');

$app = Application::create(options: ['extra' => ['providers' => [WMSServiceProvider::class]]]);
$app['config']->set('database.default', 'sqlite');
$app['config']->set('database.connections.sqlite', [
    'driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => true,
    'busy_timeout' => 20000, 'journal_mode' => 'WAL', 'transaction_mode' => 'IMMEDIATE',
]);

$sales = app(SalesOrderService::class);

if ($isCustomer) {
    $order = SalesOrder::findOrFail($orderId);
    usleep((int) max(0, ((float) $start - microtime(true)) * 1e6));

    try {
        $sales->confirm($order);
        exit("{$order->so_number}  confirmed\n");
    } catch (InsufficientStock $e) {
        exit("{$order->so_number}  sold out  {$e->getMessage()}\n");
    }
}

Artisan::call('migrate', ['--force' => true]);

$warehouse = Warehouse::create(['code' => 'NORTH', 'name' => 'North hall']);
$lamp = Product::create(['sku' => 'LAMP-01', 'name' => 'Desk lamp', 'reorder_point' => 3]);

$purchasing = app(PurchaseOrderService::class);
$po = $purchasing->create([
    'warehouse_id' => $warehouse->id,
    'items' => [['product_id' => $lamp->id, 'quantity' => 8, 'unit_cost' => '11.40']],
]);
$purchasing->confirm($po);
$purchasing->receive($po, 'DN-77', [['product_id' => $lamp->id, 'quantity' => 8]]);
$purchasing->receive($po, 'DN-77', [['product_id' => $lamp->id, 'quantity' => 8]]);   // scanned twice, booked once

$start = microtime(true) + 3;
$customers = array_map(function () use ($sales, $warehouse, $lamp, $file, $start) {
    $order = $sales->create([
        'warehouse_id' => $warehouse->id,
        'items' => [['product_id' => $lamp->id, 'quantity' => 1, 'unit_price' => '24.90']],
    ]);

    return tap(new Process([PHP_BINARY, __FILE__, $file, (string) $order->id, (string) $start]))->start();
}, range(1, 20));

foreach ($customers as $customer) {
    $customer->wait();
    echo $customer->getOutput().$customer->getErrorOutput();
}

SalesOrder::where('status', 'confirmed')->get()->each(fn ($order) => $sales->ship($order));

echo "\nLedger of LAMP-01\n";
foreach (StockMovement::orderBy('id')->get() as $m) {
    printf("  %-8s %+3d on hand %+3d reserved  ->  %d / %d   %s\n",
        $m->movement_type, $m->on_hand_change, $m->reserved_change, $m->on_hand_after, $m->reserved_after, $m->reference);
}

echo "\nLeft: ", app(InventoryService::class)->getAvailable($lamp->id, $warehouse->id), "\n";
Artisan::call('wms:verify');
echo Artisan::output();

DB::disconnect();
array_map(unlink(...), glob("{$file}*"));
