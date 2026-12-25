<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use WMS\Events\StockAdjusted;
use WMS\Events\StockLow;
use WMS\Exceptions\InsufficientStock;
use WMS\Exceptions\NotReserved;
use WMS\Models\Inventory;
use WMS\Models\StockMovement;

it('keeps reserved goods on the shelf but no longer available', function () {
    stock(product(), 10);
    inventory()->reserve(product()->id, warehouse()->id, 4);

    expect(shelf())->toBe('10/4')
        ->and(inventory()->getAvailable(product()->id, warehouse()->id))->toBe(6);

    inventory()->release(product()->id, warehouse()->id, 3);

    expect(shelf())->toBe('10/1');
});

it('refuses to reserve more than is available and changes nothing', function () {
    stock(product(), 10);
    inventory()->reserve(product()->id, warehouse()->id, 8);

    expect(fn () => inventory()->reserve(product()->id, warehouse()->id, 3))
        ->toThrow(InsufficientStock::class, '3 requested, 2 available')
        ->and(shelf())->toBe('10/8')
        ->and(StockMovement::count())->toBe(2);
});

it('knows that a product which never arrived is not available', function () {
    expect(inventory()->getAvailable(product()->id, warehouse()->id))->toBe(0)
        ->and(fn () => inventory()->reserve(product()->id, warehouse()->id, 1))->toThrow(InsufficientStock::class);
});

it('does not let one reservation be released or issued under the name of another', function () {
    stock(product(), 10);
    inventory()->reserve(product()->id, warehouse()->id, 4, 'so:1');
    inventory()->reserve(product()->id, warehouse()->id, 1, 'so:2');

    expect(fn () => inventory()->release(product()->id, warehouse()->id, 1))->toThrow(NotReserved::class)
        ->and(fn () => inventory()->issue(product()->id, warehouse()->id, 2, 'so:2'))->toThrow(NotReserved::class)
        ->and(shelf())->toBe('10/5');
});

it('keeps references apart that differ only in upper and lower case', function () {
    stock(product(), 10);
    inventory()->reserve(product()->id, warehouse()->id, 4, 'cart:aB3x');

    expect(fn () => inventory()->release(product()->id, warehouse()->id, 4, 'cart:Ab3X'))->toThrow(NotReserved::class)
        ->and(shelf())->toBe('10/4');
});

it('cannot write off goods that are promised to somebody', function () {
    stock(product(), 10);
    inventory()->reserve(product()->id, warehouse()->id, 4);

    inventory()->adjust(product()->id, warehouse()->id, -6, 'broken');
    expect(fn () => inventory()->adjust(product()->id, warehouse()->id, -1, 'broken'))->toThrow(InsufficientStock::class)
        ->and(shelf())->toBe('4/4');
});

it('moves goods between warehouses as one pair of movements', function (string $from, string $to) {
    warehouse('NORTH');
    warehouse('SOUTH');
    stock(product(), 10, warehouse($from));

    inventory()->transfer(product()->id, warehouse($from)->id, warehouse($to)->id, 4);

    $pair = StockMovement::where('movement_type', 'transfer')->get();
    expect([shelf('TEA-100', $from), shelf('TEA-100', $to)])->toBe(['6/0', '4/0'])
        ->and($pair->sum('on_hand_change'))->toBe(0)
        ->and($pair->pluck('reference')->unique())->toHaveCount(1);

    expect(fn () => inventory()->transfer(product()->id, warehouse($from)->id, warehouse($to)->id, 7))
        ->toThrow(InsufficientStock::class)
        ->and([shelf('TEA-100', $from), shelf('TEA-100', $to)])->toBe(['6/0', '4/0']);
})->with([['NORTH', 'SOUTH'], ['SOUTH', 'NORTH']]);

it('writes the totals after each movement into the ledger', function () {
    stock(product(), 10);
    inventory()->reserve(product()->id, warehouse()->id, 4, 'so:1');
    inventory()->issue(product()->id, warehouse()->id, 4, 'so:1');
    inventory()->adjust(product()->id, warehouse()->id, 2, 'found behind the shelf');

    $rows = StockMovement::orderBy('id')->get()
        ->map(fn ($m) => [$m->movement_type, $m->on_hand_change, $m->reserved_change, $m->on_hand_after, $m->reserved_after]);

    expect($rows->all())->toBe([
        ['receive', 10, 0, 10, 0],
        ['reserve', 0, 4, 10, 4],
        ['issue', -4, -4, 6, 0],
        ['adjust', 2, 0, 8, 0],
    ])->and(DB::table('wms_reservations')->count())->toBe(0);
});

