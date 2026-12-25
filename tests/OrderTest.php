<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use WMS\Events\POReceived;
use WMS\Events\SOShipped;
use WMS\Exceptions\DeliveryMismatch;
use WMS\Exceptions\InsufficientStock;
use WMS\Exceptions\InvalidTransition;
use WMS\Models\SalesOrder;
use WMS\Models\StockMovement;

afterEach(fn () => $this->artisan('wms:verify')->assertSuccessful());

it('takes a sales order from pending to delivered', function () {
    Event::fake([SOShipped::class]);
    stock(product(), 10);
    $order = order(['TEA-100' => 3]);

    expect([$order->so_number, $order->status, $order->total_amount, shelf()])->toBe(['SO-000001', 'pending', '7.50', '10/0']);

    sales()->confirm($order);
    expect([$order->status, shelf()])->toBe(['confirmed', '10/3']);

    sales()->ship($order);
    expect([$order->status, shelf()])->toBe(['shipped', '7/0'])
        ->and($order->shipped_at)->not->toBeNull();
    Event::assertDispatched(fn (SOShipped $event) => $event->order->is($order));

    sales()->deliver($order);
    expect($order->status)->toBe('delivered')->and($order->delivered_at)->not->toBeNull();
});

it('reserves the whole order or nothing', function () {
    stock(product('TEA-100'), 10);
    stock(product('CUP-1'), 1);
    $order = order(['TEA-100' => 5, 'CUP-1' => 2]);

    expect(fn () => sales()->confirm($order))->toThrow(InsufficientStock::class)
        ->and($order->fresh()->status)->toBe('pending')
        ->and([shelf('TEA-100'), shelf('CUP-1')])->toBe(['10/0', '1/0']);
});

it('locks products in the same order whatever the order of the lines', function () {
    $po = purchase(['TEA-100' => 5, 'CUP-1' => 5, 'POT-1' => 5]);
    purchasing()->receive($po, 'DN-1', lines(['POT-1' => 5, 'TEA-100' => 5, 'CUP-1' => 5]));
    sales()->confirm(order(['CUP-1' => 1, 'POT-1' => 1, 'TEA-100' => 1]));

    expect(StockMovement::orderBy('id')->pluck('product_id')->map(intval(...))->all())->toBe([1, 2, 3, 1, 2, 3]);
});

it('gives reserved goods back when an order is cancelled', function () {
    stock(product(), 5);
    $first = order(['TEA-100' => 5]);
    $second = order(['TEA-100' => 5]);
    sales()->confirm($first);

    sales()->cancel($first);
    sales()->confirm($second);

    expect([$first->status, $second->status, shelf()])->toBe(['cancelled', 'confirmed', '5/5']);
});

it('cancels a pending order without touching the stock others hold', function () {
    stock(product(), 5);
    sales()->confirm(order(['TEA-100' => 5]));
    $pending = order(['TEA-100' => 5]);

    sales()->cancel($pending);

    expect([$pending->status, shelf()])->toBe(['cancelled', '5/5']);
});

it('refuses steps that skip or repeat a status', function (array $steps, string $refused) {
    stock(product(), 50);
    $order = order(['TEA-100' => 5]);
    foreach ($steps as $step) {
        sales()->{$step}($order);
    }
    $before = shelf();

    expect(fn () => sales()->{$refused}($order))->toThrow(InvalidTransition::class)
        ->and(shelf())->toBe($before);
})->with([
    'ship unconfirmed' => [[], 'ship'],
    'confirm twice' => [['confirm'], 'confirm'],
    'deliver unshipped' => [['confirm'], 'deliver'],
    'ship twice' => [['confirm', 'ship'], 'ship'],
    'cancel shipped' => [['confirm', 'ship'], 'cancel'],
    'revive cancelled' => [['cancel'], 'confirm'],
]);

it('looks at the stored status, not at the one in an old model', function () {
    stock(product(), 10);
    $order = order(['TEA-100' => 5]);
    $stale = SalesOrder::find($order->id);
    sales()->confirm($order);

    expect(fn () => sales()->confirm($stale))->toThrow(InvalidTransition::class)->and(shelf())->toBe('10/5');
});

it('adds money without the rounding of floats', function () {
    $order = sales()->create(['warehouse_id' => warehouse()->id, 'items' => [
        ['product_id' => product('A')->id, 'quantity' => 3, 'unit_price' => 0.1],
        ['product_id' => product('B')->id, 'quantity' => 1000000, 'unit_price' => '19.99'],
        ['product_id' => product('C')->id, 'quantity' => 7, 'unit_price' => '1.15'],
    ]]);

    expect($order->total_amount)->toBe('19990008.35');

    $cheap = sales()->create(['warehouse_id' => warehouse()->id, 'items' => [
        ['product_id' => product('A')->id, 'quantity' => 1, 'unit_price' => '0.05'],
    ]]);
    expect($cheap->total_amount)->toBe('0.05');
});

