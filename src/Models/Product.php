<?php

namespace WMS\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One SKU. A shirt in three sizes is three products. */
class Product extends Model
{
    protected $table = 'wms_products';

    protected $fillable = ['sku', 'name', 'description', 'unit', 'reorder_point', 'is_active'];

    protected $attributes = ['unit' => 'pcs', 'reorder_point' => 0, 'is_active' => true];

    protected $casts = ['reorder_point' => 'integer', 'is_active' => 'boolean'];

    public function inventory(): HasMany
    {
        return $this->hasMany(Inventory::class);
    }
}
