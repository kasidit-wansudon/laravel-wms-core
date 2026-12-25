<?php

namespace WMS\Exceptions;

final class InsufficientStock extends WMSException
{
    public function __construct(
        public readonly int $productId,
        public readonly int $warehouseId,
        public readonly int $requested,
        public readonly int $available,
    ) {
        parent::__construct("Product {$productId}: {$requested} requested, {$available} available in warehouse {$warehouseId}.");
    }

    protected function details(): array
    {
        return [
            'product_id' => $this->productId,
            'warehouse_id' => $this->warehouseId,
            'requested' => $this->requested,
            'available' => $this->available,
        ];
    }
}
