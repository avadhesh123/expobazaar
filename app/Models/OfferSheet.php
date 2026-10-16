<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class OfferSheet extends Model
{
    use HasFactory;
    use \App\Traits\FiltersByCompany;//, SoftDeletes;

    protected $fillable = [
        'offer_sheet_number', 'vendor_id', 'company_code', 'status',
        'total_products', 'selected_products', 'reviewed_by', 'reviewed_at', 'remarks','uploaded_file',
    ];

    protected $casts = ['reviewed_at' => 'datetime'];

    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }
    public function items()
    {
        return $this->hasMany(OfferSheetItem::class);
    }
    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
    public function consignment()
    {
        return $this->hasOne(Consignment::class);
    }

    public function selectedItems()
    {
        return $this->items()->where('is_selected', true);
    }

    public static function generateNumber(string $companyCode): string
    {
        $prefix = 'OS-' . $companyCode . '-';

        $counter = \DB::table('number_counters')
            ->where('entity', 'offer_sheet')
            ->where('company_code', $companyCode)
            ->lockForUpdate()
            ->first();

        if (!$counter) {
            $maxNum = (int) static::withoutGlobalScopes()
                ->where('offer_sheet_number', 'like', $prefix . '%')
                ->selectRaw("MAX(CAST(REPLACE(offer_sheet_number, '{$prefix}', '') AS UNSIGNED)) as max_num")
                ->value('max_num');

            \DB::table('number_counters')->insert([
                'entity' => 'offer_sheet',
                'company_code' => $companyCode,
                'last_number' => $maxNum + 1,
            ]);

            return $prefix . str_pad($maxNum + 1, 5, '0', STR_PAD_LEFT);
        }

        $next = $counter->last_number + 1;

        \DB::table('number_counters')
            ->where('entity', 'offer_sheet')
            ->where('company_code', $companyCode)
            ->update(['last_number' => $next]);

        return $prefix . str_pad($next, 5, '0', STR_PAD_LEFT);
    }

}
