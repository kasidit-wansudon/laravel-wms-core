<?php

namespace WMS\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/** The available quantity has just fallen below the reorder point. Fired once per fall, not for every movement below it. */
final class StockLow implements ShouldDispatchAfterCommit
{
    public function __construct(
        public readonly int $productId,
        public readonly int $warehouseId,
        public readonly int $available,
        public readonly int $reorderPoint,
    ) {}
}
