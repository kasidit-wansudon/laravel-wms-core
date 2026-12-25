<?php

namespace WMS\Models;

use Illuminate\Database\Eloquent\Model;

class PurchaseOrderItem extends Model
{
    protected $table = 'wms_purchase_order_items';

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = ['qty_ordered' => 'integer', 'qty_received' => 'integer', 'unit_cost' => 'decimal:2'];
}
