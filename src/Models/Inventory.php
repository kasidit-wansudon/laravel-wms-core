<?php

namespace WMS\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Inventory extends Model
{
    use WrittenByInventoryService;

    protected $table = 'wms_inventory';

    protected $primaryKey = null;

    public $incrementing = false;

    public const CREATED_AT = null;

    protected $casts = ['qty_on_hand' => 'integer', 'qty_reserved' => 'integer', 'qty_available' => 'integer'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }
}
