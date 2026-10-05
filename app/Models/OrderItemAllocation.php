<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderItemAllocation extends Model
{
    protected $fillable = [
        'order_item_id', 'order_id', 'product_id', 'vendor_id', 'company_code',
        'grn_id', 'grn_item_id', 'live_sheet_id', 'wsp_revision_id',
        'sku', 'qty', 'vendor_wsp', 'commission_pct',
        'sale_amount', 'commission_amount', 'net_payout',
        'order_date', 'allocation_status', 'allocation_source',
        'metadata', 'allocated_at',
    ];

    protected $casts = [
        'vendor_wsp'        => 'decimal:2',
        'commission_pct'    => 'decimal:2',
        'sale_amount'       => 'decimal:2',
        'commission_amount' => 'decimal:2',
        'net_payout'        => 'decimal:2',
        'order_date'        => 'date',
        'allocated_at'      => 'datetime',
        'metadata'          => 'array',
    ];

    public function orderItem()   { return $this->belongsTo(OrderItem::class); }
    public function order()       { return $this->belongsTo(Order::class); }
    public function product()     { return $this->belongsTo(Product::class); }
    public function vendor()      { return $this->belongsTo(Vendor::class); }
    public function grn()         { return $this->belongsTo(Grn::class); }
    public function grnItem()     { return $this->belongsTo(GrnItem::class); }
    public function liveSheet()   { return $this->belongsTo(LiveSheet::class); }
    public function wspRevision() { return $this->belongsTo(WspRevision::class); }
}
