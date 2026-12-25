<?php

namespace WMS\Models;

use Illuminate\Database\Eloquent\Model;

class SalesOrderItem extends Model
{
    protected $table = 'wms_sales_order_items';

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = ['qty_ordered' => 'integer', 'unit_price' => 'decimal:2'];
}
