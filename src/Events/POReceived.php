<?php

namespace WMS\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use WMS\Models\PurchaseOrder;

/** The last outstanding piece of the purchase order has arrived. */
final class POReceived implements ShouldDispatchAfterCommit
{
    public function __construct(public readonly PurchaseOrder $order) {}
}
