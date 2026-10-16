<?php

namespace App\Http\Controllers\Sourcing;

use App\Http\Controllers\Controller;
use App\Models\{Vendor, OfferSheet, OfferSheetItem, Consignment, LiveSheet, LiveSheetItem, Product};
use App\Services\{DashboardService, VendorService, SourcingService};
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use App\Helpers\FileStorage;

class SourcingController extends Controller
{
    public function __construct(
        protected DashboardService $dashboardService,
        protected VendorService $vendorService,
        protected SourcingService $sourcingService
    ) {
    }

    public function dashboard()
    {
        $data = $this->dashboardService->getSourcingDashboard();
        return view('sourcing.dashboard', compact('data'));
    }

    // =====================================================================
    //  VENDOR ONBOARDING
    // =====================================================================

    public function createVendor()
    {
        return view('sourcing.vendors.create');
    }

    public function storeVendor(Request $request)
    {
        $request->validate([
            'company_name'   => 'required|string|max:255',
            'contact_person' => 'required|string|max:255',
            'email'          => 'required|email|unique:users,email',
            'company_code'   => 'required|in:2000,2100,2200,2400',
        ], [
            'email.unique' => 'This email is already registered in the system. Please use a different email address.',
        ]);
        $this->vendorService->createVendorRequest($request->all(), auth()->user());
        return redirect()->route('sourcing.dashboard')->with('success', 'Vendor request submitted to admin.');
    }

    public function vendors(Request $request)
    {
        $user = auth()->user();
        $activeCompany = session('active_company');
        $isShow = ($user->user_type == 'internal' && $user->department == 'hod') || $user->isAdmin();

        $companyFilter = $isShow && $request->filled('company_code')
               ? $request->company_code
               : $activeCompany;

        $query = Vendor::with('user')
              ->whereHas('user', function ($q) use ($companyFilter) {
                  $q->whereRaw(
                      'JSON_VALID(company_codes)
                 AND JSON_CONTAINS(
                     CAST(company_codes AS JSON),
                     ?
                 )',
                      ['"' . $companyFilter . '"']
                  );
              })
              ->when($request->status, function ($q, $status) {
                  $q->where('status', $status);
              })
              ->when($request->search, function ($q, $search) {
                  $q->where(function ($q2) use ($search) {
                      $q2->where('vendor_code', 'like', "%{$search}%");
                  });
              });
        $vendors = $query->latest()
                    ->paginate(30)
                    ->withQueryString();

        return view('sourcing.vendors.index', compact('vendors', 'companyFilter'));
    }

    public function showVendor(Vendor $vendor)
    {
        $vendor->load('user', 'documents', 'creator');
        return view('sourcing.vendors.show', compact('vendor'));
    }

    // =====================================================================
    //  STEP 1: OFFER SHEET REVIEW & PRODUCT SELECTION
    // =====================================================================

    public function offerSheets(Request $request)
    {
        $activeCompany = session('active_company');

        $sheets = OfferSheet::with('vendor', 'items')
            ->when($request->status, fn ($q, $v) => $q->where('status', $v))
            ->where('company_code', $activeCompany)
            ->latest()->paginate(20);
        return view('sourcing.offer-sheets.index', compact('sheets'));
    }

    /**
     * Review offer sheet — checkbox selection of products
     */
    public function reviewOfferSheet(OfferSheet $offerSheet)
    {
        $offerSheet->load('items.product', 'items.category', 'vendor');
        return view('sourcing.offer-sheets.review', compact('offerSheet'));
    }

    /**
     * Submit product selection — marks selected items
     * After selection, shows "Create Live Sheet" button
     */
    public function selectProducts(Request $request, OfferSheet $offerSheet)
    {
        $request->validate(['selected_items' => 'required|array|min:1']);
        $this->sourcingService->selectProducts($offerSheet, $request->selected_items, auth()->user());
        return redirect()->route('sourcing.offer-sheets')
            ->with('success', 'Products selected. You can now create a Live Sheet for this offer sheet.');
    }

    // =====================================================================
    //  STEP 2: CREATE LIVE SHEET (from selected offer sheet products)
    // =====================================================================

    /**
     * Create live sheet from selected offer sheet items
     * This is the step between selection and consignment
     */
    public function createLiveSheet(OfferSheet $offerSheet)
    {
        if ($offerSheet->status !== 'selection_done') {
            return back()->with('error', 'Products must be selected first before creating a live sheet.');
        }

        // Check if live sheet already exists for this offer sheet
        $existing = LiveSheet::where('offer_sheet_id', $offerSheet->id)->first();
        if ($existing) {
            return redirect()->route('sourcing.live-sheets.show', $existing)
                ->with('info', 'Live sheet already exists for this offer sheet.');
        }

        // Create live sheet with selected products
        $liveSheet = LiveSheet::create([
            'offer_sheet_id'    => $offerSheet->id,
            'vendor_id'         => $offerSheet->vendor_id,
            'company_code'      => $offerSheet->company_code,
            'live_sheet_number' => LiveSheet::generateNumber($offerSheet->offer_sheet_number),
            'status'            => 'draft',
            'total_cbm'         => 0,
        ]);

        // Pre-populate with selected items from offer sheet
        foreach ($offerSheet->selectedItems as $item) {
            // Ensure product exists
            $product = $item->product_id ? Product::find($item->product_id) : null;
            if (!$product) {
                $product = Product::create([
                    'sku'          => Product::generateSku($offerSheet->company_code, $item->category_id ?? 0),
                    'name'         => $item->product_name,
                    'category_id'  => $item->category_id,
                    'vendor_id'    => $offerSheet->vendor_id,
                    'company_code' => $offerSheet->company_code,
                    'vendor_price' => $item->vendor_price,
                    'currency'     => $item->currency,
                    'thumbnail'    => $item->thumbnail,
                    'status'       => 'selected',
                ]);
                $item->update(['product_id' => $product->id]);
            }

            $d = $item->product_details ?? [];

            $mergedDetails = LiveSheetItem::mergeWithDefaults(array_merge($d, [
                'vendor_fob'  => $item->vendor_price ?? 0,
                'barcode'     => $product->barcode ?? ($d['barcode'] ?? null),
                'sap_code'    => $product->sap_code ?? ($d['sap_code'] ?? null),
                'description' => $product->description ?? ($d['description'] ?? null),
                'length'      => $product->length ?? ($d['length'] ?? null),
                'width'       => $product->width ?? ($d['width'] ?? null),
                'height'      => $product->height ?? ($d['height'] ?? null),
                'weight'      => $product->weight ?? ($d['weight'] ?? null),
                'material'    => $d['material'] ?? null,
                'color'       => $d['color'] ?? null,
                'category'     => $d['category'] ?? null,
                'sub_category' => $d['sub_category'] ?? null,
                'comments'     =>  $d['comments'] ?? null
            ]));

            LiveSheetItem::create([
                'live_sheet_id'   => $liveSheet->id,
                'product_id'      => $product->id,
                'quantity'        => 0,
                'unit_price'      => $item->vendor_price ?? 0,
                'total_price'     => $item->vendor_price ?? 0,
                'cbm_per_unit'    => 0,
                'total_cbm'       => 0,
                'weight_per_unit' => $d['weight_grams'] ?? 0,
                'total_weight'    => $d['weight_grams'] ?? 0,
                'product_details' => $mergedDetails,
            ]);
        }
        $offerSheet->update(['status' => 'live_sheet_created']);

        \App\Models\ActivityLog::log('created', 'live_sheet', $liveSheet, null, null, 'Live sheet created from offer sheet');

        // Notify vendor to fill live sheet details
        $offerSheet->vendor->user->notify(new \App\Notifications\LiveSheetNotification($liveSheet, 'fill_required'));

        return redirect()->route('sourcing.live-sheets.show', $liveSheet)
            ->with('success', 'Live sheet created with ' . $offerSheet->selected_products . ' products. Vendor notified to fill details.');
    }

    // =====================================================================
    //  STEP 3: LIVE SHEET REVIEW & APPROVAL
    // =====================================================================

