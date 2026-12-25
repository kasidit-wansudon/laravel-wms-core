<?php

namespace WMS\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use WMS\Events\StockAdjusted;
use WMS\Events\StockLow;
use WMS\Exceptions\InsufficientStock;
use WMS\Exceptions\NotReserved;
use WMS\Models\Inventory;
use WMS\Models\Product;
use WMS\Models\StockMovement;

/**
 * The only place that changes stock. Every change is one ledger row plus one update of the running
 * totals, in one transaction. The rule "never more reserved than on hand, never below zero" is the
 * WHERE clause of that update, so the database decides who gets the last piece, not a value that
 * was read a moment earlier.
 */
final class InventoryService
{
    /** Attempts when the database picks this transaction as the loser of a deadlock. */
    public const ATTEMPTS = 5;

    public function reserve(int $productId, int $warehouseId, int $qty, string $reference = ''): void
    {
        $this->positive($qty);

        DB::transaction(function () use ($productId, $warehouseId, $qty, $reference) {
            $this->move('reserve', $productId, $warehouseId, 0, $qty, $reference);

            DB::table('wms_reservations')->upsert(
                [['product_id' => $productId, 'warehouse_id' => $warehouseId, 'reference' => $reference, 'quantity' => $qty]],
                ['product_id', 'warehouse_id', 'reference'],
                ['quantity' => $this->plus('wms_reservations.quantity', $qty)],
            );
        }, self::ATTEMPTS);
    }

    public function release(int $productId, int $warehouseId, int $qty, string $reference = ''): void
    {
        $this->positive($qty);

        DB::transaction(function () use ($productId, $warehouseId, $qty, $reference) {
            $this->dropReservation($productId, $warehouseId, $qty, $reference);
            $this->move('release', $productId, $warehouseId, 0, -$qty, $reference);
        }, self::ATTEMPTS);
    }

    /** Goods come in. */
    public function receive(int $productId, int $warehouseId, int $qty, string $reference = ''): void
    {
        $this->positive($qty);
        $this->move('receive', $productId, $warehouseId, $qty, 0, $reference);
    }

    /** Goods go out, out of what was reserved under this reference. */
    public function issue(int $productId, int $warehouseId, int $qty, string $reference = ''): void
    {
        $this->positive($qty);

        DB::transaction(function () use ($productId, $warehouseId, $qty, $reference) {
            $this->dropReservation($productId, $warehouseId, $qty, $reference);
            $this->move('issue', $productId, $warehouseId, -$qty, -$qty, $reference);
        }, self::ATTEMPTS);
    }

    /** Correct the stock by $qty, up or down. Reserved goods cannot be written off. */
    public function adjust(int $productId, int $warehouseId, int $qty, string $note): void
    {
        if ($qty === 0 || trim($note) === '') {
            throw new InvalidArgumentException('An adjustment needs a quantity other than zero and a note that explains it.');
        }

        DB::transaction(function () use ($productId, $warehouseId, $qty, $note) {
            event(new StockAdjusted($this->move('adjust', $productId, $warehouseId, $qty, 0, '', $note)));
        }, self::ATTEMPTS);
    }

    public function transfer(int $productId, int $fromWarehouse, int $toWarehouse, int $qty): void
    {
        $this->positive($qty);

        if ($fromWarehouse === $toWarehouse) {
            throw new InvalidArgumentException('A transfer needs two different warehouses.');
        }

        // Always in the order of the warehouse ids: two transfers in opposite directions then wait
        // for each other instead of deadlocking.
        $changes = [$fromWarehouse => -$qty, $toWarehouse => $qty];
        ksort($changes);

        DB::transaction(function () use ($productId, $changes) {
            $reference = 'transfer:'.Str::ulid();

            foreach ($changes as $warehouseId => $change) {
                $this->move('transfer', $productId, $warehouseId, $change, 0, $reference);
            }
        }, self::ATTEMPTS);
    }

    public function getAvailable(int $productId, int $warehouseId): int
    {
        return (int) DB::table('wms_inventory')
            ->where(['product_id' => $productId, 'warehouse_id' => $warehouseId])
            ->value('qty_available');
    }

