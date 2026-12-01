<?php

namespace App\Services;

use App\Models\{Shipment, Consignment, Asn, Grn, GrnItem, Inventory, InventoryMovement, WarehouseCharge, Warehouse, Product, LiveSheet, ActivityLog, User, InventoryLog};
use App\Notifications\{ShipmentNotification, AsnNotification, GrnNotification, WarehouseNotification};
use Illuminate\Support\Facades\{DB, Notification};

class LogisticsService
{
    /**
     * Consolidate consignments into a shipment
     */
    public function createShipment(array $consignmentIds, string $shipmentType, string $companyCode, array $data = []): Shipment
    {
        return DB::transaction(function () use ($consignmentIds, $shipmentType, $companyCode, $data) {
            $consignments = Consignment::whereIn('id', $consignmentIds)->with('liveSheet')->get();
            $totalCbm = $consignments->sum('total_cbm');
            $totalItems = $consignments->sum('total_items');
            $totalValue = $consignments->sum('total_value');
            $country = $consignments->first()->destination_country;
            //'planning','shipment','consolidated','locked','asn_generated','in_transit','arrived','grn_pending','grn_completed','cancelled'

            $capacity = $shipmentType === 'FCL' ? 65 : ($shipmentType === 'LCL' ? 30 : 10);
            $status = $shipmentType === 'FCL' ? 'consolidated' : 'shipment';
            $shipment = Shipment::create([
                'shipment_code' => Shipment::generateCode($companyCode, $shipmentType),
                'company_code' => $companyCode,
                'destination_country' => $country,
                'shipment_type' => $shipmentType,
                'status' => $status,
                'total_cbm' => $totalCbm,
                'capacity_cbm' => $capacity,
                'total_items' => $totalItems,
                'total_value' => $totalValue,
                'container_number' => $data['container_number'] ?? null,
                'container_size' => $data['container_size'] ?? null,
                'port_of_loading' => $data['port_of_loading'] ?? null,
                'port_of_discharge' => $data['port_of_discharge'] ?? null,
                'destination_warehouse_id' => $data['warehouse_id'] ?? null,
                'created_by' => auth()->id(),
                // 'shipment_date' => $data['custom_date'] ?? now()->toDateString(),
                'created_at'    => $data['custom_date'] ? \Carbon\Carbon::parse($data['custom_date']) : now(),
            ]);

            // Attach consignments and update their status
            foreach ($consignments as $consignment) {
                $shipment->consignments()->attach($consignment->id, [
                    'cbm' => $consignment->total_cbm,
                    'items' => $consignment->total_items,
                ]);
                // Mark as in shipment — no longer available for container planning
                $consignment->update(['status' => 'in_shipment']);
            }

            // Capacity warning
            if ($shipment->isOverCapacity()) {
                $logistics = User::internal()->byDepartment('logistics')->active()->get();
                Notification::send($logistics, new ShipmentNotification($shipment, 'capacity_warning'));
            }

            ActivityLog::log('created', 'shipment', $shipment, null, null, 'Shipment consolidated');
            return $shipment;
        });
    }
    /**
     * Update sailing date and other logistics information
     */
    public function saveLogistics(Shipment $shipment, array $data, User $user): Shipment
    {
        return DB::transaction(function () use ($shipment, $data, $user) {

            if ($data['sailing_date']) {

                $clean = function ($val) {
                    if ($val === null || $val === '') {
                        return null;
                    }
                    return floatval(preg_replace('/[^0-9.\-]/', '', $val));
                };

                $shipment->update([
                    'sailing_date' => $data['sailing_date'],
                    'eta_date' => $data['eta_date'] ?? null,
                    'delivery_date' => $data['delivery_date'] ?? null,
                    'shipping_line' => $data['shipping_line'] ?? null,
                    'vessel_name' => $data['vessel_name'] ?? null,
                    'voyage_number' => $data['voyage_number'] ?? null,
                    'bill_of_lading' => $data['bill_of_lading'] ?? null,
                    'shipping_bill_number' => $data['shipping_bill_number'] ?? null,
                    'shipping_bill_date' => $data['shipping_bill_date'] ?? null,
                    'booking_no' => $data['booking_no'] ?? null,
                    'forwarder_name' => $data['forwarder_name'] ?? null,

                    'pickup_date' => $data['pickup_date'] ?? null,
                    'arrival_date' => $data['arrival_date'] ?? null,
                    'carrier_name' => $data['carrier_name'] ?? null,
                    'tracking_number' => $data['tracking_number'] ?? null,

                    'origin_charges'        => $clean($data['origin_charges'] ?? null),
                    'ocean_freight'         => $clean($data['ocean_freight'] ?? null),
                    'destination_charges'   => $clean($data['destination_charges'] ?? null),
                    'drayage_cost'          => $clean($data['drayage_cost'] ?? null),
                    'duty_amount'           => $clean($data['duty_amount'] ?? null),


                ]);
            }
            //'planning','shipment','consolidated','locked','asn_generated','in_transit','arrived','grn_pending','grn_completed','cancelled'
            // Auto-generate ASN
            // $asn = $this->generateAsn($shipment);

            ActivityLog::log('logistics', 'shipment', $shipment, null, null, 'Shipment logistics info updated.');

            // Notify vendors
            foreach ($shipment->consignments as $consignment) {
                $consignment->vendor->user->notify(new ShipmentNotification($shipment, 'sailing_date_updated'));
            }

            return $shipment;
        });
    }
    /**
     * Update sailing date and lock shipment
     */
    public function lockShipment(Shipment $shipment, array $data, User $user): Shipment
    {
        return DB::transaction(function () use ($shipment, $data, $user) {
            // $shipment->update([
            //     'sailing_date' => $data['sailing_date'],
            //     'eta_date' => $data['eta_date'] ?? null,
            //     'shipping_line' => $data['shipping_line'] ?? null,
            //     'vessel_name' => $data['vessel_name'] ?? null,
            //     'voyage_number' => $data['voyage_number'] ?? null,
            //     'bill_of_lading' => $data['bill_of_lading'] ?? null,
            //     'status' => 'locked',
            //     'locked_by' => $user->id,
            //     'locked_at' => now(),
            // ]);

            // Auto-generate ASN
            $asn = $this->generateAsn($shipment, $data['custom_date'] ?? null);
            $shipment->update(['status' => 'asn_generated', 'locked_by' => $user->id, 'locked_at' => now(),]);
            ActivityLog::log('locked', 'shipment', $shipment, null, null, 'Shipment locked and ASN generated');

            // Notify HOD for pricing
            $hod = User::internal()->byDepartment('hod')->active()->get();
            Notification::send($hod, new AsnNotification($asn, 'pricing_required'));

            // Notify vendors
            foreach ($shipment->consignments as $consignment) {
                $consignment->vendor->user->notify(new ShipmentNotification($shipment, 'sailing_date_updated'));
            }

            return $shipment;
        });
    }

