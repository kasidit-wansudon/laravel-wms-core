<?php

namespace WMS\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use WMS\Models\SalesOrder;

/** The goods have left the warehouse. */
final class SOShipped implements ShouldDispatchAfterCommit
{
    public function __construct(public readonly SalesOrder $order) {}
}
