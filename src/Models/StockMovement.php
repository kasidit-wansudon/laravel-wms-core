<?php

namespace WMS\Models;

use Illuminate\Database\Eloquent\Model;

class StockMovement extends Model
{
    use WrittenByInventoryService;

    protected $table = 'wms_stock_movements';

    public const UPDATED_AT = null;

    protected $casts = [
        'on_hand_change' => 'integer', 'reserved_change' => 'integer',
        'on_hand_after' => 'integer', 'reserved_after' => 'integer',
    ];
}