it('refuses quantities that make no sense', function (Closure $call) {
    stock(product(), 10);
    warehouse('SOUTH');

    expect(fn () => $call(product()->id, warehouse()->id))->toThrow(InvalidArgumentException::class)
        ->and(shelf())->toBe('10/0');
})->with([
    'reserve nothing' => [fn ($p, $w) => inventory()->reserve($p, $w, 0)],
    'reserve backwards' => [fn ($p, $w) => inventory()->reserve($p, $w, -5)],
    'release backwards' => [fn ($p, $w) => inventory()->release($p, $w, -5)],
    'issue backwards' => [fn ($p, $w) => inventory()->issue($p, $w, -5)],
    'receive backwards' => [fn ($p, $w) => inventory()->receive($p, $w, -5)],
    'transfer backwards' => [fn ($p, $w) => inventory()->transfer($p, $w, $w + 1, -5)],
    'transfer to itself' => [fn ($p, $w) => inventory()->transfer($p, $w, $w, 5)],
    'adjust by nothing' => [fn ($p, $w) => inventory()->adjust($p, $w, 0, 'why')],
    'adjust without a reason' => [fn ($p, $w) => inventory()->adjust($p, $w, 5, ' ')],
]);

it('reports low stock once, when it falls below the reorder point', function () {
    Event::fake([StockLow::class]);
    $product = product('TEA-100', reorderPoint: 5);
    stock($product, 8);

    inventory()->reserve($product->id, warehouse()->id, 3, 'so:1');
    Event::assertNotDispatched(StockLow::class);

    inventory()->reserve($product->id, warehouse()->id, 1, 'so:2');
    inventory()->reserve($product->id, warehouse()->id, 1, 'so:3');
    inventory()->issue($product->id, warehouse()->id, 1, 'so:3');   // availability does not change here
    Event::assertDispatchedTimes(StockLow::class, 1);
    Event::assertDispatched(fn (StockLow $event) => $event->available === 4 && $event->reorderPoint === 5);

    stock($product, 10);
    inventory()->adjust($product->id, warehouse()->id, -10, 'water damage');
    Event::assertDispatchedTimes(StockLow::class, 2);
});

it('lists active products below their reorder point', function () {
    foreach (['LOW' => 4, 'EDGE' => 5, 'OLD' => 1] as $sku => $quantity) {
        stock(product($sku, reorderPoint: 5), $quantity);
    }
    stock(product('PLENTY', reorderPoint: 5), 9);
    inventory()->reserve(product('PLENTY')->id, warehouse()->id, 6);
    product('OLD')->update(['is_active' => false]);

    expect(inventory()->getLowStock()->pluck('product.sku')->all())->toBe(['LOW', 'PLENTY']);
});

it('says nothing about stock that was rolled back', function () {
    $heard = [];
    Event::listen([StockAdjusted::class, StockLow::class], function (object $event) use (&$heard) {
        $heard[] = class_basename($event);
    });
    stock(product('TEA-100', reorderPoint: 5), 8);

    try {
        DB::transaction(function () {
            inventory()->adjust(product()->id, warehouse()->id, -8, 'count');
            throw new RuntimeException('the application changed its mind');
        });
    } catch (RuntimeException) {
    }

    expect($heard)->toBe([])->and(shelf())->toBe('8/0')->and(StockMovement::count())->toBe(1);

    inventory()->adjust(product()->id, warehouse()->id, -8, 'count');
    expect($heard)->toBe(['StockLow', 'StockAdjusted']);
});

it('tries again when the database ends a deadlock, five times and not for ever', function () {
    stock(product(), 10);
    $deadlocks = 4;
    DB::connection()->beforeExecuting(function (string $sql) use (&$deadlocks) {
        if (str_contains($sql, 'wms_reservations') && $deadlocks-- > 0) {
            throw new PDOException('Deadlock found when trying to get lock; try restarting transaction');
        }
    });

    inventory()->reserve(product()->id, warehouse()->id, 4);
    expect(shelf())->toBe('10/4')->and(StockMovement::count())->toBe(2);

    $deadlocks = 5;
    expect(fn () => inventory()->reserve(product()->id, warehouse()->id, 4))->toThrow(PDOException::class)
        ->and(shelf())->toBe('10/4');
});

it('does not allow the ledger or the totals to be edited through the models', function () {
    stock(product(), 5);

    expect(fn () => StockMovement::first()->forceFill(['on_hand_change' => 500])->save())->toThrow(LogicException::class)
        ->and(fn () => StockMovement::first()->delete())->toThrow(LogicException::class)
        ->and(fn () => Inventory::first()->forceFill(['qty_on_hand' => 9])->save())->toThrow(LogicException::class);
});

it('finds totals that somebody changed behind the back of the ledger', function (Closure $tamper, string $where) {
    stock(product(), 5);
    inventory()->reserve(product()->id, warehouse()->id, 2, 'so:9');
    $this->artisan('wms:verify')->assertSuccessful();

    $tamper();

    $this->artisan('wms:verify')->expectsOutputToContain($where)->assertFailed();
})->with([
    'total' => [fn () => DB::table('wms_inventory')->update(['qty_on_hand' => 6]), 'wms_inventory.qty_on_hand'],
    'reserved' => [fn () => DB::table('wms_inventory')->update(['qty_reserved' => 0]), 'wms_inventory.qty_reserved'],
    'holder' => [fn () => DB::table('wms_reservations')->update(['reference' => 'so:8']), 'wms_reservations.quantity'],
    'lost total' => [fn () => DB::table('wms_inventory')->delete(), 'wms_inventory.qty_on_hand'],
    'lost movement' => [fn () => DB::table('wms_stock_movements')->where('movement_type', 'receive')->delete(), 'wms_inventory.qty_on_hand'],
]);
