<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_number',
        'platform_order_id',
        'sales_channel_id',
        'customer_id',
        'company_code',
        'order_date',
        'subtotal',
        'shipping_amount',
        'tax_amount',
        'discount_amount',
        'total_amount',
        'currency',
        'tracking_id',
        'tracking_url',
        'shipping_provider',
        'shipment_status',
        'shipped_date',
        'delivered_date',
        'customer_name',
        'customer_email',
        'shipping_address',
        'shipping_city',
        'shipping_state',
        'shipping_country',
        'shipping_pincode',
        'payment_status',
        'status',
        'uploaded_by',
        'remarks',
        'invoice_number',
        'customer_phone',
        'customer_type',
        'company_name',
        'shipping_method',
        'warehouse_id',
        'shipped_qty',
        'shipped_amount',
        'shipping_cost',
        'carrier',
        'ship_date',
        'current_status',
        'delivery_date',
        'material_cost',
        'order_processing_charges',
        'updated_by',
        'cancellation_reason',
        'cancelled_at',
        'cancelled_by',
        'order_pack_type',
    ];

    protected $casts = [
        'order_date' => 'date',
        'shipped_date' => 'date',
        'delivered_date' => 'date',
        'ship_date' => 'date',
        'delivery_date' => 'date',
        'cancelled_at' => 'datetime'
    ];

    public function salesChannel()
    {
        return $this->belongsTo(SalesChannel::class);
    }
    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }
    public function items()
    {
        return $this->hasMany(OrderItem::class);
    }
    public function receivable()
    {
        return $this->hasOne(FinanceReceivable::class);
    }
    public function chargebacks()
    {
        return $this->hasMany(Chargeback::class);
    }
    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
    public function warehouse()
    {
        return $this->belongsTo(\App\Models\Warehouse::class);
    }

    public function scopeByCompanyCode($query, $code)
    {
        return $query->where('company_code', $code);
    }
    public function scopeUnpaid($query)
    {
        return $query->where('payment_status', 'unpaid');
    }
    public function scopePendingShipment($query)
    {
        return $query->where('shipment_status', 'pending');
    }
    // In Order Model
    public function scopeByOrderNumber($query, string $orderNumber)
    {
        return $query->where('order_number', $orderNumber);
    }
    public static function findByOrderNumber(string $orderNumber)
    {
        return self::where('order_number', $orderNumber)->first();
    }
    public function trackings()
    {
        return $this->hasMany(OrderTracking::class)->latest();
    }
    public function itemAllocations()
    {
        return $this->hasMany(\App\Models\OrderItemAllocation::class);
    }

    public static function generateOrderNumber(string $companyCode): string
    {
        $prefix = 'ORD-' . $companyCode . '-';

        // Atomic increment — never goes backwards, even after delete
        $counter = \DB::table('number_counters')
            ->where('entity', 'order')
            ->where('company_code', $companyCode)
            ->lockForUpdate()
            ->first();

        if (!$counter) {
            $maxNum = (int) static::withoutGlobalScopes()
                ->where('order_number', 'like', $prefix . '%')
                ->selectRaw("MAX(CAST(REPLACE(order_number, '{$prefix}', '') AS UNSIGNED)) as max_num")
                ->value('max_num');

            \DB::table('number_counters')->insert([
                'entity' => 'order',
                'company_code' => $companyCode,
                'last_number' => $maxNum + 1,
            ]);

            return $prefix . str_pad($maxNum + 1, 6, '0', STR_PAD_LEFT);
        }

        $next = $counter->last_number + 1;

        \DB::table('number_counters')
            ->where('entity', 'order')
            ->where('company_code', $companyCode)
            ->update(['last_number' => $next]);

        return $prefix . str_pad($next, 6, '0', STR_PAD_LEFT);
    }


}
