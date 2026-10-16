<?php

namespace App\Traits;

trait ProductDetailsDefaults
{
    /**
     * Default product_details template — every key guaranteed to exist
     */
    public static function defaultProductDetails(): array
    {
        return [
            // Identity
            'sno'               => null,
            'barcode'           => null,
            'sap_code'          => null,
            'description'       => null,
            'hsn_hts_code'      => null,

            // Dimensions (product)
            'length'            => null,
            'width'             => null,
            'height'            => null,
            'weight'            => null,

            // Appearance
            'material'          => null,
            'other_material'    => null,
            'color'             => null,
            'finish'            => null,

            // Category
            'category'          => null,
            'sub_category'      => null,

            // Inner carton
            'qty_inner_pack'        => 0,
            'inner_carton_length'   => 0,
            'inner_carton_width'    => 0,
            'inner_carton_height'   => 0,
            'inner_carton_weight'   => 0,
            'inner_length'          => 0,
            'inner_width'           => 0,
            'inner_height'          => 0,
            'inner_weight_kg'       => 0,

            // Master carton
            'qty_master_pack'       => 0,
            'master_carton_length'  => 0,
            'master_carton_width'   => 0,
            'master_carton_height'  => 0,
            'master_carton_weight'  => 0,
            'master_length'         => 0,
            'master_width'          => 0,
            'master_height'         => 0,
            'master_weight_kg'      => 0,
            'no_of_master_carton'   => 0,
            'total_master_cartons'  => 0,

            // Pricing
            'vendor_fob'        => 0,
            'target_fob'        => 0,
            'final_qty'         => 0,
            'final_fob'         => 0,
            'duty_percent'      => 0,
            'duty_amount'       => 0,
            'freight_factor'    => 0,
            'freight_amount'    => 0,
            'landed_cost'       => 0,
            'wsp_factor'        => 0,
            'wsp'               => 0,
            'vendor_wsp'        => 0,
            'qty_offered'       => 0,

            // Other
            'comments'          => null,
        ];
    }

    /**
     * Merge incoming data with defaults — fills missing keys
     */
    public static function mergeWithDefaults(array $data): array
    {
        return array_merge(static::defaultProductDetails(), array_filter($data, fn($v) => $v !== null && $v !== ''));
    }

    /**
     * Get product_details with defaults guaranteed (accessor helper)
     */
    public function getProductDetailsWithDefaults(): array
    {
        return array_merge(static::defaultProductDetails(), $this->product_details ?? []);
    }

    /**
     * Safe getter — never throws undefined key
     */
    public function detail(string $key, $default = null)
    {
        $d = $this->product_details ?? [];
        return $d[$key] ?? $default;
    }
}
