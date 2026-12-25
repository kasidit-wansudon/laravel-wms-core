<?php

namespace WMS\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** draft -> confirmed -> partial -> received, or cancelled at any point before received. */
class PurchaseOrder extends Model
{
    protected $table = 'wms_purchase_orders';

    protected $guarded = [];

    protected $casts = ['expected_date' => 'date:Y-m-d', 'total_amount' => 'decimal:2', 'created_by' => 'string'];

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class, 'po_id');
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(Receipt::class, 'po_id');
    }
}