    /**
     * Auto-generate ASN from locked shipment
     */
    public function generateAsn(Shipment $shipment, ?string $customDate = null): Asn
    {
        $items = [];
        foreach ($shipment->consignments as $consignment) {
            $vendorName = $consignment->vendor->company_name ?? '';
            if ($consignment->liveSheet) {
                foreach ($consignment->liveSheet->items as $item) {
                    $d = $item->product_details ?? [];
                    $items[] = [
                        'product_id'     => $item->product_id,
                        'sku'            => $item->product->sku,
                        'name'           => $item->product->name,
                        'vendor_name'    => $vendorName,
                        'vendor_id'      => $consignment->vendor_id,
                        'pack_type'      => $d['qty_master_pack'] ? 'Master Pack' : 'Unit',
                        'expected_qty'   => $item->quantity,
                        'received_qty'   => 0,
                        'extra'          => 0,
                        'difference'     => 0,
                        'quantity'       => $item->quantity,
                        'cbm'            => $item->total_cbm,
                        'consignment_id' => $consignment->id,
                    ];
                }
            }
        }

        $existingAsn = Asn::where('shipment_id', $shipment->id)->first();
        if ($existingAsn) {
            return $existingAsn;
            //  return back()->with('error', "ASN already exists for this shipment: {$existingAsn->asn_number}. Cannot generate a duplicate.");
        }

        return Asn::create([
            'asn_number'   => Asn::generateNumber($shipment->shipment_code),
            'shipment_id'  => $shipment->id,
            'company_code' => $shipment->company_code,
            'status'       => 'generated',
            'items'        => $items,
            'total_cbm'    => $shipment->total_cbm,
            'total_items'  => $shipment->total_items,
            'generated_by' => auth()->id(),
            'generated_at'    => $customDate ? \Carbon\Carbon::parse($customDate) : now(),

        ]);
    }

