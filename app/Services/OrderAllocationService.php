<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemAllocation;
use App\Models\GrnItem;
use App\Models\Grn;
use App\Models\LiveSheet;
use App\Models\LiveSheetItem;
use App\Models\WspRevision;
use App\Models\CommissionRevision;
use App\Models\Inventory;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OrderAllocationService
{
    private $wspRevisions = null;
    private $commissionRevisions = null;

    // Track running available qty within a batch upload
    private static $batchDeductions = [];

    /**
     * ═══════════════════════════════════════════════════════════
     * 1. STOCK VALIDATION — Check ALL items before creating order
     *    Returns ['valid' => bool, 'errors' => [], 'stock_map' => []]
     * ═══════════════════════════════════════════════════════════
     */
    public function validateStock(array $items, string $companyCode, int $warehouseId): array
    {
        $errors = [];
        $stockMap = []; // product_id => available qty from GRN

        foreach ($items as $item) {
            $productId = $item['product_id'] ?? ($item['product'] instanceof \App\Models\Product ? $item['product']->id : null);
            $sku = $item['sku'] ?? '—';
            $qtyNeeded = intval($item['quantity'] ?? $item['qty'] ?? 0);

            if (!$productId || $qtyNeeded <= 0) {
                continue;
            }

            // Get total available from GRN (received - damaged - sold)
            $grnAvailable = GrnItem::where('product_id', $productId)
                ->whereHas('grn', fn ($q) => $q->where('company_code', $companyCode))
                ->selectRaw('COALESCE(SUM(received_quantity - COALESCE(damaged_quantity, 0) - COALESCE(sold_qty, 0)), 0) as available')
                ->value('available');

            $grnAvailable = intval($grnAvailable);

            // Account for qty already claimed by earlier orders in same batch
            $batchKey = "{$companyCode}_{$productId}";
            $batchClaimed = self::$batchDeductions[$batchKey] ?? 0;
            $effectiveAvailable = $grnAvailable - $batchClaimed;

            if ($effectiveAvailable < $qtyNeeded) {
                $errors[] = "SKU '{$sku}': need {$qtyNeeded}, GRN available {$effectiveAvailable}" .
                    ($batchClaimed > 0 ? " ({$batchClaimed} claimed by earlier orders in this batch)" : '');
            }

            $stockMap[$productId] = [
                'sku'                => $sku,
                'grn_available'      => $grnAvailable,
                'batch_claimed'      => $batchClaimed,
                'effective_available' => $effectiveAvailable,
                'qty_needed'         => $qtyNeeded,
                'sufficient'         => $effectiveAvailable >= $qtyNeeded,
            ];
        }

        return [
            'valid'     => empty($errors),
            'errors'    => $errors,
            'stock_map' => $stockMap,
        ];
    }

    /**
     * Reserve qty in batch tracker (call after successful validation, before createOrder)
     */
    public function reserveBatchQty(array $items, string $companyCode): void
    {
        foreach ($items as $item) {
            $productId = $item['product_id'] ?? ($item['product'] instanceof \App\Models\Product ? $item['product']->id : null);
            $qty = intval($item['quantity'] ?? $item['qty'] ?? 0);
            if (!$productId || $qty <= 0) {
                continue;
            }

            $batchKey = "{$companyCode}_{$productId}";
            self::$batchDeductions[$batchKey] = (self::$batchDeductions[$batchKey] ?? 0) + $qty;
        }
    }

    /**
     * Reset batch tracker (call at start of each upload)
     */
    public static function resetBatchTracker(): void
    {
        self::$batchDeductions = [];
    }

    /**
     * ═══════════════════════════════════════════════════════════
     * 2. ALLOCATE ORDER — Run FIFO after order is created
     * ═══════════════════════════════════════════════════════════
     */
    public function allocateOrder(Order $order): array
    {
        $order->load(['items.product' => fn ($q) => $q->withoutGlobalScopes()]);

        $results = ['allocated' => 0, 'pending' => 0, 'errors' => []];

        // Resolve vendor_id: from order_item first, fallback to product.vendor_id
        foreach ($order->items as $item) {
            if (!$item->vendor_id && $item->product) {
                $item->vendor_id = $item->product->vendor_id;
                // Also update the DB so future queries don't need this fallback
                if ($item->vendor_id) {
                    \App\Models\OrderItem::where('id', $item->id)->update(['vendor_id' => $item->vendor_id]);
                }
            }
        }

        // Collect vendor IDs
        $vendorIds = $order->items->pluck('vendor_id')->filter()->unique();

        if ($vendorIds->isEmpty()) {
            Log::channel('daily')->warning("[ALLOCATION] Order {$order->order_number}: No vendor IDs found on any items");
        }

        foreach ($vendorIds as $vendorId) {
            $this->preloadRevisions($vendorId, $order->company_code);

            foreach ($order->items->where('vendor_id', $vendorId) as $item) {
                try {
                    $count = $this->allocateItem($order, $item);
                    $results['allocated'] += $count;
                } catch (\Exception $e) {
                    $results['errors'][] = "SKU {$item->sku}: {$e->getMessage()}";
                }
            }
        }

        // Items still without vendor after fallback
        foreach ($order->items->filter(fn ($i) => !$i->vendor_id) as $item) {
            $this->allocatePending($order, $item, 'No vendor assigned');
            $results['pending']++;
        }

        Log::channel('daily')->info("[ALLOCATION] Order {$order->order_number}: {$results['allocated']} allocated, {$results['pending']} pending");

        return $results;
    }

    /**
     * ═══════════════════════════════════════════════════════════
     * CORE — Allocate single item from GRN (FIFO by receipt_date)
     *
     * Order has 5 qty, GRN #1 has 3 available, GRN #2 has 10:
     *   → Take 3 from GRN #1 (exhausted)
     *   → Take 2 from GRN #2 (8 remaining)
     *   → 2 allocation rows stored
     * ═══════════════════════════════════════════════════════════
     */
    private function allocateItem(Order $order, OrderItem $item): int
    {
        $product = $item->product;
        if (!$product) {
            return 0;
        }

        $pid = $product->id;
        $shippedQty = intval($item->shipped_qty > 0 ? $item->shipped_qty : $item->quantity);
        if ($shippedQty <= 0) {
            return 0;
        }

        $orderDate = $order->order_date?->format('Y-m-d') ?? now()->toDateString();
        $qtyToAllocate = $shippedQty;
        $allocationCount = 0;

        // ── Find GRN items with available qty — oldest first (FIFO) ──
        $grnItems = GrnItem::where('product_id', $pid)
            ->whereRaw('(COALESCE(received_quantity, 0) - COALESCE(damaged_quantity, 0) - COALESCE(sold_qty, 0)) > 0')
            ->whereHas('grn', fn ($q) => $q->where('company_code', $order->company_code))
            ->with(['grn:id,receipt_date,company_code,live_sheet_id,shipment_id'])
            ->get()
            ->sortBy(fn ($gi) => $gi->grn?->receipt_date ?? '9999-12-31');

        foreach ($grnItems as $grnItem) {
            if ($qtyToAllocate <= 0) {
                break;
            }

            $available = intval($grnItem->received_quantity ?? 0)
                       - intval($grnItem->damaged_quantity ?? 0)
                       - intval($grnItem->sold_qty ?? 0);

            if ($available <= 0) {
                continue;
            }

            $allocate = min($qtyToAllocate, $available);

            // Get live_sheet_id from GRN
            $liveSheetId = $grnItem->grn?->live_sheet_id
                ?? $this->findLiveSheetFromShipment($grnItem->grn)
                ?? $this->findLiveSheetForProduct($pid, $order->company_code);

            // Resolve WSP for this order date from wsp_revisions
            $baseWsp = $this->getBaseWspFromLiveSheet($liveSheetId, $pid);
            $resolvedWsp = $this->getWspForDate($liveSheetId, $pid, $orderDate, $baseWsp);

            // Resolve Commission for this order date from commission_revisions
            $baseComm = $this->getLiveSheetCommission($liveSheetId);
            $resolvedComm = $this->getCommissionForDate($orderDate, $baseComm);

            // Find WSP revision ID for audit
            $wspRevisionId = $this->findWspRevisionId($liveSheetId, $pid, $orderDate);

            // Calculate amounts
            $saleAmount = round($resolvedWsp * $allocate, 2);
            $commAmount = round(($resolvedComm / 100) * $saleAmount, 2);
            $netPayout = round($saleAmount - $commAmount, 2);

            // Determine allocation status
            $status = ($resolvedWsp > 0) ? 'allocated' : 'pending';

            // ── Store allocation ──
            OrderItemAllocation::create([
                'order_item_id'     => $item->id,
                'order_id'          => $order->id,
                'product_id'        => $pid,
                'vendor_id'         => $item->vendor_id,
                'company_code'      => $order->company_code,
                'grn_id'            => $grnItem->grn_id,
                'grn_item_id'       => $grnItem->id,
                'live_sheet_id'     => $liveSheetId,
                'wsp_revision_id'   => $wspRevisionId,
                'sku'               => $item->sku ?? $product->sku ?? '',
                'qty'               => $allocate,
                'vendor_wsp'        => $resolvedWsp,
                'commission_pct'    => $resolvedComm,
                'sale_amount'       => $saleAmount,
                'commission_amount' => $commAmount,
                'net_payout'        => $netPayout,
                'order_date'        => $orderDate,
                'allocation_status' => $status,
                'allocation_source' => 'fifo',
                'metadata'          => [
                    'grn_receipt_date'     => $grnItem->grn?->receipt_date?->format('Y-m-d'),
                    'grn_available_before' => $available,
                    'grn_available_after'  => $available - $allocate,
                    'base_wsp'             => $baseWsp,
                    'resolved_wsp'         => $resolvedWsp,
                    'base_commission'      => $baseComm,
                    'resolved_commission'  => $resolvedComm,
                ],
                'allocated_at' => now(),
            ]);

            // ── Update GRN item sold_qty ──
            $grnItem->increment('sold_qty', $allocate);

            $qtyToAllocate -= $allocate;
            $allocationCount++;
        }

        // ── Remaining qty — no GRN available ──
        if ($qtyToAllocate > 0) {
            $this->allocatePending($order, $item, 'No GRN with available qty', $qtyToAllocate);
            $allocationCount++;
        }

        return $allocationCount;
    }

    /**
     * Create pending allocation (WSP or stock not available)
     */
    private function allocatePending(Order $order, OrderItem $item, string $reason, ?int $qty = null): void
    {
        $product = $item->product;
        $qty = $qty ?? intval($item->shipped_qty > 0 ? $item->shipped_qty : $item->quantity);
        if ($qty <= 0) {
            return;
        }

        $fallbackWsp = floatval($product->vendor_wsp ?? $product->fob_price ?? $item->unit_price ?? 0);
        $saleAmount = round($fallbackWsp * $qty, 2);

        OrderItemAllocation::create([
            'order_item_id'     => $item->id,
            'order_id'          => $order->id,
            'product_id'        => $item->product_id,
            'vendor_id'         => $item->vendor_id,
            'company_code'      => $order->company_code,
            'sku'               => $item->sku ?? $product->sku ?? '',
            'qty'               => $qty,
            'vendor_wsp'        => $fallbackWsp,
            'commission_pct'    => 0,
            'sale_amount'       => $saleAmount,
            'commission_amount' => 0,
            'net_payout'        => $saleAmount,
            'order_date'        => $order->order_date?->format('Y-m-d'),
            'allocation_status' => 'pending',
            'allocation_source' => 'fallback',
            'metadata'          => ['reason' => $reason],
            'allocated_at'      => now(),
        ]);
    }

    /**
     * ═══════════════════════════════════════════════════════════
     * 3. PAYOUT — Calculate from allocations (no FIFO rebuild)
     * ═══════════════════════════════════════════════════════════
     */
    public function getPayoutFromAllocations(int $vendorId, string $companyCode, int $month, int $year): array
    {
        $startDate = Carbon::create($year, $month, 1)->startOfDay()->toDateString();
        $endDate = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();

        // ── Check and resolve pending allocations first ──
        $pendingResolved = $this->resolvePendingAllocations($vendorId, $companyCode, $startDate, $endDate);

        // ── Get all allocated entries ──
        $allocations = OrderItemAllocation::where('vendor_id', $vendorId)
            ->where('company_code', $companyCode)
            ->whereBetween('order_date', [$startDate, $endDate])
            ->where('allocation_status', 'allocated')
            ->whereHas('order', fn ($q) => $q->withoutGlobalScopes()->whereIn('status', ['shipped', 'delivered']))
            ->with([
                'order' => fn ($q) => $q->withoutGlobalScopes()->with('salesChannel'),
                'product' => fn ($q) => $q->withoutGlobalScopes(),
            ])
            ->get();

        // ── Count still pending ──
        $stillPending = OrderItemAllocation::where('vendor_id', $vendorId)
            ->where('company_code', $companyCode)
            ->whereBetween('order_date', [$startDate, $endDate])
            ->where('allocation_status', 'pending')
            ->whereHas('order', fn ($q) => $q->withoutGlobalScopes()->whereIn('status', ['shipped', 'delivered']))
            ->count();

        // ── Build line items grouped by order ──
        $lineItems = [];
        foreach ($allocations->groupBy('order_id') as $orderId => $orderAllocs) {
            $order = $orderAllocs->first()->order;
            $skuDetails = $orderAllocs->map(fn ($a) => "{$a->qty}u × {$a->vendor_wsp} @ {$a->commission_pct}%")->implode(' + ');

            $lineItems[] = [
                'order_id'      => $orderId,
                'order_number'  => $order->order_number ?? '—',
                'order_date'    => $order->order_date?->format('Y-m-d'),
                'channel'       => $order->salesChannel->name ?? '—',
                'sku'           => $orderAllocs->pluck('sku')->unique()->implode(', '),
                'qty'           => $orderAllocs->sum('qty'),
                'vendor_wsp'    => $orderAllocs->sum('qty') > 0 ? round($orderAllocs->sum('sale_amount') / $orderAllocs->sum('qty'), 2) : 0,
                'sale_amount'   => round($orderAllocs->sum('sale_amount'), 2),
                'commission'    => round($orderAllocs->sum('commission_amount'), 2),
                'net_payout'    => round($orderAllocs->sum('net_payout'), 2),
                'fifo_detail'   => $skuDetails,
            ];
        }

        // ── Return deductions ──
        $returns = $this->getReturnDeductions($vendorId, $companyCode, $month, $year);

        return [
            'line_items'       => $lineItems,
            'summary' => [
                'total_sales'      => round($allocations->sum('sale_amount'), 2),
                'total_commission' => round($allocations->sum('commission_amount'), 2),
                'total_payout'     => round($allocations->sum('net_payout'), 2),
                'total_returns'    => $returns['total'],
                'pending_count'    => $stillPending,
                'pending_resolved' => $pendingResolved,
            ],
            'returns_raw' => $returns['items'],
        ];
    }

    /**
     * ═══════════════════════════════════════════════════════════
     * 4. RESOLVE PENDING — Try to fill pending allocations
     *    Called at payout generation time
     * ═══════════════════════════════════════════════════════════
     */
    public function resolvePendingAllocations(int $vendorId, string $companyCode, string $startDate, string $endDate): int
    {
        $pendingAllocations = OrderItemAllocation::where('vendor_id', $vendorId)
            ->where('company_code', $companyCode)
            ->whereBetween('order_date', [$startDate, $endDate])
            ->where('allocation_status', 'pending')
            ->with(['order' => fn ($q) => $q->withoutGlobalScopes()])
            ->get();

        $resolved = 0;

        $this->preloadRevisions($vendorId, $companyCode);

        foreach ($pendingAllocations as $alloc) {
            $orderDate = $alloc->order_date?->format('Y-m-d') ?? now()->toDateString();

            // Try to find live sheet
            $liveSheetId = $alloc->live_sheet_id ?? $this->findLiveSheetForProduct($alloc->product_id, $companyCode);

            if (!$liveSheetId) {
                continue;
            }

            // Try to resolve WSP
            $baseWsp = $this->getBaseWspFromLiveSheet($liveSheetId, $alloc->product_id);
            $resolvedWsp = $this->getWspForDate($liveSheetId, $alloc->product_id, $orderDate, $baseWsp);

            if ($resolvedWsp <= 0) {
                continue;
            }

            // Resolve commission
            $baseComm = $this->getLiveSheetCommission($liveSheetId);
            $resolvedComm = $this->getCommissionForDate($orderDate, $baseComm);

            // Calculate
            $saleAmount = round($resolvedWsp * $alloc->qty, 2);
            $commAmount = round(($resolvedComm / 100) * $saleAmount, 2);
            $netPayout = round($saleAmount - $commAmount, 2);

            $wspRevisionId = $this->findWspRevisionId($liveSheetId, $alloc->product_id, $orderDate);

            $alloc->update([
                'live_sheet_id'     => $liveSheetId,
                'wsp_revision_id'   => $wspRevisionId,
                'vendor_wsp'        => $resolvedWsp,
                'commission_pct'    => $resolvedComm,
                'sale_amount'       => $saleAmount,
                'commission_amount' => $commAmount,
                'net_payout'        => $netPayout,
                'allocation_status' => 'allocated',
                'metadata'          => array_merge($alloc->metadata ?? [], [
                    'resolved_at'  => now()->toDateTimeString(),
                    'was_pending'  => true,
                ]),
            ]);

            $resolved++;
        }

        if ($resolved > 0) {
            Log::channel('daily')->info("[RESOLVE] Vendor {$vendorId}: {$resolved} pending allocations resolved");
        }

        return $resolved;
    }

    /**
     * ═══════════════════════════════════════════════════════════
     * 5. RETURN — Read WSP from original allocation + restore GRN
     * ═══════════════════════════════════════════════════════════
     */
    public function processReturn(Order $order, int $productId, int $returnQty, string $condition = 'good'): array
    {
        $allocations = OrderItemAllocation::where('order_id', $order->id)
            ->where('product_id', $productId)
            ->where('allocation_status', 'allocated')
            ->orderBy('id')
            ->get();

        $returnAmount = 0;
        $qtyToReturn = $returnQty;
        $details = [];

        foreach ($allocations as $alloc) {
            if ($qtyToReturn <= 0) {
                break;
            }

            $allocQty = min($qtyToReturn, $alloc->qty);
            $allocSale = round($alloc->vendor_wsp * $allocQty, 2);
            $allocComm = round(($alloc->commission_pct / 100) * $allocSale, 2);
            $allocNet = round($allocSale - $allocComm, 2);

            $returnAmount += $allocNet;
            $details[] = [
                'grn_id'         => $alloc->grn_id,
                'qty'            => $allocQty,
                'vendor_wsp'     => $alloc->vendor_wsp,
                'commission_pct' => $alloc->commission_pct,
                'net_deduction'  => $allocNet,
            ];

            // Restore GRN sold_qty
            if ($condition === 'good' && $alloc->grn_item_id) {
                GrnItem::where('id', $alloc->grn_item_id)->decrement('sold_qty', $allocQty);
            } elseif ($condition === 'good' && $alloc->grn_id) {
                GrnItem::where('grn_id', $alloc->grn_id)
                    ->where('product_id', $productId)
                    ->first()
                    ?->decrement('sold_qty', $allocQty);
            }

            $qtyToReturn -= $allocQty;
        }

        // Remaining — use last allocation's WSP
        if ($qtyToReturn > 0 && $allocations->isNotEmpty()) {
            $last = $allocations->last();
            $extraSale = round($last->vendor_wsp * $qtyToReturn, 2);
            $extraComm = round(($last->commission_pct / 100) * $extraSale, 2);
            $returnAmount += round($extraSale - $extraComm, 2);
            $details[] = [
                'qty'        => $qtyToReturn,
                'vendor_wsp' => $last->vendor_wsp,
                'note'       => 'Extended from last allocation',
            ];
        }

        return [
            'return_amount' => round($returnAmount, 2),
            'details'       => $details,
        ];
    }

    /**
     * Get return deductions for payout period
     */
    public function getReturnDeductions(int $vendorId, string $companyCode, int $month, int $year): array
    {
        $startDate = Carbon::create($year, $month, 1)->toDateString();
        $endDate = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();

        $orderReturns = \App\Models\OrderReturn::where('vendor_id', $vendorId)
            ->where('company_code', $companyCode)
            ->whereIn('status', ['initiated', 'approved', 'received', 'completed'])
            ->whereBetween('return_date', [$startDate, $endDate])
            ->with([
                'order' => fn ($q) => $q->withoutGlobalScopes()->with('salesChannel'),
                'items.product' => fn ($q) => $q->withoutGlobalScopes(),
            ])
            ->get();

        $totalReturns = 0;
        $returnsRaw = [];

        foreach ($orderReturns as $ret) {
            $order = $ret->order;
            if (!$order) {
                continue;
            }

            foreach ($ret->items as $retItem) {
                $product = $retItem->product;
                if (!$product) {
                    continue;
                }

                $returnQty = intval($retItem->return_qty);
                if ($returnQty <= 0) {
                    continue;
                }

                // Read from original allocations
                $originalAllocs = OrderItemAllocation::where('order_id', $order->id)
                    ->where('product_id', $retItem->product_id)
                    ->where('allocation_status', 'allocated')
                    ->orderBy('id')
                    ->get();

                $returnAmount = 0;
                $qtyLeft = $returnQty;
                $details = [];

                if ($originalAllocs->isNotEmpty()) {
                    foreach ($originalAllocs as $alloc) {
                        if ($qtyLeft <= 0) {
                            break;
                        }
                        $qty = min($qtyLeft, $alloc->qty);
                        $sale = round($alloc->vendor_wsp * $qty, 2);
                        $comm = round(($alloc->commission_pct / 100) * $sale, 2);
                        $returnAmount += round($sale - $comm, 2);
                        $details[] = "{$qty}u × {$alloc->vendor_wsp} @ {$alloc->commission_pct}%";
                        $qtyLeft -= $qty;
                    }
                    if ($qtyLeft > 0) {
                        $last = $originalAllocs->last();
                        $sale = round($last->vendor_wsp * $qtyLeft, 2);
                        $comm = round(($last->commission_pct / 100) * $sale, 2);
                        $returnAmount += round($sale - $comm, 2);
                        $details[] = "{$qtyLeft}u × {$last->vendor_wsp} @ {$last->commission_pct}% (ext)";
                    }
                } else {
                    $returnAmount = round(floatval($retItem->unit_price) * $returnQty, 2);
                    $details[] = "{$returnQty}u × {$retItem->unit_price} @ 0% (no alloc)";
                }

                $totalReturns += $returnAmount;

                $returnsRaw[] = [
                    'return_number' => $ret->return_number,
                    'order'         => $order->order_number,
                    'return_date'   => $ret->return_date?->format('Y-m-d'),
                    'sku'           => $retItem->sku ?? $product->sku ?? '—',
                    'product'       => $product->name ?? '—',
                    'qty'           => $returnQty,
                    'condition'     => $retItem->condition_status ?? '—',
                    'amount'        => round($returnAmount, 2),
                    'reason'        => $ret->reason ?? '—',
                    'fifo_detail'   => implode(' + ', $details),
                ];
            }
        }

        return ['total' => round($totalReturns, 2), 'items' => $returnsRaw];
    }

    /**
     * ═══════════════════════════════════════════════════════════
     * 6. DELETE ORDER — Remove allocations + restore GRN sold_qty
     * ═══════════════════════════════════════════════════════════
     */
    public function deallocateOrder(Order $order): int
    {
        $allocations = OrderItemAllocation::where('order_id', $order->id)->get();

        foreach ($allocations as $alloc) {
            if ($alloc->allocation_source === 'fifo' && $alloc->grn_item_id) {
                $grnItem = GrnItem::find($alloc->grn_item_id);
                if ($grnItem && $grnItem->sold_qty >= $alloc->qty) {
                    $grnItem->decrement('sold_qty', $alloc->qty);
                }
            } elseif ($alloc->allocation_source === 'fifo' && $alloc->grn_id) {
                $grnItem = GrnItem::where('grn_id', $alloc->grn_id)
                    ->where('product_id', $alloc->product_id)
                    ->first();
                if ($grnItem && $grnItem->sold_qty >= $alloc->qty) {
                    $grnItem->decrement('sold_qty', $alloc->qty);
                }
            }
        }

        $count = $allocations->count();
        OrderItemAllocation::where('order_id', $order->id)->delete();

        Log::channel('daily')->info("[DEALLOCATION] Order {$order->order_number}: {$count} allocations removed, GRN sold_qty restored");

        return $count;
    }

    /**
     * ═══════════════════════════════════════════════════════════
     * 7. RE-ALLOCATE — Delete and re-run
     * ═══════════════════════════════════════════════════════════
     */
    public function reallocateOrder(Order $order): array
    {
        $this->deallocateOrder($order);
        return $this->allocateOrder($order);
    }

    /**
     * ═══════════════════════════════════════════════════════════
     * 8. BACKFILL — Process existing orders without allocations
     * ═══════════════════════════════════════════════════════════
     */
    public function backfillAllocations(string $companyCode, ?int $vendorId = null, ?string $fromDate = null): array
    {
        $query = Order::withoutGlobalScopes()
            ->where('company_code', $companyCode)
            ->whereIn('status', ['shipped', 'delivered', 'returned', 'partially_returned'])
            ->whereDoesntHave('itemAllocations')
            ->with(['items.product' => fn ($q) => $q->withoutGlobalScopes()]);

        if ($vendorId) {
            $query->whereHas('items', fn ($q) => $q->where('vendor_id', $vendorId));
        }
        if ($fromDate) {
            $query->where('order_date', '>=', $fromDate);
        }

        $orders = $query->orderBy('order_date')->get();
        $results = ['processed' => 0, 'allocated' => 0, 'errors' => []];

        foreach ($orders as $order) {
            try {
                $result = $this->allocateOrder($order);
                $results['processed']++;
                $results['allocated'] += $result['allocated'];
            } catch (\Exception $e) {
                $results['errors'][] = "Order {$order->order_number}: {$e->getMessage()}";
            }
        }

        Log::channel('daily')->info("[BACKFILL] {$companyCode}: {$results['processed']} orders, {$results['allocated']} allocations");

        return $results;
    }

    /**
     * ═══════════════════════════════════════════════════════════
     * 9. VENDOR RUNNING TOTAL — Live view before payout
     * ═══════════════════════════════════════════════════════════
     */
    public function getVendorRunningTotal(int $vendorId, string $companyCode, ?int $month = null, ?int $year = null): array
    {
        $month = $month ?? now()->month;
        $year = $year ?? now()->year;
        $startDate = Carbon::create($year, $month, 1)->toDateString();
        $endDate = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();

        $allocated = OrderItemAllocation::where('vendor_id', $vendorId)
            ->where('company_code', $companyCode)
            ->whereBetween('order_date', [$startDate, $endDate])
            ->where('allocation_status', 'allocated')
            ->whereHas('order', fn ($q) => $q->withoutGlobalScopes()->whereIn('status', ['shipped', 'delivered']))
            ->selectRaw('SUM(sale_amount) as sales, SUM(commission_amount) as commission, SUM(net_payout) as payout, SUM(qty) as qty, COUNT(DISTINCT order_id) as orders')
            ->first();

        $pendingCount = OrderItemAllocation::where('vendor_id', $vendorId)
            ->where('company_code', $companyCode)
            ->whereBetween('order_date', [$startDate, $endDate])
            ->where('allocation_status', 'pending')
            ->count();

        return [
            'month'          => $month,
            'year'           => $year,
            'total_orders'   => intval($allocated->orders ?? 0),
            'total_qty'      => intval($allocated->qty ?? 0),
            'total_sales'    => round(floatval($allocated->sales ?? 0), 2),
            'total_commission' => round(floatval($allocated->commission ?? 0), 2),
            'est_payout'     => round(floatval($allocated->payout ?? 0), 2),
            'pending_count'  => $pendingCount,
            'note'           => 'WH charges, chargebacks, and returns will be adjusted at payout generation.',
        ];
    }

    /**
     * ═══════════════════════════════════════════════════════════
     * PRIVATE — Helper methods
     * ═══════════════════════════════════════════════════════════
     */

    private function preloadRevisions(int $vendorId, string $companyCode): void
    {
        $lsIds = LiveSheet::withoutGlobalScopes()
            ->where('vendor_id', $vendorId)
            ->where('company_code', $companyCode)
            ->pluck('id');

        $this->wspRevisions = WspRevision::whereIn('live_sheet_id', $lsIds)
            ->orderByDesc('effective_from')
            ->get();

        $this->commissionRevisions = CommissionRevision::where('vendor_id', $vendorId)
            ->where('company_code', $companyCode)
            ->orderByDesc('effective_from')
            ->get();
    }

    private function getBaseWspFromLiveSheet(?int $liveSheetId, int $productId): float
    {
        if (!$liveSheetId) {
            return 0;
        }

        $lsItem = LiveSheetItem::where('live_sheet_id', $liveSheetId)
            ->where('product_id', $productId)
            ->first();

        if ($lsItem) {
            $d = $lsItem->product_details ?? [];
            return floatval($d['wsp'] ?? $d['vendor_wsp'] ?? $lsItem->unit_price ?? 0);
        }

        return 0;
    }

    private function findLiveSheetFromShipment(?Grn $grn): ?int
    {
        if (!$grn || !$grn->shipment_id) {
            return null;
        }

        // GRN → shipment → shipment_consignments → consignment → live_sheet_id
        $liveSheetId = DB::table('shipment_consignments')
            ->join('consignments', 'shipment_consignments.consignment_id', '=', 'consignments.id')
            ->where('shipment_consignments.shipment_id', $grn->shipment_id)
            ->whereNotNull('consignments.live_sheet_id')
            ->value('consignments.live_sheet_id');

        return $liveSheetId ?: null;
    }

    private function findLiveSheetForProduct(int $productId, string $companyCode): ?int
    {
        return LiveSheetItem::whereHas('liveSheet', fn ($q) => $q->withoutGlobalScopes()
                ->where('company_code', $companyCode)
                ->where('status', 'locked'))
            ->where('product_id', $productId)
            ->orderBy('id', 'desc')
            ->value('live_sheet_id');
    }

    private function getLiveSheetCommission(?int $liveSheetId): float
    {
        if (!$liveSheetId) {
            return 0;
        }
        return floatval(LiveSheet::withoutGlobalScopes()->where('id', $liveSheetId)->value('commission_percentage') ?? 0);
    }

    private function getWspForDate(?int $liveSheetId, int $productId, string $orderDate, float $fallbackWsp): float
    {
        if (!$this->wspRevisions || $this->wspRevisions->isEmpty()) {
            return $fallbackWsp;
        }

        $orderDateCarbon = Carbon::parse($orderDate);
        $match = null;

        // Priority 1: Product-specific on this live sheet
        if ($liveSheetId) {
            foreach ($this->wspRevisions as $r) {
                if ($r->live_sheet_id != $liveSheetId || $r->product_id != $productId) {
                    continue;
                }
                $from = Carbon::parse($r->effective_from);
                if ($from->gt($orderDateCarbon)) {
                    continue;
                }
                if ($r->effective_to && $orderDateCarbon->gt(Carbon::parse($r->effective_to))) {
                    continue;
                }
                if (!$match || Carbon::parse($r->effective_from)->gt(Carbon::parse($match->effective_from))) {
                    $match = $r;
                }
            }
            if ($match) {
                return floatval($match->vendor_wsp);
            }
        }

        // Priority 2: Product-specific on any live sheet
        foreach ($this->wspRevisions as $r) {
            if ($r->product_id != $productId) {
                continue;
            }
            $from = Carbon::parse($r->effective_from);
            if ($from->gt($orderDateCarbon)) {
                continue;
            }
            if ($r->effective_to && $orderDateCarbon->gt(Carbon::parse($r->effective_to))) {
                continue;
            }
            if (!$match || Carbon::parse($r->effective_from)->gt(Carbon::parse($match->effective_from))) {
                $match = $r;
            }
        }
        if ($match) {
            return floatval($match->vendor_wsp);
        }

        // Priority 3: Sheet-level (no product_id)
        if ($liveSheetId) {
            foreach ($this->wspRevisions as $r) {
                if ($r->live_sheet_id != $liveSheetId || $r->product_id !== null) {
                    continue;
                }
                $from = Carbon::parse($r->effective_from);
                if ($from->gt($orderDateCarbon)) {
                    continue;
                }
                if ($r->effective_to && $orderDateCarbon->gt(Carbon::parse($r->effective_to))) {
                    continue;
                }
                if (!$match || Carbon::parse($r->effective_from)->gt(Carbon::parse($match->effective_from))) {
                    $match = $r;
                }
            }
            if ($match) {
                return floatval($match->vendor_wsp);
            }
        }

        return $fallbackWsp;
    }

    private function findWspRevisionId(?int $liveSheetId, int $productId, string $orderDate): ?int
    {
        if (!$this->wspRevisions || !$liveSheetId) {
            return null;
        }
        $orderDateCarbon = Carbon::parse($orderDate);

        foreach ($this->wspRevisions as $r) {
            if ($r->live_sheet_id != $liveSheetId) {
                continue;
            }
            if ($r->product_id != $productId && $r->product_id !== null) {
                continue;
            }
            $from = Carbon::parse($r->effective_from);
            if ($from->gt($orderDateCarbon)) {
                continue;
            }
            if ($r->effective_to && $orderDateCarbon->gt(Carbon::parse($r->effective_to))) {
                continue;
            }
            return $r->id;
        }

        return null;
    }

    private function getCommissionForDate(string $orderDate, float $fallbackCommission): float
    {
        if (!$this->commissionRevisions || $this->commissionRevisions->isEmpty()) {
            return $fallbackCommission;
        }

        $orderDateCarbon = Carbon::parse($orderDate);
        $match = null;

        foreach ($this->commissionRevisions as $r) {
            $from = Carbon::parse($r->effective_from);
            if ($from->gt($orderDateCarbon)) {
                continue;
            }
            if ($r->effective_to && $orderDateCarbon->gt(Carbon::parse($r->effective_to))) {
                continue;
            }
            if (!$match || Carbon::parse($r->effective_from)->gt(Carbon::parse($match->effective_from))) {
                $match = $r;
            }
        }

        return $match ? floatval($match->commission_percentage) : $fallbackCommission;
    }
}