    public function liveSheetsOLD(Request $request)
    {
        $activeCompany = session('active_company');
        $user = auth()->user();
        $isShow = ($user->user_type == 'internal' && $user->department == 'hod') || $user->isAdmin();

        $companyFilter = $isShow && $request->filled('company_code')
               ? $request->company_code
               : $activeCompany;

        $query = Vendor::with('user')
              ->whereHas('user', function ($q) use ($companyFilter) {
                  $q->whereRaw(
                      'JSON_VALID(company_codes)
                 AND JSON_CONTAINS(
                     CAST(company_codes AS JSON),
                     ?
                 )',
                      ['"' . $companyFilter . '"']
                  );
              })
              ->when($request->status, function ($q, $status) {
                  $q->where('status', $status);
              })
              ->when($request->search, function ($q, $search) {
                  $q->where(function ($q2) use ($search) {
                      $q2->where('vendor_code', 'like', "%{$search}%");
                  });
              });
        $vendors = $query->latest()->withQueryString();


        $liveSheets = LiveSheet::with('vendor', 'offerSheet', 'consignment', 'items.product')
            ->when($request->status, fn ($q, $v) => $q->where('status', $v))
            ->where('company_code', $activeCompany)
            ->latest()->paginate(20);
        return view('sourcing.live-sheets.index', compact('liveSheets', 'vendors'));
    }

    public function liveSheets(Request $request)
    {
        $activeCompany = session('active_company');
        $user = auth()->user();
        $isShow = ($user->user_type == 'internal' && $user->department == 'hod') || $user->isAdmin();

        $companyFilter = $isShow && $request->filled('company_code')
            ? $request->company_code
            : $activeCompany;

        $vendors = Vendor::with('user')
            ->whereHas('user', fn ($q) => $q->whereJsonContains('company_codes', $companyFilter))
            // ->when($request->search, fn ($q, $v) => $q->where(function ($q2) use ($v) {
            //     $q2->where('vendor_code', 'like', "%{$v}%")
            //        ->orWhere('company_name', 'like', "%{$v}%");
            // }))
            ->orderBy('company_name')
            ->get(['id', 'company_name']);

        $liveSheets = LiveSheet::with('vendor', 'offerSheet', 'consignment', 'items.product')
            ->where('company_code', $companyFilter)
            ->when($request->status, fn ($q, $v) => $q->where('status', $v))
            ->when($request->vendor_id, fn ($q, $v) => $q->where('vendor_id', $v))
            ->latest()
            ->paginate(20)
            ->withQueryString();

        return view('sourcing.live-sheets.index', compact('liveSheets', 'vendors', 'companyFilter'));
    }

    /**
     * View live sheet detail
     */
    public function showLiveSheet(LiveSheet $liveSheet)
    {
        $liveSheet->load('vendor', 'offerSheet', 'consignment', 'items.product');

        // Get thumbnails from offer_sheet_items by product_id
        $productIds = $liveSheet->items->pluck('product_id')->filter();
        $offerThumbnails = \App\Models\OfferSheetItem::whereIn('product_id', $productIds)
            ->whereNotNull('thumbnail')
            ->pluck('thumbnail', 'product_id');

        // $liveSheet->load('vendor', 'offerSheet', 'consignment', 'items.product');
        return view('sourcing.live-sheets.show', compact('liveSheet', 'offerThumbnails'));
    }

    /**
     * Approve live sheet — locks it
     * After approval, shows "Create Consignment" button
     */
    public function approveLiveSheet(LiveSheet $liveSheet)
    {
        try {
            // Step 1: Validate at least one item is selected
            $selectedCount = $liveSheet->items()->where('is_selected', 1)->count();
            if ($selectedCount === 0) {
                return back()->with('error', 'Cannot approve: No items are selected. Please select at least one item before approving.');
            }

            // Step 2: Validate WSP for all selected items
            $selectedItems = $liveSheet->items()->where('is_selected', 1)->get();
            $missingWsp = [];
            foreach ($selectedItems as $item) {
                $d = $item->product_details ?? [];
                file_put_contents('storage/logs/sourcing.approve.livesheet.log', "Debug: Item ID {$item->id}, Product ID {$item->product_id}, Details: " . json_encode($d) . "\n", FILE_APPEND);

                $finalFob = (float)($d['final_fob'] ?? $item->unit_price);
                $dutyPercent = (float)($d['duty_percent'] ?? 0);
                $freightFactor = (float)($d['freight_factor'] ?? 0);
                $wspFactor = (float)($d['wsp_factor'] ?? 0);

                $dutyAmt = $finalFob * ($dutyPercent / 100);
                $freightAmt = $freightFactor * $finalFob;
                $landedCost = $finalFob + $dutyAmt + $freightAmt;
                $wsp = $landedCost * $wspFactor;

                // WSP can be directly set or calculated from landed_cost × wsp_factor
                if ($wsp <= 0 || $wspFactor <= 0 || $landedCost <= 0) {
                    $sku = $item->product->sku ?? "Item #{$item->id}";
                    $missingWsp[] = $sku;
                }
            }

            if (!empty($missingWsp)) {
                $skuList = implode(', ', array_slice($missingWsp, 0, 10));
                $more = count($missingWsp) > 10 ? ' and ' . (count($missingWsp) - 10) . ' more' : '';
                return back()->with('error', "Cannot approve: WSP is missing or zero for " . count($missingWsp) . " item(s): {$skuList}{$more}. Please set WSP Factor and ensure Landed Cost is calculated for all selected items.");
            }


            // Step 3: Approve and lock the live sheet
            $this->sourcingService->approveLiveSheet($liveSheet, auth()->user());

            return redirect()->route('sourcing.live-sheets')
                ->with('success', 'Live sheet approved and locked. You can now create a Consignment.');
        } catch (\Exception $e) {
            return back()->with('error', 'Error approving live sheet: ' . $e->getMessage());
        }
    }
    /**
     * Sourcing team updates: Target FOB, Final Qty, Final FOB, Freight Factor, WSP Factor, Comments
     */
    public function updateSourcingFields(Request $request, LiveSheet $liveSheet)
    {
        if ($liveSheet->isLocked()) {
            return back()->with('error', 'This Live Sheet is locked. SAP codes and other fields can no longer be modified.');
        }

        $request->validate([
            'items'        => 'required|array',
            'change_reason' => 'nullable|string|max:500',
        ]);

        $service = new \App\Services\LiveSheetService();
        $result = $service->updateItems($liveSheet, $request->items, 'sourcing', $request->change_reason);

        if (!$result['success']) {
            return back()->with('error', $result['message']);
        }

        return back()->with('success', $result['message']);
    }
    public function updateSourcingFields27072026(Request $request, LiveSheet $liveSheet)
    {
        if ($liveSheet->isLocked()) {
            return back()->with('error', 'This Live Sheet is locked. SAP codes and other fields can no longer be modified.');
        }

        $request->validate([
            'items' => 'required|array',
            'change_reason' => 'nullable|string|max:500',
        ]);

        $activeCompany = session('active_company') ?? '2100';

        $updated = 0;
        $totalChanges = 0;
        $reason = $request->change_reason;

        foreach ($request->items as $row) {
            $item = LiveSheetItem::find($row['item_id']);
            if (!$item || $item->live_sheet_id !== $liveSheet->id) {
                continue;
            }

            $details = $item->product_details ?? [];
            $finalQty = $row['final_qty'] ?? $details['final_qty'] ?? $item->quantity;
            $finalFob = $row['final_fob'] ?? $details['final_fob'] ?? $item->unit_price;
            $freightFactor = $row['freight_factor'] ?? $details['freight_factor'] ?? null;
            $wspFactor = $row['wsp_factor'] ?? $details['wsp_factor'] ?? null;


            // Build new details for tracking comparison
            $newDetails = [
                'target_fob'     => $row['target_fob'] ?? $details['target_fob'] ?? null,
                'final_qty'      => $finalQty,
                'final_fob'      => $finalFob,
                'freight_factor' => $freightFactor,
                'wsp_factor'     => $wspFactor,
                'comments'       => $row['comments'] ?? $details['comments'] ?? null,
            ];

            // Track changes BEFORE updating
            try {
                $changes = \App\Models\LiveSheetItemChange::trackChanges($item, $newDetails, auth()->user(), 'sourcing', $reason);
                $totalChanges += $changes;
            } catch (\Exception $e) {
                \Log::warning('Change tracking failed: ' . $e->getMessage());
            }

            // Recalculate derived fields
            $masterL = $details['master_length'] ?? $details['master_carton_length'] ?? 0;
            $masterW = $details['master_width'] ?? $details['master_carton_width'] ?? 0;
            $masterH = $details['master_height'] ?? $details['master_carton_height'] ?? 0;

            if ($activeCompany === '2100') {
                //USA
                $masterCbm = ($masterL > 0 && $masterW > 0 && $masterH > 0)
                    ? ($masterL * $masterW * $masterH) / 61023
                    : 0;
            } else {
                //EU & UK
                $masterCbm = ($masterL > 0 && $masterW > 0 && $masterH > 0)
                    ? ($masterL * $masterW * $masterH) / 1000000
                    : 0;
            }


            // $masterCbm = ($masterL && $masterW && $masterH) ? ($masterL * $masterW * $masterH) / 61023 : 0;
            $qtyMaster = $details['qty_master_pack'] ?? 1;
            $totalCartons = $row['no_of_master_carton'] ?? ($qtyMaster > 0 ? ceil($finalQty / $qtyMaster) : 0);
            $cbmShipment = $totalCartons * $masterCbm;
            $details['target_fob'] = $row['target_fob'] ?? $details['target_fob'] ?? null;
            $details['final_qty'] = $finalQty;
            $details['final_fob'] = $finalFob;
            $details['freight_factor'] = $freightFactor;
            $details['wsp_factor'] = $wspFactor;
            $details['comments'] = $row['comments'] ?? $details['comments'] ?? null;
            $details['total_master_cartons'] = $totalCartons;
            $details['master_cbm'] = round($masterCbm, 6);
            $details['cbm_shipment'] = round($cbmShipment, 4);
            // echo ';totalCartons:'.$totalCartons;
            //      echo ';qtyMaster:'  . $qtyMaster ;
            //      echo ';finalQty:'.$finalQty ;
            //      echo ';masterCbm:'.$masterCbm;
            //      echo '<pre>';
            //      print_r($details);
            // exit;
            $item->update([
                'quantity'        => $finalQty,
                'unit_price'      => $finalFob ?: $item->unit_price,
                'total_price'     => ($finalFob ?: $item->unit_price) * $finalQty,
                'total_cbm'       => round($cbmShipment, 4),
                'product_details' => $details,
            ]);

            $updated++;
        }

        $liveSheet->update(['total_cbm' => $liveSheet->items()->sum('total_cbm')]);
        \App\Models\ActivityLog::log('updated', 'live_sheet', $liveSheet, null, ['fields_updated' => $updated], 'Sourcing fields updated');

        return back()->with('success', "{$updated} item(s) updated with sourcing data.");
    }
    /**
     * View change history/audit log for a live sheet
     */
    public function liveSheetHistory(LiveSheet $liveSheet)
    {

        $liveSheet->load('vendor', 'items.product');

        try {
            $changes = \App\Models\LiveSheetItemChange::where('live_sheet_id', $liveSheet->id)
                ->with('user', 'product')
                ->orderByDesc('created_at')
                ->paginate(50);
        } catch (\Exception $e) {
            $changes = new \Illuminate\Pagination\LengthAwarePaginator([], 0, 50);
        }

        // Group by revision for summary
        $revisions = $changes->getCollection()->groupBy('revision_number')->map(function ($group) {
            $fullRole = $group->first()->changed_by_role;
            $parts = explode(':', $fullRole, 2);
            return [
                'revision'   => $group->first()->revision_number,
                'user'       => $group->first()->user,
                'role'       => $parts[0] ?? $fullRole,
                'email'      => $parts[1] ?? null,
                'reason'     => $group->first()->change_reason,
                'date'       => $group->first()->created_at,
                'count'      => $group->count(),
                'fields'     => $group->pluck('field_name')->unique()->values(),
                'changes'    => $group,
            ];
        })->sortByDesc('revision');

        return view('sourcing.live-sheets.history', compact('liveSheet', 'changes', 'revisions'));
    }