    /**
     * Upload GRN
     */
    public function uploadGrn(Shipment $shipment, array $data, array $items): Grn
    {
        return DB::transaction(function () use ($shipment, $data, $items) {

            $custom_date = $data['custom_date'] ? \Carbon\Carbon::parse($data['custom_date']) : now();

            $grn = Grn::create([
                'grn_number' => Grn::generateNumber($shipment->shipment_code),
                'shipment_id' => $shipment->id,
                'warehouse_id' => $data['warehouse_id'],
                'company_code' => $shipment->company_code,
                'receipt_date' => $data['receipt_date'],
                'status' => 'uploaded',
                'total_items_expected' => collect($items)->sum('expected_quantity'),
                'total_items_received' => collect($items)->sum('received_quantity'),
                'damaged_items' => collect($items)->sum('damaged_quantity'),
                'missing_items' => collect($items)->sum('missing_quantity'),
                'excess_items' => collect($items)->sum('excess_quantity'),
                'grn_file' => $data['grn_file'] ?? null,
                'remarks' => $data['remarks'] ?? null,
                'uploaded_by' => auth()->id(),
                'created_at'    => $custom_date,
                'live_sheet_id' => $this->getLiveSheetFromItems($items, $shipment),
            ]);

            foreach ($items as $item) {
                GrnItem::create([
                    'grn_id' => $grn->id,
                    'product_id' => $item['product_id'],
                    'consignment_id' => $item['consignment_id'] ?? null,
                    'expected_quantity' => $item['expected_quantity'],
                    'received_quantity' => $item['received_quantity'],
                    'damaged_quantity' => $item['damaged_quantity'] ?? 0,
                    'missing_quantity' => $item['missing_quantity'] ?? 0,
                    'excess_quantity' => $item['excess_quantity'] ?? 0,
                    'remarks' => $item['remarks'] ?? null,
                ]);

                // Add to inventory
                $this->addToInventory($item['product_id'], $data['warehouse_id'], $shipment->company_code, $item['received_quantity'], $grn, $item['consignment_id'] ?? null, $custom_date);
            }

            $shipment->update(['status' => 'grn_completed']);

            ActivityLog::log('uploaded', 'grn', $grn, null, null, 'GRN uploaded');

            // Notify vendor, cataloguing, finance
            foreach ($shipment->consignments as $consignment) {
                $consignment->vendor->user->notify(new GrnNotification($grn, 'received'));
            }

            $cataloguing = User::internal()->byDepartment('cataloguing')->active()->get();
            Notification::send($cataloguing, new GrnNotification($grn, 'inventory_available'));

            return $grn;
        });
    }

