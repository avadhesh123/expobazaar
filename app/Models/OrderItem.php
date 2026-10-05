<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderItem extends Model
{
    protected $fillable = [
        'order_id', 'product_id', 'vendor_id', 'quantity',
        'unit_price', 'total_price', 'discount', 'tax', 'sku',
        'material_cost', 'consignment_id','shipped_qty'
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }
    public function product()
    {
        return $this->belongsTo(Product::class);
    }
    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }
    public function allocations()
    {
        return $this->hasMany(\App\Models\OrderItemAllocation::class);
    }
}