    // =====================================================================
    //  STEP 4: CREATE CONSIGNMENT (from approved/locked live sheet)
    // =====================================================================

    /**
     * Create consignment from an approved live sheet
     */
    public function createConsignment(LiveSheet $liveSheet, Request $request)
    {

        if (!$liveSheet->is_locked) {
            return back()->with('error', 'Live sheet must be approved and locked before creating a consignment.');
        }

        if ($liveSheet->consignment) {
            return redirect()->route('sourcing.consignments')
                ->with('info', 'Consignment already exists for this live sheet.');
        }

        // Only include selected items
        $selectedItems = $liveSheet->items()->where('is_selected', 1)->get();

        if ($selectedItems->isEmpty()) {
            return back()->with('error', 'No items selected. Please select at least one item from the live sheet before creating a consignment.');
        }

        $country = match ($liveSheet->company_code) {
            '2100' => 'US',
            '2200' => 'EU',
            '2400' => 'GB',
            default => 'IN',
        };

        // $totalValue = $selectedItems->sum(fn ($i) => floatval($i->total_price));

        $totalValue = $selectedItems->sum(function ($item) {
            $d = $item->product_details ?? [];
            $finalQty = floatval($d['final_qty'] ?? $item->quantity ?? 0);
            $finalFob = floatval($d['final_fob'] ?? $d['vendor_fob'] ?? $item->unit_price ?? 0);
            return round($finalQty * $finalFob, 2);
        });

        $consignment = Consignment::create([
            'consignment_number' => Consignment::generateNumber($liveSheet->company_code, $country),
            'vendor_id'          => $liveSheet->vendor_id,
            'live_sheet_id'      => $liveSheet->id,
            'offer_sheet_id'     => $liveSheet->offer_sheet_id,
            'company_code'       => $liveSheet->company_code,
            'destination_country' => $country,
            'status'             => 'created',
            'total_items'        => $selectedItems->sum('quantity'),
            'total_cbm'          => $selectedItems->sum('total_cbm'),
            'total_value'        => $totalValue,
            'created_by'         => auth()->id(),
            'created_at' => $request->custom_date ? \Carbon\Carbon::parse($request->custom_date) : now(),

        ]);


        $liveSheet->update(['consignment_id' => $consignment->id]);

        // Only link SELECTED items to the consignment
        $liveSheet->items()->where('is_selected', 1)->update(['consignment_id' => $consignment->id]);

        if ($liveSheet->offerSheet) {
            $liveSheet->offerSheet->update(['status' => 'converted']);
        }

        \App\Models\ActivityLog::log('created', 'consignment', $consignment, null, ['selected_items' => $selectedItems->count()], 'Consignment created with ' . $selectedItems->count() . ' selected items');

        // Notify logistics
        $logistics = \App\Models\User::internal()->byDepartment('logistics')->active()->get();
        \Illuminate\Support\Facades\Notification::send($logistics, new \App\Notifications\ConsignmentNotification($consignment, 'ready_for_planning'));

        // Notify vendor
        $consignment->vendor->user->notify(new \App\Notifications\ConsignmentNotification($consignment, 'created'));

        $num = $consignment->consignment_number;
        return redirect()->route('sourcing.consignments')
            ->with('success', "Consignment {$num} created. Sent to Logistics for container planning.");
    }

    // =====================================================================
    //  CONSIGNMENTS
    // =====================================================================

    public function consignments(Request $request)
    {
        $activeCompany = session('active_company');
        $consignments = Consignment::with('vendor', 'liveSheet', 'inspectionReports')
            ->when($request->status, fn ($q, $v) => $q->where('status', $v))
            ->where('company_code', $activeCompany)
            ->when($request->company_code, fn ($q, $v) => $q->where('company_code', $v))
            ->latest()->paginate(20);
        return view('sourcing.consignments.index', compact('consignments'));
    }

    public function showConsignment(Consignment $consignment)
    {
        $consignment->load('vendor', 'liveSheet.items.product', 'inspectionReports.uploader');
        return view('sourcing.consignments.show', compact('consignment'));
    }

    // =====================================================================
    //  QUALITY INSPECTIONS
    // =====================================================================

    public function inspections(Request $request)
    {
        $activeCompany = session('active_company');

        $inspections = \App\Models\InspectionReport::with('consignment.vendor', 'uploader')
            ->when($request->type, fn ($q, $v) => $q->where('inspection_type', $v))
            ->when($request->consignment_id, fn ($q, $v) => $q->where('consignment_id', $v))
            ->when($request->result, fn ($q, $v) => $q->where('result', $v))
            ->when(!empty($activeCompany), function ($q) use ($activeCompany) {
                $q->whereHas('consignment', function ($cq) use ($activeCompany) {
                    $cq->where('company_code', $activeCompany);
                });
            })
            ->latest()->paginate(20);

        $consignments = Consignment::with('vendor')
            ->where('company_code', $activeCompany)
            ->whereIn('status', ['created', 'in_shipment', 'live_sheet_locked'])
            ->latest()->get();

        $stats = [
            'total'    => \App\Models\InspectionReport::count(),
            'inline'   => \App\Models\InspectionReport::where('inspection_type', 'inline')->count(),
            'midline'  => \App\Models\InspectionReport::where('inspection_type', 'midline')->count(),
            'final'    => \App\Models\InspectionReport::where('inspection_type', 'final')->count(),
            'passed'   => \App\Models\InspectionReport::where('result', 'passed')->count(),
            'failed'   => \App\Models\InspectionReport::where('result', 'failed')->count(),
        ];

        return view('sourcing.inspections.index', compact('inspections', 'consignments', 'stats'));
    }