    /**
     * Add received goods to inventory
     */
    protected function addToInventory(int $productId, int $warehouseId, string $companyCode, int $quantity, Grn $grn, ?int $consignmentId, string $custom_date): void
    {
        $inventory = Inventory::firstOrCreate(
            ['product_id' => $productId, 'warehouse_id' => $warehouseId, 'company_code' => $companyCode],
            ['quantity' => 0, 'reserved_quantity' => 0, 'available_quantity' => 0, 'received_date' => $custom_date]
        );

        $inventory->increment('quantity', $quantity);
        $inventory->increment('available_quantity', $quantity);
        $inventory->update(['grn_id' => $grn->id, 'consignment_id' => $consignmentId]);


        InventoryLog::record($inventory, InventoryLog::ACTION_GRN_RECEIVED, $quantity, [
            'reference_type' => 'grn',
            'reference_id'   => $grn->id,
            'reference_code' => $grn->grn_number,
        ]);

        // Update product stock
        Product::where('id', $productId)->increment('stock_quantity', $quantity);

        // Record movement
        InventoryMovement::create([
            'product_id' => $productId,
            'movement_type' => 'inward',
            'to_warehouse_id' => $warehouseId,
            'quantity' => $quantity,
            'reference_type' => 'grn',
            'reference_id' => $grn->id,
            'performed_by' => auth()->id(),
        ]);
    }

