<?php

namespace WMS\Exceptions;

final class NotReserved extends WMSException
{
    public function __construct(int $productId, int $quantity, string $reference)
    {
        $holder = $reference === '' ? 'without a reference' : "for {$reference}";

        parent::__construct("Product {$productId}: fewer than {$quantity} are reserved {$holder}.");
    }
}
