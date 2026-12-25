<?php

/*
 * One of several people who act in the same moment. Started by race() in tests/Pest.php:
 *
 *     php worker.php <file to wait for> <action> <arguments of the action>
 */

use Orchestra\Testbench\Foundation\Application;
use WMS\Exceptions\InsufficientStock;
use WMS\Exceptions\WMSException;
use WMS\Models\PurchaseOrder;
use WMS\Models\SalesOrder;
use WMS\Services\InventoryService;
use WMS\Services\PurchaseOrderService;
use WMS\Services\SalesOrderService;
use WMS\Tests\TestCase;
use WMS\WMSServiceProvider;

error_reporting(E_ALL & ~E_DEPRECATED);

require __DIR__.'/../vendor/autoload.php';

[, $go, $action] = $argv;
$args = array_slice($argv, 3);

$app = Application::create(options: ['extra' => ['providers' => [WMSServiceProvider::class]]]);
TestCase::database($app);

$stock = $app->make(InventoryService::class);
$sales = $app->make(SalesOrderService::class);
$purchasing = $app->make(PurchaseOrderService::class);

DB::connection()->getPdo();

echo "ready\n";
while (! file_exists($go)) {
    usleep(200);
}

try {
    match ($action) {
        'confirm' => $sales->confirm(SalesOrder::findOrFail($args[0])),
        'ship' => $sales->ship(SalesOrder::findOrFail($args[0])),
        'receive' => $purchasing->receive(PurchaseOrder::findOrFail($args[0]), $args[1], json_decode($args[2], true)),
        'shuttle' => (function () use ($stock, $args) {
            [$product, $from, $to, $times] = array_map(intval(...), $args);

            for ($i = 0; $i < $times; $i++) {
                $stock->transfer($product, $from, $to, 1);
            }
        })(),
        'churn' => (function () use ($sales, $args) {
            for ($i = 0; $i < (int) $args[1]; $i++) {
                $order = $sales->create(json_decode($args[0], true));
                $sales->confirm($order);
                $sales->cancel($order);
            }
        })(),
    };
    echo 'ok';
} catch (InsufficientStock $e) {
    echo "{$e->available} left";
} catch (WMSException $e) {
    echo class_basename($e);
} catch (Throwable $e) {
    echo $e::class.': '.$e->getMessage();
}
