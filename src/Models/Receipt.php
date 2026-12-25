<?php

namespace WMS\Models;

use Illuminate\Database\Eloquent\Model;

/** One delivery against a purchase order. `lines` maps product id to the quantity that arrived. */
class Receipt extends Model
{
    protected $table = 'wms_receipts';

    protected $guarded = [];

    public const UPDATED_AT = null;

    protected $casts = ['lines' => 'array', 'created_by' => 'string'];
}