    public function uploadInspection(Consignment $consignment)
    {
        $consignment->load('vendor', 'liveSheet.items.product', 'inspectionReports.uploader');
        return view('sourcing.inspections.upload', compact('consignment'));
    }

    public function storeInspection(Request $request, Consignment $consignment)
    {
        $validated = $request->validate([
            'inspection_type' => 'required|in:inline,midline,final',
            'report_file'     => 'required|file|mimes:pdf,jpg,jpeg,png,doc,docx,xlsx|max:20480',
            'commercial_invoice' => 'nullable|file|mimes:pdf,jpg,jpeg,png,doc,docx,xlsx|max:20480',
            'packing_list'       => 'nullable|file|mimes:pdf,jpg,jpeg,png,doc,docx,xlsx|max:20480',
            'result'          => 'required|in:passed,failed,conditional',
            'remarks'         => 'nullable|string|max:1000',
        ]);

        $folder = 'inspection-reports/' . $consignment->id;

        $data = [
            'consignment_id'     => $consignment->id,
            'product_id'         => $request->product_id,
            'inspection_type'    => $validated['inspection_type'],
            'report_file'        => $request->file('report_file')->store($folder, FileStorage::disk()),
            'report_name'        => $request->file('report_file')->getClientOriginalName(),
            'result'             => $validated['result'] ?? null,
            'remarks'            => $validated['remarks'] ?? null,
            'findings'          => $request->findings ? json_decode($request->findings, true) : null,
            'uploaded_by'        => auth()->id(),
        ];

        // Commercial Invoice
        if ($request->hasFile('commercial_invoice')) {
            $data['commercial_invoice_file'] = $request->file('commercial_invoice')->store($folder, FileStorage::disk());
            $data['commercial_invoice_name'] = $request->file('commercial_invoice')->getClientOriginalName();
        }

        // Packing List
        if ($request->hasFile('packing_list')) {
            $data['packing_list_file'] = $request->file('packing_list')->store($folder, FileStorage::disk());
            $data['packing_list_name'] = $request->file('packing_list')->getClientOriginalName();
        }

        \App\Models\InspectionReport::create($data);

        \App\Models\ActivityLog::log('uploaded', 'inspection', $consignment, null, [
            'type' => $request->inspection_type,
            'result' => $request->result
        ], ucfirst($request->inspection_type) . ' inspection uploaded');

        return redirect()->route('sourcing.inspections.upload', $consignment)
            ->with('success', 'Inspection report uploaded successfully.');
    }

    public function showInspection(\App\Models\InspectionReport $inspection)
    {
        $inspection->load('consignment.vendor', 'product', 'uploader');
        return view('sourcing.inspections.show', compact('inspection'));
    }

    public function deleteInspection(\App\Models\InspectionReport $inspection)
    {
        $consignment = $inspection->consignment;
        \FileStorage::storage()->delete($inspection->report_file);
        $inspection->delete();
        return redirect()->route('sourcing.inspections.upload', $consignment)->with('success', 'Inspection report deleted.');
    }

    // =====================================================================
    //  CHARGEBACK CONFIRMATION
    // =====================================================================

    public function pendingChargebacks()
    {
        $chargebacks = \App\Models\Chargeback::where('company_code', session('active_company'))
            ->pending()->with('order', 'vendor')->latest()->paginate(20);
        return view('sourcing.chargebacks.index', compact('chargebacks'));
    }

    public function confirmChargeback(Request $request, \App\Models\Chargeback $chargeback)
    {
        $request->validate(['approved' => 'required|boolean']);
        app(\App\Services\FinanceService::class)->confirmChargeback($chargeback, auth()->user(), $request->boolean('approved'), $request->remarks);
        $status = $request->boolean('approved') ? 'confirmed' : 'rejected';
        return back()->with('success', "Chargeback {$status}.");
    }

    /**
     * Download Barcodes Template / Current Data
     */
    public function downloadBarcodes(LiveSheet $liveSheet)
    {
        $liveSheet->load('items.product');

        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Barcodes');

        // Headers
        $sheet->setCellValue('A1', 'Vendor SKU');
        $sheet->setCellValue('B1', 'Barcode');
        $sheet->setCellValue('C1', 'Product Name');
        $sheet->setCellValue('D1', 'Weight (Kg)');
        $sheet->setCellValue('E1', 'HSN/HTS');

        $row = 2;
        foreach ($liveSheet->items as $item) {
            $d = $item->product_details ?? [];
            $sheet->setCellValue('A' . $row, $item->product->sku ?? '');
            $sheet->setCellValue('B' . $row, $d['barcode'] ?? '');
            $sheet->setCellValue('C' . $row, $item->product->name ?? '');
            $sheet->setCellValue('D' . $row, $d['weight_grams'] ?? '');
            $sheet->setCellValue('E' . $row, $d['hsn_hts_code'] ?? '');
            $row++;
        }

        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
        $filename = 'Barcodes_LiveSheet_' . $liveSheet->live_sheet_number . '_' . date('Ymd') . '.xlsx';

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment;filename="' . $filename . '"');
        $writer->save('php://output');
        exit;
    }

    /**
     * Upload and Update Barcodes
     */
    public function uploadBarcodes(Request $request, LiveSheet $liveSheet)
    {
        $request->validate([
            'barcode_file' => 'required|file|mimes:csv,xlsx,xls|max:5120',
        ]);


        $file = $request->file('barcode_file');
        $filePath = $file->getPathname();
        $extension = strtolower($file->getClientOriginalExtension());


        // Get current user name (safe filename format)
        $userName = strtolower(str_replace(
            [' ', '/', '\\', ':', '*', '?', '"', '<', '>', '|'],
            '_',
            auth()->user()->name ?? 'unknown_user'
        ));

        // Store file in public/barcodes directory
        //  $storedPath = $file->storeAs('barcodes', $filename, 'public');

        $path = $file->store('barcodes/' . $userName, FileStorage::disk());

        try {
            if ($extension === 'csv') {
                $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReader('Csv');
            } else {
                $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReader('Xlsx');
            }

            $spreadsheet = $reader->load($filePath);
            $sheet = $spreadsheet->getActiveSheet();
            $data = $sheet->toArray();

            $updated = 0;
            $errors = [];

            foreach ($data as $idx => $row) {

                if ($idx === 0) {
                    continue;
                } // Skip header

                $sku     = trim($row[0] ?? '');   // Column A - SKU
                $barcode = trim($row[1] ?? '');   // Column B - Barcode

                if (empty($sku)) {
                    $errors[] = "Row " . ($idx) . ": SKU is empty in this live sheet.";
                    continue;
                }
                if (empty($barcode)) {
                    $errors[] = "Row " . ($idx) . ": BARCODE is empty in this live sheet.";
                }

                // Find matching live sheet item by SKU
                $item = $liveSheet->items()->whereHas('product', fn ($q) => $q->where('sku', $sku))->first();

                if (!$item) {
                    $errors[] = "Row " . ($idx) . ": SKU '{$sku}' not found in this live sheet.";
                    continue;
                }
                // ── Barcode validation ──
                if (!empty($barcode)) {
                    // Check uniqueness against other products (exclude current product)
                    $dupBarcode = \App\Models\Product::withoutGlobalScopes()->where(['barcode' => $barcode, 'company_code' => $liveSheet->company_code])
                        ->where('id', '!=', $item->product_id)
                        ->first();
                    if ($dupBarcode) {
                        $errors[] = "Row " . ($idx) . ": Barcode '{$barcode}' already assigned to SKU '{$dupBarcode->sku}'.";
                        continue;
                    }
                }

                if ($item) {
                    $details = $item->product_details ?? [];
                    $details['barcode'] = $barcode;

                    $item->update(['product_details' => $details]);

                    if ($item->product) {
                        $item->product->update(['barcode' => $barcode]);
                    }
                    $updated++;
                }
            }
            $msg = "{$updated} item(s) updated from uploaded file.";
            if (count($errors) > 0) {
                $msg .=  'Error:' . implode(",", $errors);
            }
            return back()->with((count($errors) > 0) ? 'error' : 'success', $msg);
        } catch (\Exception $e) {
            return back()->with('error', 'Error processing file: ' . $e->getMessage());
        }
    }

