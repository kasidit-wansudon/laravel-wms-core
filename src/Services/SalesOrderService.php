<?php

namespace WMS\Services;

use Illuminate\Support\Facades\DB;
use WMS\Events\SOShipped;
use WMS\Exceptions\InvalidTransition;
use WMS\Models\SalesOrder;

final class SalesOrderService
{
    public function __construct(private readonly InventoryService $inventory) {}

    /** @param  array<string, mixed>  $data */
    public function create(array $data): SalesOrder
    {
        return OrderDraft::store(SalesOrder::class, 'SO', 'unit_price', $data, [
            'customer_id' => ['nullable', 'integer', 'min:1'],
            'shipping_address' => ['nullable', 'string', 'max:1000'],
        ]);
    }

    /** Reserves every line, or nothing at all when one of them is short. */
    public function confirm(SalesOrder $so): void
    {
        $this->advance($so, ['pending'], 'confirmed', $this->inventory->reserve(...));
    }

    public function ship(SalesOrder $so): void
    {
        $this->advance($so, ['confirmed'], 'shipped', $this->inventory->issue(...));
    }

    public function deliver(SalesOrder $so): void
    {
        $this->advance($so, ['shipped'], 'delivered');
    }

    public function cancel(SalesOrder $so): void
    {
        // Only a confirmed order holds stock.
        $this->advance($so, ['pending', 'confirmed'], 'cancelled', $this->inventory->release(...));
    }

    /**
     * Locks the order, checks its status and moves the stock of every line. The status is read under
     * the lock, so a double click ships once and the second click gets an InvalidTransition.
     *
     * @param  list<string>  $from
     * @param  null|callable(int, int, int, string): void  $moveStock
     */
    private function advance(SalesOrder $so, array $from, string $to, ?callable $moveStock = null): void
    {
        DB::transaction(function () use ($so, $from, $to, $moveStock) {
            $order = SalesOrder::lockForUpdate()->findOrFail($so->getKey());

            if (! in_array($order->status, $from, true)) {
                throw new InvalidTransition($order->so_number, $order->status, $to);
            }

            if ($moveStock !== null && ! ($order->status === 'pending' && $to === 'cancelled')) {
                // By product id, so that two orders with the same products cannot deadlock.
                foreach ($order->items()->orderBy('product_id')->get() as $item) {
                    $moveStock($item->product_id, $order->warehouse_id, $item->qty_ordered, "so:{$order->id}");
                }
            }

            $order->update(['status' => $to] + match ($to) {
                'shipped' => ['shipped_at' => now()],
                'delivered' => ['delivered_at' => now()],
                default => [],
            });

            if ($to === 'shipped') {
                event(new SOShipped($order));
            }
        }, InventoryService::ATTEMPTS);

        $so->refresh();
    }
}