    /** @return Collection<int, Inventory> active products below their reorder point, per warehouse */
    public function getLowStock(): Collection
    {
        return Inventory::query()
            ->select('wms_inventory.*')
            ->join('wms_products', 'wms_products.id', '=', 'wms_inventory.product_id')
            ->where('wms_products.is_active', true)
            ->whereColumn('wms_inventory.qty_available', '<', 'wms_products.reorder_point')
            ->with('product', 'warehouse')
            ->orderBy('wms_inventory.product_id')
            ->orderBy('wms_inventory.warehouse_id')
            ->get();
    }

    private function move(
        string $type, int $productId, int $warehouseId, int $onHand, int $reserved, string $reference, ?string $note = null,
    ): StockMovement {
        return DB::transaction(function () use ($type, $productId, $warehouseId, $onHand, $reserved, $reference, $note) {
            $row = DB::table('wms_inventory')->where(['product_id' => $productId, 'warehouse_id' => $warehouseId]);

            if ($onHand > 0) {
                DB::table('wms_inventory')->upsert(
                    [['product_id' => $productId, 'warehouse_id' => $warehouseId, 'qty_on_hand' => $onHand, 'updated_at' => now()]],
                    ['product_id', 'warehouse_id'],
                    ['qty_on_hand' => $this->plus('wms_inventory.qty_on_hand', $onHand), 'updated_at'],
                );
            } else {
                $changed = (clone $row)
                    ->whereRaw('qty_on_hand + ? >= qty_reserved + ?', [$onHand, $reserved])
                    ->update([
                        'qty_on_hand' => DB::raw("qty_on_hand + ({$onHand})"),
                        'qty_reserved' => DB::raw("qty_reserved + ({$reserved})"),
                        'updated_at' => now(),
                    ]);

                if ($changed === 0) {
                    // Under a lock, because a plain read of MySQL still shows the stock of the moment
                    // when the transaction began: "1 requested, 5 available".
                    $available = (int) $row->lockForUpdate()->value('qty_available');

                    throw new InsufficientStock($productId, $warehouseId, max(-$onHand, $reserved), $available);
                }
            }

            // This transaction holds the row now, so these are the totals right after this movement.
            $total = $row->first();

            $movement = new StockMovement;
            $movement->forceFill([
                'product_id' => $productId,
                'warehouse_id' => $warehouseId,
                'movement_type' => $type,
                'on_hand_change' => $onHand,
                'reserved_change' => $reserved,
                'on_hand_after' => $total->qty_on_hand,
                'reserved_after' => $total->qty_reserved,
                'reference' => $reference,
                'note' => $note,
                'created_by' => Auth::id(),
                'created_at' => now(),
            ])->saveQuietly();

            $this->announceLowStock($productId, $warehouseId, (int) $total->qty_available, $reserved - $onHand);

            return $movement;
        }, self::ATTEMPTS);
    }

    private function announceLowStock(int $productId, int $warehouseId, int $available, int $taken): void
    {
        if ($taken <= 0) {
            return;
        }

        $reorderPoint = (int) Product::whereKey($productId)->value('reorder_point');

        if ($available < $reorderPoint && $available + $taken >= $reorderPoint) {
            event(new StockLow($productId, $warehouseId, $available, $reorderPoint));
        }
    }

    /** One order must not be able to free or ship what another order holds. */
    private function dropReservation(int $productId, int $warehouseId, int $qty, string $reference): void
    {
        // Same lock order as reserve(): first the inventory row, then the reservation.
        DB::table('wms_inventory')->where(['product_id' => $productId, 'warehouse_id' => $warehouseId])->lockForUpdate()->first();

        $row = DB::table('wms_reservations')
            ->where(['product_id' => $productId, 'warehouse_id' => $warehouseId, 'reference' => $reference]);

        if ((clone $row)->where('quantity', '>=', $qty)->update(['quantity' => DB::raw("quantity - {$qty}")]) === 0) {
            throw new NotReserved($productId, $qty, $reference);
        }

        $row->where('quantity', 0)->delete();
    }

    private function plus(string $column, int $qty): mixed
    {
        // Qualified, because PostgreSQL does not know which of the two rows of an upsert is meant.
        return DB::raw(DB::connection()->getQueryGrammar()->wrap($column)." + {$qty}");
    }

    private function positive(int $qty): void
    {
        if ($qty <= 0) {
            throw new InvalidArgumentException("Quantity must be positive, got {$qty}.");
        }
    }
}