    // ═══════════════════════════════════════════════════════════
    // 1. DOWNLOAD OFFER SHEET (Sourcing)
    // ═══════════════════════════════════════════════════════════

    public function downloadOfferSheet(\App\Models\OfferSheet $offerSheet)
    {
        $items = $offerSheet->items()->with(['product' => fn ($q) => $q->withoutGlobalScopes()])->get();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Offer Sheet');

        $activeCompany = session('active_company') ?? '2100';
        $isUS = ($activeCompany === '2100');
        $currency = trim(config('app.active_currency_symbol')); // $, ₹, €
        $lwhUnit = $isUS ? 'Inches' : 'CM';
        $weightUnit = $isUS ? 'LBS' : 'KG';

        // Header
        $headers = [
            'S.No',
            'SKU',
            'Product Name',
            'Image',
            "Length ({$lwhUnit})",
            "Width ({$lwhUnit})",
            "Height ({$lwhUnit})",
            "Weight ({$weightUnit})",
            'Material',
            'Color',
            'Finish',
            'Category',
            'Sub Category',
            "Vendor FOB({$currency})",
            'Selected',
            'Comments'
        ];

        foreach ($headers as $col => $h) {
            $sheet->setCellValue([$col + 1, 1], $h);
        }

        // Style header
        $headerStyle = [
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'name' => 'Arial', 'size' => 10],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E3A5F']],
            'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER],
        ];
        $sheet->getStyle([1, 1, count($headers), 1])->applyFromArray($headerStyle);

        // Data rows
        $row = 2;
        foreach ($items as $idx => $item) {
            $d = $item->product_details ?? [];
            $product = $item->product;

            $sheet->setCellValue([1, $row], $idx + 1);
            $sheet->setCellValue([2, $row], $product->sku ?? $item->product_sku ?? '');
            $sheet->setCellValue([3, $row], $product->name ?? $item->product_name ?? '');
            // Column 4 (Image) — insert image if available
            if ($item->thumbnail || $product->thumbnail) {
                $imgPath = $item->thumbnail ?: $product->thumbnail;
                try {
                    if (\App\Helpers\FileStorage::disk() === 's3') {
                        $tempPath = tempnam(sys_get_temp_dir(), 'img_');
                        file_put_contents($tempPath, \App\Helpers\FileStorage::get($imgPath));
                        $localPath = $tempPath;
                    } else {
                        $localPath = storage_path('app/public/' . $imgPath);
                    }

                    if (file_exists($localPath)) {
                        $drawing = new Drawing();
                        $drawing->setPath($localPath);
                        $drawing->setCoordinates(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(4) . $row);
                        $drawing->setWidth(50);
                        $drawing->setHeight(50);
                        $drawing->setOffsetX(5);
                        $drawing->setOffsetY(5);
                        $drawing->setWorksheet($sheet);
                    }
                } catch (\Exception $e) {
                    $sheet->setCellValue([4, $row], 'Image N/A');
                }
            }

            $sheet->setCellValue([5, $row], $d['length'] ?? $product->length ?? '');
            $sheet->setCellValue([6, $row], $d['width'] ?? $product->width ?? '');
            $sheet->setCellValue([7, $row], $d['height'] ?? $product->height ?? '');
            $sheet->setCellValue([8, $row], $d['weight'] ?? $product->weight ?? '');
            $sheet->setCellValue([9, $row], $d['material'] ?? $product->material ?? '');
            $sheet->setCellValue([10, $row], $d['color'] ?? '');
            $sheet->setCellValue([11, $row], $d['finish'] ?? '');
            $sheet->setCellValue([12, $row], $d['category'] ?? '');
            $sheet->setCellValue([13, $row], $d['sub_category'] ?? '');
            $sheet->setCellValue([14, $row], $item->vendor_price ?? $product->vendor_price ?? '');
            $sheet->setCellValue([15, $row], $item->is_selected ? 'Yes' : 'No');
            $sheet->setCellValue([16, $row], $d['comments'] ?? '');

            $sheet->getRowDimension($row)->setRowHeight($item->thumbnail ? 45 : 20);
            $row++;
        }

        // Auto-size columns (except image column)
        foreach (range(1, count($headers)) as $col) {
            if ($col === 4) {
                $sheet->getColumnDimensionByColumn($col)->setWidth(10);
            } else {
                $sheet->getColumnDimensionByColumn($col)->setAutoSize(true);
            }
        }

        $filename = "{$offerSheet->offer_sheet_number}.xlsx";
        $path = storage_path("app/temp/{$filename}");
        @mkdir(dirname($path), 0775, true);

        $writer = new Xlsx($spreadsheet);
        $writer->save($path);