it('refuses orders that cannot be fulfilled as written', function (Closure $change, string $field) {
    $data = ['warehouse_id' => warehouse()->id, 'items' => [['product_id' => product()->id, 'quantity' => 1, 'unit_price' => 1]]];

    try {
        sales()->create($change($data));
        $this->fail('The order was accepted.');
    } catch (ValidationException $e) {
        expect(array_keys($e->errors()))->toContain($field)->and(SalesOrder::count())->toBe(0);
    }
})->with([
    'no items' => [fn ($d) => ['items' => []] + $d, 'items'],
    'unknown product' => [fn ($d) => array_replace_recursive($d, ['items' => [['product_id' => 999]]]), 'items.0.product_id'],
    'retired product' => [function ($d) {
        product()->update(['is_active' => false]);

        return $d;
    }, 'items.0.product_id'],
    'closed warehouse' => [function ($d) {
        warehouse()->update(['is_active' => false]);

        return $d;
    }, 'warehouse_id'],
    'same product twice' => [fn ($d) => ['items' => [$d['items'][0], $d['items'][0]]] + $d, 'items.0.product_id'],
    'more than a million' => [fn ($d) => array_replace_recursive($d, ['items' => [['quantity' => 1000001]]]), 'items.0.quantity'],
    'more than 200 lines' => [fn ($d) => ['items' => array_fill(0, 201, $d['items'][0])] + $d, 'items'],
    'negative quantity' => [fn ($d) => array_replace_recursive($d, ['items' => [['quantity' => -1]]]), 'items.0.quantity'],
    'fraction of a cent' => [fn ($d) => array_replace_recursive($d, ['items' => [['unit_price' => '0.005']]]), 'items.0.unit_price'],
]);

it('receives a purchase order in parts', function () {
    Event::fake([POReceived::class]);
    $po = purchase(['TEA-100' => 10, 'CUP-1' => 4]);

    purchasing()->receive($po, 'DN-1', lines(['TEA-100' => 6]));
    expect([$po->po_number, $po->status, shelf()])->toBe(['PO-000001', 'partial', '6/0']);
    Event::assertNotDispatched(POReceived::class);

    purchasing()->receive($po, 'DN-2', lines(['CUP-1' => 4, 'TEA-100' => 4]));
    expect([$po->status, shelf(), shelf('CUP-1')])->toBe(['received', '10/0', '4/0']);
    Event::assertDispatchedTimes(POReceived::class, 1);
});

it('announces no shipment and no arrival that was rolled back', function () {
    $heard = [];
    Event::listen([SOShipped::class, POReceived::class], function (object $event) use (&$heard) {
        $heard[] = class_basename($event);
    });
    $po = purchase(['TEA-100' => 5]);
    stock(product(), 5);
    $order = order(['TEA-100' => 5]);
    sales()->confirm($order);

    $both = function () use ($po, $order) {
        purchasing()->receive($po, 'DN-1', lines(['TEA-100' => 5]));
        sales()->ship($order);
    };

    expect(fn () => DB::transaction(function () use ($both) {
        $both();
        throw new RuntimeException('the printer is on fire');
    }))->toThrow(RuntimeException::class)->and($heard)->toBe([])->and(shelf())->toBe('5/5');

    $both();
    expect($heard)->toBe(['POReceived', 'SOShipped']);
});

it('answers a repeated delivery note with the first receipt, also after the order is complete', function () {
    $po = purchase(['TEA-100' => 10, 'CUP-1' => 4]);
    $first = purchasing()->receive($po, 'DN-1', lines(['TEA-100' => 10, 'CUP-1' => 4]));

    $again = purchasing()->receive($po, 'DN-1', lines(['CUP-1' => 4, 'TEA-100' => 10]));

    expect($again->is($first))->toBeTrue()
        ->and(shelf())->toBe('10/0')
        ->and(StockMovement::count())->toBe(2);
});

it('refuses a delivery that does not fit the order', function (string $note, Closure $lines) {
    $po = purchase(['TEA-100' => 10]);
    purchasing()->receive($po, 'DN-1', lines(['TEA-100' => 6]));

    expect(fn () => purchasing()->receive($po, $note, $lines()))->toThrow(DeliveryMismatch::class)
        ->and([$po->fresh()->status, shelf()])->toBe(['partial', '6/0']);
})->with([
    'more than is open' => ['DN-2', fn () => lines(['TEA-100' => 5])],
    'product that was not ordered' => ['DN-2', fn () => lines(['TEA-100' => 1, 'CUP-1' => 1])],
    'known note with other quantities' => ['DN-1', fn () => lines(['TEA-100' => 4])],
]);

it('receives only what was confirmed and not cancelled', function () {
    $draft = purchasing()->create(['warehouse_id' => warehouse()->id, 'items' => lines(['TEA-100' => 5], 'unit_cost')]);
    expect(fn () => purchasing()->receive($draft, 'DN-1', lines(['TEA-100' => 5])))->toThrow(InvalidTransition::class);

    $partial = purchase(['TEA-100' => 5]);
    purchasing()->receive($partial, 'DN-1', lines(['TEA-100' => 2]));
    purchasing()->cancel($partial);

    expect([$partial->status, shelf()])->toBe(['cancelled', '2/0'])
        ->and(fn () => purchasing()->receive($partial, 'DN-2', lines(['TEA-100' => 3])))->toThrow(InvalidTransition::class)
        ->and(fn () => purchasing()->cancel($partial))->toThrow(InvalidTransition::class);
});
