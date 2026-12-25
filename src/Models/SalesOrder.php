<?php

namespace WMS\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** pending -> confirmed -> shipped -> delivered, or cancelled at any point before shipped. */
class SalesOrder extends Model
{
    protected $table = 'wms_sales_orders';

    protected $guarded = [];

    protected $casts = ['total_amount' => 'decimal:2', 'shipped_at' => 'datetime', 'delivered_at' => 'datetime'];

    public function items(): HasMany
    {
        return $this->hasMany(SalesOrderItem::class, 'so_id');
    }
}