    /**
     * Transfer inventory between warehouses/sub-locations
     */
    public function transferInventory(
        int $productId,
        int $fromWarehouseId,
        int $toWarehouseId,
        int $quantity,
        ?int $fromSubId = null,
        ?int $toSubId = null,
        float $transportationCost = 0,
        float $pickPackCost = 0,
        ?string $referenceNo = null,
        ?string $batchId = null
    ): void {
        DB::transaction(function () use ($productId, $fromWarehouseId, $toWarehouseId, $quantity, $fromSubId, $toSubId, $transportationCost, $pickPackCost, $referenceNo, $batchId) {

            // Decrease from source
            $source = Inventory::where('product_id', $productId)
                ->where('warehouse_id', $fromWarehouseId)
                ->first();


            if (!$source) {
                \Log::error("Inventory transfer failed: No inventory found for product_id {$productId} in warehouse_id {$fromWarehouseId}");
                return  back()->with('error', 'No inventory found for this product in the source warehouse.');
            }

            if ($source->available_quantity < $quantity) {
                //throw new \Exception("Insufficient stock. Available: {$source->available_quantity}, Requested: {$quantity}");
                \Log::error("Insufficient stock. Available: {$source->available_quantity}, Requested: {$quantity}");
                return  back()->with('error', "Insufficient stock. Available: {$source->available_quantity}, Requested: {$quantity}");
            }

            $source->decrement('quantity', $quantity);
            $source->decrement('available_quantity', $quantity);

            InventoryLog::record($source, InventoryLog::ACTION_TRANSFER_OUT, -$quantity, [
                'reference_type' => 'transfer',
                'reference_code' => "To warehouse #{$toWarehouseId}" . ($referenceNo ? " (Ref: {$referenceNo})" : ''),
                'metadata' => ['to_warehouse_id' => $toWarehouseId, 'transportation_cost' => $transportationCost, 'pick_pack_cost' => $pickPackCost],
            ]);

            // Increase at destination
            $dest = Inventory::firstOrCreate(
                ['product_id' => $productId, 'warehouse_id' => $toWarehouseId, 'company_code' => $source->company_code],
                ['quantity' => 0, 'reserved_quantity' => 0, 'available_quantity' => 0]
            );
            $dest->increment('quantity', $quantity);
            $dest->increment('available_quantity', $quantity);

            InventoryLog::record($dest, InventoryLog::ACTION_TRANSFER_IN, $quantity, [
                'reference_type' => 'transfer',
                'reference_code' => "From warehouse #{$fromWarehouseId}" . ($referenceNo ? " (Ref: {$referenceNo})" : ''),
            ]);

            if ($toSubId) {
                $dest->update(['warehouse_sub_location_id' => $toSubId]);
            }

            InventoryMovement::create([
                'product_id'          => $productId,
                'movement_type'       => 'transfer',
                'from_warehouse_id'   => $fromWarehouseId,
                'to_warehouse_id'     => $toWarehouseId,
                'from_sub_location_id' => $fromSubId ?: null,
                'to_sub_location_id'  => $toSubId ?: null,
                'company_code'        => $source->company_code,
                'quantity'            => $quantity,
                'transportation_cost' => $transportationCost,
                'pick_pack_cost'      => $pickPackCost,
                'reference_type'      => 'transfer',
                'reference_no'        => $referenceNo,
                'batch_id'            => $batchId,
                'performed_by'        => auth()->id(),
            ]);

            ActivityLog::log('transferred', 'inventory', $source, null, [
                'from' => $fromWarehouseId,
                'to' => $toWarehouseId,
                'qty' => $quantity,
                'transport_cost' => $transportationCost,
                'pick_pack_cost' => $pickPackCost,
                'reference_no' => $referenceNo,
            ], "Transferred {$quantity} units" . ($referenceNo ? " (Ref: {$referenceNo})" : ''));
        });
    }
    public function transferInventoryBAK(int $productId, int $fromWarehouseId, int $toWarehouseId, int $quantity, ?int $fromSubId = null, ?int $toSubId = null, ?float $transportationCost = null): void
    {
        DB::transaction(function () use ($productId, $fromWarehouseId, $toWarehouseId, $quantity, $fromSubId, $toSubId, $transportationCost) {
            // Decrease from source
            //  $source = Inventory::where('product_id', $productId)->where('warehouse_id', $fromWarehouseId)->firstOrFail();

            $source = Inventory::where('product_id', $productId)
                ->where('warehouse_id', $fromWarehouseId)
                ->first();

            if (!$source) {
                \Log::error("Inventory transfer failed: No inventory found for product_id {$productId} in warehouse_id {$fromWarehouseId}");
                return  back()->with('error', 'No inventory found for this product in the source warehouse.');
            }

            if ($source->available_quantity < $quantity) {
                \Log::error("Inventory transfer failed: Insufficient stock", [
                    'product_id' => $productId,
                    'from_warehouse_id' => $fromWarehouseId,
                    'available' => $source->available_quantity,
                    'requested' => $quantity
                ]);
                return back()->with('error', "Insufficient stock. Available: {$source->available_quantity}, Requested: {$quantity}");
                // throw new \Exception("Insufficient stock. Available: {$source->available_quantity}, Requested: {$quantity}");
            }
            $source->decrement('quantity', $quantity);
            $source->decrement('available_quantity', $quantity);

            InventoryLog::record($source, InventoryLog::ACTION_TRANSFER_OUT, -$quantity, [
                'reference_type' => 'transfer',
                'reference_code' => "To warehouse #{$toWarehouseId}",
                'metadata'       => ['to_warehouse_id' => $toWarehouseId, 'transportation_cost' => $transportationCost],
            ]);

            // Increase at destination
            $dest = Inventory::firstOrCreate(
                ['product_id' => $productId, 'warehouse_id' => $toWarehouseId, 'company_code' => $source->company_code],
                ['quantity' => 0, 'reserved_quantity' => 0, 'available_quantity' => 0]
            );
            $dest->increment('quantity', $quantity);
            $dest->increment('available_quantity', $quantity);

            InventoryLog::record($dest, InventoryLog::ACTION_TRANSFER_IN, $quantity, [
                'reference_type' => 'transfer',
                'reference_code' => "From warehouse #{$fromWarehouseId}",
            ]);

            if ($toSubId) {
                $dest->update(['warehouse_sub_location_id' => $toSubId]);
            }

            InventoryMovement::create([
                'product_id' => $productId,
                'movement_type' => 'transfer',
                'from_warehouse_id' => $fromWarehouseId,
                'to_warehouse_id' => $toWarehouseId,
                'from_sub_location_id' => $fromSubId ?: null,
                'to_sub_location_id' => $toSubId ?: null,
                'quantity' => $quantity,
                'transportation_cost' => $transportationCost,
                'reference_type' => 'transfer',
                'performed_by' => auth()->id(),
            ]);

            ActivityLog::log('transferred', 'inventory', $source, null, [
                'from' => $fromWarehouseId,
                'to' => $toWarehouseId,
                'qty' => $quantity,
                'cost' => $transportationCost,
            ], "Transferred {$quantity} units");
        });
    }

