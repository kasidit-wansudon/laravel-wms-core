<?php

use Symfony\Component\Process\Process;
use WMS\Models\Product;
use WMS\Models\Warehouse;
use WMS\Services\InventoryService;
use WMS\Services\PurchaseOrderService;
use WMS\Services\SalesOrderService;
use WMS\Tests\TestCase;

pest()->extend(TestCase::class)->in(__DIR__);

register_shutdown_function(function () {
    foreach (glob(sys_get_temp_dir().'/wms-test-'.getmypid().'.sqlite*') ?: [] as $file) {
        unlink($file);
    }
});

function product(string $sku = 'TEA-100', int $reorderPoint = 0): Product
{
    return Product::firstOrCreate(['sku' => $sku], ['name' => "Product {$sku}", 'reorder_point' => $reorderPoint]);
}

function warehouse(string $code = 'NORTH'): Warehouse
{
    return Warehouse::firstOrCreate(['code' => $code], ['name' => "Warehouse {$code}"]);
}

function inventory(): InventoryService
{
    return app(InventoryService::class);
}

function sales(): SalesOrderService
{
    return app(SalesOrderService::class);
}

function purchasing(): PurchaseOrderService
{
    return app(PurchaseOrderService::class);
}

/** Puts goods on the shelf. */
function stock(Product $product, int $quantity, ?Warehouse $warehouse = null): void
{
    inventory()->receive($product->id, ($warehouse ?? warehouse())->id, $quantity, 'opening');
}

/** @param  array<string, int>  $quantities  sku => quantity */
function order(array $quantities)
{
    return sales()->create(['warehouse_id' => warehouse()->id, 'items' => lines($quantities, 'unit_price')]);
}

/** @param  array<string, int>  $quantities */
function purchase(array $quantities)
{
    $po = purchasing()->create(['warehouse_id' => warehouse()->id, 'items' => lines($quantities, 'unit_cost')]);
    purchasing()->confirm($po);

    return $po;
}

/** @param  array<string, int>  $quantities */
function lines(array $quantities, ?string $price = null): array
{
    return array_map(
        fn (string $sku, int $quantity) => ['product_id' => product($sku)->id, 'quantity' => $quantity] + ($price ? [$price => '2.50'] : []),
        array_keys($quantities), $quantities,
    );
}

/** on hand / reserved */
function shelf(string $sku = 'TEA-100', string $warehouse = 'NORTH'): string
{
    $row = DB::table('wms_inventory')->where(['product_id' => product($sku)->id, 'warehouse_id' => warehouse($warehouse)->id])->first();

    return $row === null ? 'none' : "{$row->qty_on_hand}/{$row->qty_reserved}";
}

/**
 * Starts one PHP process per call, lets them all go when the last one is ready, and counts what
 * they answered. No clock is involved, so a slow machine makes it slow and not wrong.
 *
 * @param  list<list<int|string>>  $calls  the arguments of tests/worker.php
 * @return array<string, int>
 */
function race(array $calls): array
{
    $go = tempnam(sys_get_temp_dir(), 'wms-go-');
    unlink($go);
    $workers = array_map(fn (array $call) => new Process(
        [PHP_BINARY, __DIR__.'/worker.php', $go, ...array_map(strval(...), $call)],
        env: ['WMS_TEST_FILE' => getenv('WMS_TEST_FILE')],
    ), $calls);

    array_walk($workers, fn (Process $worker) => $worker->setTimeout(90)->start());
    array_walk($workers, fn (Process $worker) => $worker->waitUntil(fn ($type, string $output) => str_contains($output, 'ready')));
    touch($go);
    array_walk($workers, fn (Process $worker) => $worker->wait());
    unlink($go);

    $answers = array_count_values(array_map(fn (Process $worker) => trim(substr($worker->getOutput(), strlen('ready')).$worker->getErrorOutput()), $workers));
    ksort($answers);

    return $answers;
}
