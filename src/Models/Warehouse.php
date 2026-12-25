<?php

namespace WMS\Models;

use Illuminate\Database\Eloquent\Model;

class Warehouse extends Model
{
    protected $table = 'wms_warehouses';

    protected $fillable = ['code', 'name', 'address', 'is_active'];

    protected $attributes = ['is_active' => true];

    protected $casts = ['is_active' => 'boolean'];
}