    /**
     * Calculate monthly warehouse charges for a vendor
     */
    public function calculateWarehouseCharges(int $vendorId, int $month, int $year, int $warehouseId): array
    {
        $warehouse = Warehouse::findOrFail($warehouseId);
        $inventory = Inventory::where('warehouse_id', $warehouseId)
            ->whereHas('product', fn($q) => $q->where('vendor_id', $vendorId))
            ->get();

        $totalCbm = $inventory->sum(fn($inv) => $inv->product->cbm * $inv->quantity);

        $charges = [];

        // Inward charges
        $charges[] = WarehouseCharge::create([
            'warehouse_id' => $warehouseId,
            'vendor_id' => $vendorId,
            'company_code' => $warehouse->company_code,
            'charge_month' => $month,
            'charge_year' => $year,
            'charge_type' => 'inward',
            'calculated_amount' => $totalCbm * $warehouse->inward_rate_per_cbm,
            'status' => 'calculated',
        ]);

        // Storage charges
        $charges[] = WarehouseCharge::create([
            'warehouse_id' => $warehouseId,
            'vendor_id' => $vendorId,
            'company_code' => $warehouse->company_code,
            'charge_month' => $month,
            'charge_year' => $year,
            'charge_type' => 'storage',
            'calculated_amount' => $totalCbm * $warehouse->storage_rate_per_cbm_month,
            'status' => 'calculated',
        ]);

        return $charges;
    }

    /**
     * Add to LogisticsController or a Service class
     *
     * Updates consignment total_value = SUM(final_qty × final_fob) from live sheet items
     */
    public function updateConsignmentValue(string $consignmentNumber): float
    {
        $consignment = \App\Models\Consignment::where('consignment_number', $consignmentNumber)->firstOrFail();

        $liveSheet = $consignment->liveSheet;
        if (!$liveSheet) {
            throw new \Exception("No live sheet linked to consignment {$consignmentNumber}");
        }

        $totalValue = $liveSheet->items->sum(function ($item) {
            $d = $item->product_details ?? [];
            $finalQty = floatval($d['final_qty'] ?? $item->quantity ?? 0);
            $finalFob = floatval($d['final_fob'] ?? $d['vendor_fob'] ?? $item->unit_price ?? 0);
            return round($finalQty * $finalFob, 2);
        });

        $totalValue = round($totalValue, 2);

        $consignment->update(['total_value' => $totalValue]);

        // \App\Models\ActivityLog::log('updated', 'consignment', $consignment, null, [
        //     'total_value' => $totalValue,
        //     'items_count' => $liveSheet->items->count(),
        // ], "Consignment {$consignmentNumber} total value updated to {$totalValue}");

        return $totalValue;
    }

    private function getLiveSheetFromItems(array $items, Shipment $shipment): ?int
    {
        // Priority 1: From item's consignment_id
        $consignmentId = collect($items)->pluck('consignment_id')->filter()->first();
        if ($consignmentId) {
            $liveSheetId = \App\Models\Consignment::where('id', $consignmentId)->value('live_sheet_id');
            if ($liveSheetId) {
                return $liveSheetId;
            }
        }

        // Priority 2: From shipment's consignments
        $liveSheetId = \DB::table('shipment_consignments')
            ->join('consignments', 'shipment_consignments.consignment_id', '=', 'consignments.id')
            ->where('shipment_consignments.shipment_id', $shipment->id)
            ->whereNotNull('consignments.live_sheet_id')
            ->value('consignments.live_sheet_id');

        return $liveSheetId ?: null;
    }
}
