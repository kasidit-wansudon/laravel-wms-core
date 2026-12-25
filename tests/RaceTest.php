<?php

use Illuminate\Support\Facades\DB;
use WMS\Models\StockMovement;

beforeEach(function () {
    if (DB::getDriverName() === 'sqlite' && (PHP_VERSION_ID < 80400 || version_compare(app()->version(), '12.0', '<'))) {
        $this->markTestSkipped('Immediate transactions on SQLite need Laravel 12 and PHP 8.4, use MySQL or PostgreSQL.');
    }
});

afterEach(fn () => $this->artisan('wms:verify')->assertSuccessful());

it('sells the last five pieces five times, not once more', function () {
    stock(product(), 5);
    $orders = array_map(fn () => ['confirm', order(['TEA-100' => 1])->id], range(1, 12));

    expect(race($orders))->toBe(['InsufficientStock' => 7, 'ok' => 5])
        ->and(shelf())->toBe('5/5');
});

it('ships an order once when several people click', function () {
    stock(product(), 10);
    $order = order(['TEA-100' => 4]);
    sales()->confirm($order);

    expect(race(array_fill(0, 6, ['ship', $order->id])))->toBe(['InvalidTransition' => 5, 'ok' => 1])
        ->and(shelf())->toBe('6/0');
});

it('books a delivery once when the scanner sends it several times', function () {
    $po = purchase(['TEA-100' => 30, 'CUP-1' => 30]);
    $call = ['receive', $po->id, 'DN-1', json_encode(lines(['CUP-1' => 10, 'TEA-100' => 10]))];

    expect(race(array_fill(0, 6, $call)))->toBe(['ok' => 6])
        ->and(shelf())->toBe('10/0')
        ->and($po->receipts()->count())->toBe(1);
});

it('never books more than was ordered when different deliveries meet', function () {
    $po = purchase(['TEA-100' => 25]);
    $calls = array_map(fn (int $n) => ['receive', $po->id, "DN-{$n}", json_encode(lines(['TEA-100' => 10]))], range(1, 5));

    expect(race($calls))->toBe(['DeliveryMismatch' => 3, 'ok' => 2])
        ->and(shelf())->toBe('20/0');
});

it('keeps every piece while transfers run in both directions', function () {
    $north = warehouse('NORTH')->id;
    $south = warehouse('SOUTH')->id;
    stock(product(), 100, warehouse('NORTH'));
    stock(product(), 100, warehouse('SOUTH'));

    $calls = [];
    foreach (range(1, 3) as $ignored) {
        $calls[] = ['shuttle', product()->id, $north, $south, 25];
        $calls[] = ['shuttle', product()->id, $south, $north, 25];
    }

    expect(race($calls))->toBe(['ok' => 6])
        ->and([shelf('TEA-100', 'NORTH'), shelf('TEA-100', 'SOUTH')])->toBe(['100/0', '100/0'])
        ->and(StockMovement::where('movement_type', 'transfer')->count())->toBe(300);
});

it('gets orders with the same products in different order through', function () {
    foreach (['TEA-100', 'CUP-1', 'POT-1'] as $sku) {
        stock(product($sku), 1000);
    }
    $quantities = ['TEA-100' => 1, 'CUP-1' => 2, 'POT-1' => 3];
    $orders = [
        ['warehouse_id' => warehouse()->id, 'items' => lines($quantities, 'unit_price')],
        ['warehouse_id' => warehouse()->id, 'items' => lines(array_reverse($quantities), 'unit_price')],
    ];
    $calls = array_map(fn (int $n) => ['churn', json_encode($orders[$n % 2]), 10], range(1, 6));

    expect(race($calls))->toBe(['ok' => 6])
        ->and([shelf('TEA-100'), shelf('CUP-1'), shelf('POT-1')])->toBe(['1000/0', '1000/0', '1000/0']);
});

it('keeps the total right when many people put away the first pieces of a product', function () {
    $po = array_map(fn () => purchase(['TEA-100' => 3]), range(1, 8));
    $line = json_encode(lines(['TEA-100' => 3]));

    expect(race(array_map(fn ($po) => ['receive', $po->id, 'DN-1', $line], $po)))->toBe(['ok' => 8])
        ->and(shelf())->toBe('24/0');
});
