<?php

namespace WMS\Models;

use LogicException;

/** Stock changes only through InventoryService, so that no quantity moves without a ledger row. */
trait WrittenByInventoryService
{
    protected static function bootWrittenByInventoryService(): void
    {
        $refuse = fn () => throw new LogicException(
            class_basename(static::class).' is written by InventoryService only. Correct stock with adjust().'
        );

        static::saving($refuse);
        static::deleting($refuse);
    }
}
