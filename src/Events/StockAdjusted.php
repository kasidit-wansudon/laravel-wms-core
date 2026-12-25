<?php

namespace WMS\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use WMS\Models\StockMovement;

/** Somebody corrected the stock by hand. */
final class StockAdjusted implements ShouldDispatchAfterCommit
{
    public function __construct(public readonly StockMovement $movement) {}
}