        return response()->download($path, $filename)->deleteFileAfterSend(true);
    }


    // ═══════════════════════════════════════════════════════════
    // 2. DOWNLOAD LIVE SHEET WITH IMAGES (Sourcing/Finance)
    // ═══════════════════════════════════════════════════════════
    public function downloadLiveSheet(\App\Models\LiveSheet $liveSheet)
    {
        $items = $liveSheet->items()->with(['product' => fn ($q) => $q->withoutGlobalScopes()])->get();
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Live Sheet');

        $activeCompany = session('active_company') ?? '2100';
        $isUS = ($activeCompany === '2100');
        $currency = trim(config('app.active_currency_symbol', '$'));
        $lwhUnit = $isUS ? 'Inches' : 'CM';
        $weightUnit = $isUS ? 'LBS' : 'KG';

        $headers = [
            'S.No',                                    // 1
            'SKU',                                     // 2
            'SAP Code',                                // 3
            'Barcode',                                 // 4
            'Product Name',                            // 5
            'Image URL',                               // 6
            'Description',                             // 7
            'Product Specification',                   // 8
            'HSN/HTS',                                 // 9
            'Duty %',                                  // 10
            'Qty',                                     // 11
            "Vendor FOB({$currency})",                 // 12
            "Vendor WSP({$currency})",                 // 13
            "Total Price({$currency})",                // 14
            "Product Length ({$lwhUnit})",             // 15
            "Product Width ({$lwhUnit})",             // 16
            "Product Height ({$lwhUnit})",            // 17
            "Product Weight ({$weightUnit})",         // 18
            'Material Composition',                    // 19
            'Other Material',                          // 20
            'Color',                                   // 21
            'Product Finish',                          // 22
            'Category',                                // 23
            'Sub Category',                            // 24
            'Qty In Inner Pack',                       // 25
            "Inner Carton Length({$lwhUnit})",         // 26
            "Inner Carton Width({$lwhUnit})",         // 27
            "Inner Carton Height({$lwhUnit})",        // 28
            "Inner Carton Weight({$weightUnit})",     // 29
            'Qty In Master Pack',                      // 30
            "Master Carton Length ({$lwhUnit})",       // 31
            "Master Carton Width ({$lwhUnit})",       // 32
            "Master Carton Height ({$lwhUnit})",      // 33
            "Master Carton Weight ({$weightUnit})",   // 34
            'No Of Master Carton',                     // 35
            'Qty Offered (Units/Sets)',                // 36
            'CBM/Unit',                                // 37
            'Total CBM',                               // 38
            'Landed Cost'
        ];

        foreach ($headers as $col => $h) {
            $sheet->setCellValue([$col + 1, 1], $h);
        }

        $headerStyle = [
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'name' => 'Arial', 'size' => 9],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E3A5F']],
        ];
        $sheet->getStyle([1, 1, count($headers), 1])->applyFromArray($headerStyle);

        // Preload offer thumbnails
        $productIds = $items->pluck('product_id')->filter();
        $offerThumbnails = \App\Models\OfferSheetItem::whereIn('product_id', $productIds)
            ->whereNotNull('thumbnail')
            ->pluck('thumbnail', 'product_id');

        $row = 2;
        foreach ($items as $idx => $item) {
            $d = $item->product_details ?? [];
            $product = $item->product;

            $masterL = floatval($d['master_carton_length'] ?? $d['master_length'] ?? 0);
            $masterW = floatval($d['master_carton_width'] ?? $d['master_width'] ?? 0);
            $masterH = floatval($d['master_carton_height'] ?? $d['master_height'] ?? 0);
            $qtyMaster = intval($d['qty_master_pack'] ?? 1);
            $finalQty = intval($d['final_qty'] ?? $item->quantity);
            $totalCartons = $d['total_master_cartons'] ?? $d['no_of_master_carton'] ?? ($qtyMaster > 0 ? ceil($finalQty / $qtyMaster) : 0);

            // Image URL
            $imgPath = $offerThumbnails[$item->product_id] ?? $product->thumbnail ?? null;
            $imgUrl = '';
            if ($imgPath) {
                try {
                    $imgUrl = \App\Helpers\FileStorage::url($imgPath);
                } catch (\Exception $e) {
                    $imgUrl = '';
                }
            }

            $sheet->setCellValue([1, $row], $idx + 1);                                              // S.No
            $sheet->setCellValue([2, $row], $product->sku ?? '');                                    // SKU
            $sheet->setCellValue([3, $row], $d['sap_code'] ?? $product->sap_code ?? '');             // SAP Code
            $sheet->setCellValue([4, $row], $d['barcode'] ?? $product->barcode ?? '');               // Barcode
            $sheet->setCellValue([5, $row], $product->name ?? '');                                   // Product Name
            $sheet->setCellValue([6, $row], $imgUrl);                                                // Image URL
            $sheet->setCellValue([7, $row], $d['description'] ?? $product->description ?? '');       // Description
            $sheet->setCellValue([8, $row], $d['specification'] ?? '');                      // Product Specification
            $sheet->setCellValue([9, $row], $d['hsn_hts_code'] ?? $product->hsn_code ?? '');         // HSN/HTS
            $sheet->setCellValue([10, $row], $d['duty_percent'] ?? '');                              // Duty %
            $sheet->setCellValue([11, $row], $item->quantity ?? 0);                                  // Qty
            $sheet->setCellValue([12, $row], $d['vendor_fob'] ?? $item->unit_price ?? '');           // Vendor FOB
            $sheet->setCellValue([13, $row], $d['vendor_wsp'] ?? $d['wsp'] ?? '');                   // Vendor WSP
            $sheet->setCellValue([14, $row], $item->total_price ?? 0);                               // Total Price
            $sheet->setCellValue([15, $row], $d['length'] ?? $product->length ?? '');                 // Length
            $sheet->setCellValue([16, $row], $d['width'] ?? $product->width ?? '');                   // Width
            $sheet->setCellValue([17, $row], $d['height'] ?? $product->height ?? '');                 // Height
            $sheet->setCellValue([18, $row], $d['weight'] ?? $product->weight ?? '');                 // Weight
            $sheet->setCellValue([19, $row], $d['material'] ?? $product->material ?? '');             // Material
            $sheet->setCellValue([20, $row], $d['other_material'] ?? '');                             // Other Material
            $sheet->setCellValue([21, $row], $d['color'] ?? '');                                      // Color
            $sheet->setCellValue([22, $row], $d['finish'] ?? '');                                     // Finish
            $sheet->setCellValue([23, $row], $d['category'] ?? '');                                   // Category
            $sheet->setCellValue([24, $row], $d['sub_category'] ?? '');                               // Sub Category
            $sheet->setCellValue([25, $row], $d['qty_inner_pack'] ?? '');                             // Qty Inner
            $sheet->setCellValue([26, $row], $d['inner_carton_length'] ?? $d['inner_length'] ?? ''); // Inner L
            $sheet->setCellValue([27, $row], $d['inner_carton_width'] ?? $d['inner_width'] ?? '');   // Inner W
            $sheet->setCellValue([28, $row], $d['inner_carton_height'] ?? $d['inner_height'] ?? ''); // Inner H
            $sheet->setCellValue([29, $row], $d['inner_carton_weight'] ?? $d['inner_weight_kg'] ?? ''); // Inner Wt
            $sheet->setCellValue([30, $row], $d['qty_master_pack'] ?? '');                            // Qty Master
            $sheet->setCellValue([31, $row], $masterL ?: '');                                         // Master L
            $sheet->setCellValue([32, $row], $masterW ?: '');                                         // Master W
            $sheet->setCellValue([33, $row], $masterH ?: '');                                         // Master H
            $sheet->setCellValue([34, $row], $d['master_carton_weight'] ?? $d['master_weight_kg'] ?? ''); // Master Wt
            $sheet->setCellValue([35, $row], $d['no_of_master_carton'] ?? '');                                    // No Of Master Carton
            $sheet->setCellValue([36, $row], $item->quantity ?? '');               // Qty Offered
            $sheet->setCellValue([37, $row], $item->cbm_per_unit ?? '');                              // CBM/Unit
            $sheet->setCellValue([38, $row], $item->total_cbm ?? '');                                // Total CBM
            $sheet->setCellValue([39, $row], $d['landed_cost'] ?? '');                                 // Landed Cost

            // Make image URL clickable
            if ($imgUrl) {
                $sheet->getCell([6, $row])->getHyperlink()->setUrl($imgUrl);
                $sheet->getStyle([6, $row])->getFont()->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('1E40AF'))->setUnderline(true);
            }

            $row++;
        }

        // Auto-size columns
        foreach (range(1, count($headers)) as $col) {
            $sheet->getColumnDimensionByColumn($col)->setWidth($col === 6 ? 20 : ($col <= 5 ? 14 : 12));
        }

        $filename = "{$liveSheet->live_sheet_number}.xlsx";
        $path = storage_path("app/temp/{$filename}");
        @mkdir(dirname($path), 0775, true);

        (new Xlsx($spreadsheet))->save($path);
        return response()->download($path, $filename)->deleteFileAfterSend(true);
    }
    public function downloadLiveSheet020926(\App\Models\LiveSheet $liveSheet)
    {
        $items = $liveSheet->items()->with(['product' => fn ($q) => $q->withoutGlobalScopes()])->get();
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Live Sheet');

        $activeCompany = session('active_company') ?? '2100';
        $isUS = ($activeCompany === '2100');
        $currency = trim(config('app.active_currency_symbol')); // $, ₹, €
        $lwhUnit = $isUS ? 'Inches' : 'CM';
        $weightUnit = $isUS ? 'LBS' : 'KG';
        $headers = [
            'S.No',
            'SKU',
            'SAP Code',
            'Barcode',
            'Product Name',
            'Image',
            'Description',
            'Product Specification',//added
            'HSN/HTS',
            'Duty %',//added
            'Qty',
            "Vendor FOB({$currency})",
            "Vendor WSP({$currency})",
            "Total Price({$currency})",
            "Product Length ({$lwhUnit})",
            "Product Width ({$lwhUnit})",
            "Product Height ({$lwhUnit})",
            "Product Weight ({$weightUnit})",
            'Material Composition',
            'Other Material',//added
            'Color',
            'Product Finish',
            'Category',
            'Sub Category',//added
            'Qty In Inner Pack',
            "Inner Carton Length({$lwhUnit})",
            "Inner Carton Width({$lwhUnit})",
            "Inner Carton Height({$lwhUnit})",
            "Inner Carton Weight({$weightUnit})",
            'Qty In Master Pack',
            "Master Carton Length ({$lwhUnit})",
            "Master Carton Width ({$lwhUnit})",
            "Master Carton Height ({$lwhUnit})",
            "Master Carton Weight ({$weightUnit})",
            'No Of Master Carton',//added
            'Qty Offered (Units/Sets)',//added
            'CBM/Unit',
            'Total CBM'
        ];

        foreach ($headers as $col => $h) {
            $sheet->setCellValue([$col + 1, 1], $h);
        }

        $headerStyle = [
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'name' => 'Arial', 'size' => 9],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E3A5F']],
        ];
        $sheet->getStyle([1, 1, count($headers), 1])->applyFromArray($headerStyle);

        $row = 2;
        foreach ($items as $idx => $item) {
            $d = $item->product_details ?? [];
            $product = $item->product;

            $sheet->setCellValue([1, $row], $idx + 1);
            $sheet->setCellValue([2, $row], $product->sku ?? '');
            $sheet->setCellValue([3, $row], $d['sap_code'] ?? $product->sap_code ?? '');
            $sheet->setCellValue([4, $row], $d['barcode'] ?? $product->barcode ?? '');
            $sheet->setCellValue([5, $row], $product->name ?? '');

            // Column 6 — Image
            $imgPath = $product->thumbnail ?? null;
            if ($imgPath) {
                try {
                    if (\App\Helpers\FileStorage::disk() === 's3') {
                        $tempPath = tempnam(sys_get_temp_dir(), 'lsimg_');
                        file_put_contents($tempPath, \App\Helpers\FileStorage::get($imgPath));
                        $localPath = $tempPath;
                    } else {
                        $localPath = storage_path('app/public/' . $imgPath);
                    }

                    if (file_exists($localPath)) {
                        $drawing = new Drawing();
                        $drawing->setPath($localPath);
                        $drawing->setCoordinates(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(6) . $row);
                        $drawing->setWidth(45);
                        $drawing->setHeight(45);
                        $drawing->setOffsetX(3);
                        $drawing->setOffsetY(3);
                        $drawing->setWorksheet($sheet);
                    }
                } catch (\Exception $e) {
                    // Skip image
                }
            }

            $sheet->setCellValue([7, $row], $d['description'] ?? $product->description ?? '');
            $sheet->setCellValue([8, $row], $d['hsn_hts_code'] ?? $product->hsn_code ?? '');
            $sheet->setCellValue([9, $row], $item->quantity ?? 0);
            $sheet->setCellValue([10, $row], $d['vendor_fob'] ?? $item->unit_price ?? '');
            $sheet->setCellValue([11, $row], $d['vendor_wsp'] ?? $d['wsp'] ?? '');
            $sheet->setCellValue([12, $row], $item->total_price ?? 0);
            $sheet->setCellValue([13, $row], $d['length'] ?? $product->length ?? '');
            $sheet->setCellValue([14, $row], $d['width'] ?? $product->width ?? '');
            $sheet->setCellValue([15, $row], $d['height'] ?? $product->height ?? '');
            $sheet->setCellValue([16, $row], $d['weight'] ?? $product->weight ?? '');
            $sheet->setCellValue([17, $row], $d['material'] ?? $product->material ?? '');
            $sheet->setCellValue([18, $row], $d['color'] ?? '');
            $sheet->setCellValue([19, $row], $d['finish'] ?? '');
            $sheet->setCellValue([20, $row], $d['category'] ?? '');
            $sheet->setCellValue([21, $row], $d['qty_inner_pack'] ?? '');
            $sheet->setCellValue([22, $row], $d['inner_carton_length'] ?? '');
            $sheet->setCellValue([23, $row], $d['inner_carton_width'] ?? '');
            $sheet->setCellValue([24, $row], $d['inner_carton_height'] ?? '');
            $sheet->setCellValue([25, $row], $d['inner_carton_weight'] ?? '');
            $sheet->setCellValue([26, $row], $d['qty_master_pack'] ?? '');
            $sheet->setCellValue([27, $row], $d['master_carton_length'] ?? '');
            $sheet->setCellValue([28, $row], $d['master_carton_width'] ?? '');
            $sheet->setCellValue([29, $row], $d['master_carton_height'] ?? '');
            $sheet->setCellValue([30, $row], $d['master_carton_weight'] ?? '');
            $sheet->setCellValue([31, $row], $item->cbm_per_unit ?? '');
            $sheet->setCellValue([32, $row], $item->total_cbm ?? '');

            $sheet->getRowDimension($row)->setRowHeight($imgPath ? 40 : 18);
            $row++;
        }

        foreach (range(1, count($headers)) as $col) {
            $sheet->getColumnDimensionByColumn($col)->setWidth($col === 6 ? 9 : ($col <= 5 ? 14 : 12));
        }

        $filename = "{$liveSheet->live_sheet_number}.xlsx";
        $path = storage_path("app/temp/{$filename}");
        @mkdir(dirname($path), 0775, true);

        (new Xlsx($spreadsheet))->save($path);
        return response()->download($path, $filename)->deleteFileAfterSend(true);
    }

    // ═══════════════════════════════════════════════════════════
    // 3. LIVE SHEET INLINE UPDATE (Sourcing)
    // ═══════════════════════════════════════════════════════════

    public function updateLiveSheetItems(Request $request, \App\Models\LiveSheet $liveSheet)
    {
        if ($liveSheet->is_locked) {
            return response()->json(['error' => 'Cannot edit locked live sheet.'], 422);
        }

        $request->validate([
            'items'               => 'required|array',
            'items.*.id'          => 'required|exists:live_sheet_items,id',
            'items.*.product_name' => 'nullable|string|max:500',  // ← added validation for product_name
            'items.*.quantity'    => 'nullable|integer|min:0',
            'items.*.unit_price'  => 'nullable|numeric|min:0',
            'items.*.vendor_wsp'  => 'nullable|numeric|min:0',
            'items.*.description' => 'nullable|string|max:500',
            'items.*.hsn_hts_code'    => 'nullable|string|max:50',
            'items.*.barcode'     => 'nullable|string|max:100',
            'items.*.length'      => 'nullable|numeric',
            'items.*.width'       => 'nullable|numeric',
            'items.*.height'      => 'nullable|numeric',
            'items.*.weight'      => 'nullable|numeric',
            'items.*.material'    => 'nullable|string|max:200',
            'items.*.color'       => 'nullable|string|max:100',
            'items.*.qty_inner_pack'  => 'nullable|integer|min:0',
            'items.*.qty_master_pack' => 'nullable|integer|min:0',
            'items.*.category' => 'nullable|string|max:100',
            'items.*.sub_category' => 'nullable|string|max:100',
        ]);

        $updated = 0;
        $details = [];
        $errors = [];
        foreach ($request->items as $data) {
            $item = \App\Models\LiveSheetItem::where('id', $data['id'])
                ->where('live_sheet_id', $liveSheet->id)->first();
            if (!$item) {
                continue;
            }

            // ── Category Validation ────────────────────────────────
            if (!empty($data['category'])) {
                $categoryExists = \App\Models\Category::where('name', $data['category'])->exists();
                if (!$categoryExists) {
                    $errors[] = "Category '{$data['category']}' does not exist.";
                    continue;
                }
            }

            // ── Sub-Category Validation ────────────────────────────

            $details = $item->product_details ?? [];

            // ========== SUB-CATEGORY VALIDATION ==========
            if (isset($data['sub_category']) && $data['sub_category'] !== '') {

                // 1. Get category of this item from existing data
                $parentCategoryName = $details['category'] ?? null;

                if (empty($parentCategoryName)) {
                    return response()->json([
                        'success' => false,
                        'error'   => 'Please set Category first before setting Sub-Category.'
                    ], 422);
                }

                // 2. Find parent category
                $parentCategory = \App\Models\Category::where('name', $parentCategoryName)
                    ->whereNull('parent_id')
                    ->first();

                if (!$parentCategory) {
                    return response()->json([
                        'success' => false,
                        'error'   => "Parent Category '{$parentCategoryName}' not found."
                    ], 422);
                }

                // 3. Check if sub-category belongs to this parent
                $subCategoryExists = \App\Models\Category::where('name', $data['sub_category'])
                    ->where('parent_id', $parentCategory->id)
                    ->exists();

                if (!$subCategoryExists) {
                    return response()->json([
                        'success' => false,
                        'error'   => "Sub-Category '{$data['sub_category']}' does not belong to Category '{$parentCategoryName}'."
                    ], 422);
                }

            }
            // Update product name in products table
            if (!empty($data['product_name']) && $item->product) {
                $item->product->update(['name' => $data['product_name']]);
            }

            // Update product_details JSON fields
            $detailFields = [
                'vendor_wsp',
                'description',
                'hsn_hts_code',
                'barcode',
                'length',
                'width',
                'height',
                'weight',
                'material',
                'color',
                'qty_inner_pack',
                'qty_master_pack'
            ];
            foreach ($detailFields as $field) {
                $inputKey = $field;//str_replace('hsn_hts_code', 'hsn_code', $field);
                if (isset($data[$inputKey])) {
                    $details[$field] = $data[$inputKey];
                }
            }

            $qty = intval($data['quantity'] ?? $item->quantity);
            $unitPrice = floatval($data['unit_price'] ?? $item->unit_price);

            $item->update([
                'quantity'         => $qty,
                'unit_price'       => $unitPrice,
                'total_price'      => round($qty * $unitPrice, 2),
                'product_details'  => $details,
            ]);
            $updated++;
        }

        if (!empty($errors)) {
            return response()->json([
                'success' => false,
                'error'   => implode(' ', $errors)
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => "{$updated} item(s) updated.",
            'details' => $details
        ]);

        //  return response()->json(['success' => true, 'message' => "{$updated} item(s) updated.", 'details' => $details]);
    }

    // ── DELETE OFFER SHEET ──
    public function deleteOfferSheet(\App\Models\OfferSheet $offerSheet)
    {
        // Permission check
        if (!auth()->user()->isAdmin() && !\App\Services\PermissionService::can(auth()->user(), 'sourcing.offer-sheet.delete')) {
            abort(403, 'You do not have permission to delete offer sheets.');
        }

        $number = $offerSheet->offer_sheet_number;
        $itemCount = $offerSheet->items()->count();

        \DB::transaction(function () use ($offerSheet) {
            $offerSheet->items()->delete();
            $offerSheet->delete();
        });

        \App\Models\ActivityLog::log('deleted', 'offer_sheet', auth()->user(), null, [
            'offer_sheet_number' => $number,
            'items_deleted'      => $itemCount,
            'deleted_by'         => auth()->user()->name,
        ], "Offer sheet {$number} deleted with {$itemCount} items by " . auth()->user()->name);

        return redirect()->route('sourcing.offer-sheets')->with('success', "Offer sheet {$number} deleted ({$itemCount} items).");
    }

    // ── DELETE LIVE SHEET ──
    public function deleteLiveSheet(\App\Models\LiveSheet $liveSheet)
    {
        if (!auth()->user()->isAdmin() && !\App\Services\PermissionService::can(auth()->user(), 'sourcing.live-sheet.delete')) {
            abort(403, 'You do not have permission to delete live sheets.');
        }

        // Prevent deleting locked live sheets unless admin
        if ($liveSheet->is_locked && !auth()->user()->isAdmin()) {
            return back()->with('error', 'Cannot delete a locked live sheet. Contact admin.');
        }

        $number = $liveSheet->live_sheet_number;
        $itemCount = $liveSheet->items()->count();

        \DB::transaction(function () use ($liveSheet) {
            // Delete related data
            \DB::table('commission_revisions')->where('live_sheet_id', $liveSheet->id)->delete();
            \DB::table('wsp_revisions')->where('live_sheet_id', $liveSheet->id)->delete();
            $liveSheet->items()->delete();
            $liveSheet->delete();
        });

        \App\Models\ActivityLog::log('deleted', 'live_sheet', auth()->user(), null, [
            'live_sheet_number' => $number,
            'items_deleted'     => $itemCount,
            'deleted_by'        => auth()->user()->name,
        ], "Live sheet {$number} deleted with {$itemCount} items by " . auth()->user()->name);

        return redirect()->route('sourcing.live-sheets')->with('success', "Live sheet {$number} deleted ({$itemCount} items).");
    }

    // ── DELETE ITEM FROM LIVE SHEET ──
    public function deleteLiveSheetItem(\App\Models\LiveSheet $liveSheet, \App\Models\LiveSheetItem $item)
    {
        if (!auth()->user()->isAdmin() && !\App\Services\PermissionService::can(auth()->user(), 'sourcing.live-sheet.delete')) {
            abort(403, 'You do not have permission to delete live sheet items.');
        }

        if ($item->live_sheet_id !== $liveSheet->id) {
            abort(404);
        }

        if ($liveSheet->is_locked && !auth()->user()->isAdmin()) {
            return response()->json(['error' => 'Cannot delete items from a locked live sheet.'], 422);
        }

        $sku = $item->product->sku ?? '—';
        $productName = $item->product->name ?? '—';

        // Delete WSP revisions for this product on this live sheet
        \DB::table('wsp_revisions')
            ->where('live_sheet_id', $liveSheet->id)
            ->where('product_id', $item->product_id)
            ->delete();

        $item->delete();

        // Recalculate totals
        $liveSheet->update([
            'total_cbm' => $liveSheet->items()->sum('total_cbm'),
        ]);

        \App\Models\ActivityLog::log('deleted', 'live_sheet_item', $liveSheet, auth()->user(), [
            'sku'           => $sku,
            'product_name'  => $productName,
            'product_id'    => $item->product_id,
            'deleted_by'    => auth()->user()->name,
        ], "Product {$sku} ({$productName}) removed from {$liveSheet->live_sheet_number} by " . auth()->user()->name);

        if (request()->expectsJson()) {
            return response()->json(['success' => true, 'message' => "Product {$sku} removed from live sheet."]);
        }

        return back()->with('success', "Product {$sku} ({$productName}) removed from live sheet.");
    }

    // ── DELETE ITEM FROM OFFER SHEET ──
    public function deleteOfferSheetItem(\App\Models\OfferSheet $offerSheet, \App\Models\OfferSheetItem $item)
    {
        if (!auth()->user()->isAdmin() && !\App\Services\PermissionService::can(auth()->user(), 'sourcing.offer-sheet.delete')) {
            abort(403);
        }

        if ($item->offer_sheet_id !== $offerSheet->id) {
            abort(404);
        }

        $sku = $item->product_sku ?? '—';
        $item->delete();

        $offerSheet->update(['total_products' => $offerSheet->items()->count()]);

        \App\Models\ActivityLog::log('deleted', 'offer_sheet_item', $offerSheet, auth()->user(), [
            'sku' => $sku, 'deleted_by' => auth()->user()->name,
        ], "Product {$sku} removed from {$offerSheet->offer_sheet_number}");

        if (request()->expectsJson()) {
            return response()->json(['success' => true, 'message' => "Product {$sku} removed."]);
        }

        return back()->with('success', "Product {$sku} removed from offer sheet.");
    }


    public function editVendor(Vendor $vendor)
    {
        $categories = \App\Models\Category::whereNull('parent_id')
            ->orderBy('name')
            ->get();

        $vendor->load('categories', 'documents');

        return view('sourcing.vendors.edit', compact('vendor', 'categories'));
    }

    public function updateVendor(Request $request, Vendor $vendor)
    {
        $request->validate([
            'company_name'    => 'required|string|max:255',
            'contact_person'  => 'required|string|max:255',
            'email'           => 'required|email|max:255',
            'phone'           => 'required|string|max:20',
            'address'         => 'nullable|string|max:500',
            'street_address'  => 'nullable|string|max:500',
            'city'            => 'nullable|string|max:100',
            'province_state'  => 'nullable|string|max:100',
            'pincode'         => 'nullable|string|max:10',
            'country'         => 'nullable|string|max:100',
            // 'gst_number'      => 'nullable|string|max:20',
            // 'iec_code'        => 'nullable|string|max:20',
            // 'rex_number'      => 'nullable|string|max:20',
            // 'msme_number'     => 'nullable|string|max:50',
            // 'landline'        => 'nullable|string|max:20',
            // 'official_website' => 'nullable|string|max:255',
            // 'bank_name'       => 'nullable|string|max:255',
            // 'bank_ifsc'       => 'nullable|string|max:20',
            // 'bank_swift_code' => 'nullable|string|max:11',
            // 'bank_account_number' => 'nullable|string|max:50',
            // 'finance_contact_person' => 'nullable|string|max:255',
            'categories'      => 'nullable|array|max:2',
            'categories.*'    => 'exists:categories,id',
        ], [
            'categories.max' => 'You can assign a maximum of 2 categories per vendor.',
        ]);

        try {
            \DB::beginTransaction();

            // $vendor->update($request->only([
            //     'company_name', 'contact_person', 'email', 'phone',
            //     'address', 'street_address', 'city', 'province_state',
            //     'pincode', 'country', 'gst_number', 'iec_code',
            //     'rex_number', 'msme_number', 'landline', 'official_website',
            //     'bank_name', 'bank_ifsc', 'bank_swift_code', 'bank_account_number',
            //     'finance_contact_person',
            // ]));

            $vendor->update($request->only([
                          'company_name', 'contact_person', 'email', 'phone',
                          'address', 'street_address', 'city', 'province_state',
                          'pincode', 'country',
                      ]));

            // Sync categories (max 2)
            $categoryIds = array_slice($request->input('categories', []), 0, 2);
            $vendor->categories()->sync($categoryIds);

            \App\Models\ActivityLog::log('updated', 'vendor', $vendor, null, [
                'updated_fields' => array_keys($request->only([
                    'company_name', 'contact_person', 'email', 'phone',
              'address', 'street_address', 'city', 'province_state',
              'pincode', 'country',
                ])),
                'categories' => $categoryIds,
            ], "Vendor {$vendor->company_name} basic info updated");

            \DB::commit();

            return redirect()->route('sourcing.vendors.show', $vendor)
                ->with('success', 'Vendor basic information updated successfully.');
        } catch (\Exception $e) {
            \DB::rollBack();
            \Log::error('Vendor update failed: ' . $e->getMessage());
            return back()->with('error', 'Failed to update vendor: ' . $e->getMessage())->withInput();
        }
    }
}
