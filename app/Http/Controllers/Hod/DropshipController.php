<?php

namespace App\Http\Controllers\Hod;

use App\Http\Controllers\Controller;
use App\Models\{Product, Vendor, Warehouse, Inventory, InventoryLog, ActivityLog};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DropshipController extends Controller
{
    public function index(Request $request)
    {
        $activeCompany = session('active_company');

        $stats = [
            'total_products'  => Product::where('status', 'dropship')->where('company_code', $activeCompany)->count(),
            'total_vendors'   => Product::where('status', 'dropship')->where('company_code', $activeCompany)->distinct('vendor_id')->count('vendor_id'),
            'total_inventory' => Inventory::whereHas('product', fn ($q) => $q->where('status', 'dropship')->where('company_code', $activeCompany))->sum('available_quantity'),
        ];

        $products = Product::where('status', 'dropship')
            ->where('company_code', $activeCompany)
            ->when($request->search, function ($q, $search) {
                $q->where(function ($q) use ($search) {
                    $q->where('name', 'LIKE', "%{$search}%")
                      ->orWhere('sku', 'LIKE', "%{$search}%")
                      ->orWhere('sap_code', 'LIKE', "%{$search}%")
                      ->orWhere('barcode', 'LIKE', "%{$search}%");
                });
            })
            ->when($request->vendor_id, fn ($q, $v) => $q->where('vendor_id', $v))
            ->when($request->category_id, fn ($q, $v) => $q->where('category_id', $v))
            ->with('vendor', 'category')
            ->latest()
            ->paginate(30)
            ->withQueryString();

        // $vendors = Vendor::where('vendor_type', 'dropship')->orderBy('company_name')->get();

        $vendors = Vendor::whereHas('products', fn ($q) => $q->where('status', 'dropship')->where('company_code', $activeCompany))
               ->orderBy('company_name')->get();

        $warehouses = Warehouse::active()->orderBy('name')->get();

        return view('hod.dropship.index', compact('stats', 'products', 'vendors', 'warehouses'));
    }


    public function downloadProductTemplate()
    {
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Product Template');

        $headers = ['Vendor Name', 'Vendor SKU', 'SAP Code', 'Barcode', 'Product Name', 'Product Description', 'Hsn & Hts Code', 'Product Length (In Inches)', 'Product Width (In Inches)', 'Product Height (In Inches)', 'Product Weight(In Kg)', 'Material Composition', 'Other Material', 'Color', 'Product Finish', 'Category', 'Sub Category', 'Qty In Inner Pack', 'Inner Carton Length(In Inches)', 'Inner Carton Width(In Inches)', 'Inner Carton Height(In Inches)', 'Qty In Master Pack', 'Master Carton Length(In Inches)', 'Master Carton Width(In Inches)', 'Master Carton Height(In Inches)', 'Master Carton Weight in (Kg)', 'Inventory(Units / Sets)', 'Vendor WSP', 'EB WSP', 'Comments'];

        foreach ($headers as $i => $h) {
            $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
            $sheet->setCellValue($col . '1', $h);
            $sheet->getStyle($col . '1')->getFont()->setBold(true);
        }

        // Set SKU, SAP Code, Barcode columns as text to prevent exponential notation
        foreach (['B', 'C', 'D'] as $col) {
            $sheet->getStyle($col . '2:' . $col . '5000')
                ->getNumberFormat()->setFormatCode(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_TEXT);
        }

        $filePath = storage_path('app/temp/Dropship-Product-Template.xlsx');
        @mkdir(dirname($filePath), 0755, true);
        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
        $writer->save($filePath);
        $spreadsheet->disconnectWorksheets();

        return response()->download($filePath, 'Dropship-Product-Template.xlsx')->deleteFileAfterSend(true);
    }
    public function downloadInventoryTemplate()
    {
        $activeCompany = session('active_company');
        $products = Product::where('status', 'dropship')->where('company_code', $activeCompany)->get();

        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Inventory Template');

        $sheet->setCellValue('A1', 'Vendor SKU');
        $sheet->setCellValue('B1', 'Quantity');
        $sheet->getStyle('A1:B1')->getFont()->setBold(true);

        // Set SKU column as text
        $sheet->getStyle('A2:A' . ($products->count() + 1))
            ->getNumberFormat()->setFormatCode(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_TEXT);

        $row = 2;
        foreach ($products as $p) {
            $sheet->setCellValueExplicit('A' . $row, $p->sku, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $row++;
        }

        $filePath = storage_path('app/temp/Dropship-Inventory-Update-Template.xlsx');
        @mkdir(dirname($filePath), 0755, true);
        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
        $writer->save($filePath);
        $spreadsheet->disconnectWorksheets();

        return response()->download($filePath, 'Dropship-Inventory-Update-Template.xlsx')->deleteFileAfterSend(true);
    }
    public function uploadProducts(Request $request)
    {
        $request->validate([
            'product_file' => 'required|file|max:10240',
        ]);

        $activeCompany = session('active_company');
        $file = $request->file('product_file');

        $ext = strtolower($file->getClientOriginalExtension());
        if (!in_array($ext, ['csv', 'xlsx', 'xls'])) {
            return back()->with('error', 'File must be CSV or XLSX.');
        }

        $originalName = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        $fileName = $originalName . '_' . $activeCompany . '_' . date('Y-m-d_His') . '.' . $ext;
        $path = $file->storeAs('dropship-uploads/' . date('Y-m'), $fileName, \App\Helpers\FileStorage::disk());

        try {
            $rows = $this->readFile($file->getRealPath(), $ext);
            if (count($rows) < 2) {
                return back()->with('error', 'File is empty.');
            }

            $result = $this->processProductRows($rows, $activeCompany);

            ActivityLog::log('uploaded', 'dropship', auth()->user(), null, [
                'company_code' => $request->company_code,
                'created' => $result['created'],
                'updated' => $result['updated'],
                'errors' => count($result['errors']),
            ], "Dropship: {$result['created']} created, {$result['updated']} updated");

            $msg = "{$result['created']} created, {$result['updated']} updated from {$result['total_rows']} rows.";

            if (!empty($result['errors'])) {
                $msg .= ' ' . count($result['errors']) . ' error(s).';
                $errorKey = 'upload_errors_' . auth()->id() . '_' . time();
                \Cache::put($errorKey, array_slice($result['errors'], 0, 30), now()->addMinutes(10));

                return back()
                    ->with($result['created'] + $result['updated'] > 0 ? 'success' : 'error', $msg)
                    ->with('error_key', $errorKey);
            }

            return back()->with('success', $msg);

        } catch (\Exception $e) {
            \App\Helpers\FileStorage::delete($path);
            \Log::error('Dropship upload failed: ' . $e->getMessage());
            return back()->with('error', 'Upload failed: ' . \Str::limit($e->getMessage(), 150));
        }
    }

    private function processProductRows(array $rows, string $companyCode): array
    {
        $header = array_map(fn ($h) => strtolower(trim($h ?? '')), $rows[0]);
        $colMap = [];
        $aliases = [
            'vendor_name' => ['vendor name', 'vendor', 'vendor_name'],
            'sku'         => ['sku', 'vendor sku', 'style code', 'product code'],
            'sap_code' => ['sap code', 'sap', 'sap_id'],
            'barcode' => ['barcode', 'upc', 'ean'],
            'name'        => ['product name', 'name', 'product_name', 'title'],
            'description' => ['description', 'product description'],
            'hsn_code'    => ['hsn code', 'hsn', 'hts code'],
            'length'      => ['product length',  'product length (in inches)'],
            'width'       => ['product width',  'product width (in inches)'],
            'height'      => ['product height', 'product height (in inches)'],
            'weight'      => ['product weight', 'product weight(in kg)'],
            'material'    => ['material composition'],
            'other_material'    => ['other material'],
            'color'       => ['color', 'colour'],
            'product_finish'       => ['product finish'],
            'category'    => ['category', 'product category'],
            'fob'         => ['fob price', 'fob', 'price', 'unit price', 'vendor price'],
            'qty_in_inner_pack' => ['qty in inner pack', 'quantity in inner pack', 'qty_inner_pack'],
            'inner_length' => ['inner carton length(in inches)', 'inner carton length', 'inner_length'],
            'inner_width' => ['inner carton width(in inches)', 'inner carton width', 'inner_width'],
            'inner_height' => ['inner carton height(in inches)', 'inner carton height', 'inner_height'],
            'master_length' => ['master carton length(in inches)', 'master carton length', 'master_length'],
            'master_width' => ['master carton width(in inches)', 'master carton width', 'master_width'],
            'master_height' => ['master carton height(in inches)', 'master carton height', 'master_height'],
            'master_weight_kg' => ['master carton weight in (kg)', 'master carton weight', 'master_weight_kg'],

            'currency'    => ['currency'],
            'warehouse'   => ['warehouse name', 'warehouse', 'warehouse_name','warehouse code', 'warehouse_code'],
            'inventory'   => ['inventory', 'stock', 'available'],
            'inventory_units_sets' => ['inventory(units / sets)', 'inventory'],
            'vendor_wsp' => ['vendor wsp', 'vendor_wsp'],
            'eb_wsp' => ['eb wsp', 'eb_wsp'],
            'comments' => ['comments']

        ];

        foreach ($aliases as $key => $names) {
            foreach ($header as $i => $h) {
                if (in_array($h, $names)) {
                    $colMap[$key] = $i;
                    break;
                }
            }
        }

        $missing = [];
        foreach (['vendor_name', 'sku', 'name', 'sap_code'] as $req) {
            if (!isset($colMap[$req])) {
                $missing[] = $req;
            }
        }
        if (!empty($missing)) {
            return ['created' => 0, 'updated' => 0, 'errors' => ['Missing columns: ' . implode(', ', $missing)], 'total_rows' => 0];
        }

        $get = fn ($row, $key) => isset($colMap[$key]) ? trim($row[$colMap[$key]] ?? '') : '';
        $created = 0;
        $updated = 0;
        $errors = [];
        $totalRows = count($rows) - 1;
        $currency = match ($companyCode) {
            '2000' => 'INR',
            '2200' => 'EUR',
            '2400' => 'GBP',
            default => 'USD'
        };

        for ($i = 1; $i < count($rows); $i++) {
            $row = $rows[$i];
            $rowNum = $i + 1;
            $sku = $get($row, 'sku');
            if (empty($sku)) {
                continue;
            }

            $vendorName = $get($row, 'vendor_name');
            $productName = $get($row, 'name');
            $qty = intval($get($row, 'quantity'));

            if (empty($vendorName)) {
                $errors[] = "Row {$rowNum}: Vendor Name empty.";
                continue;
            }
            if (empty($productName)) {
                $errors[] = "Row {$rowNum}: Product Name empty.";
                continue;
            }
            // Check if SKU already exists as dropship product
            $product = Product::withoutGlobalScopes()->where('status', 'dropship')->where('sku', $sku)->where('company_code', $companyCode)->first();
            $isUpdate = $product && $product->status === 'dropship';

            // For new products, validate SAP code uniqueness
            if (!$isUpdate) {
                $sapCodeCheck = Product::withoutGlobalScopes()->where('status', 'dropship')->where('sap_code', $get($row, 'sap_code'))->where('company_code', $companyCode)->first();
                if ($sapCodeCheck) {
                    $errors[] = "Row {$rowNum}: SAP Code '{$get($row, 'sap_code')}' is already in use. It is used by {$sapCodeCheck->name} (SKU: {$sapCodeCheck->sku})";
                    continue;
                }
            } elseif ($isUpdate && $get($row, 'sap_code')) {
                // For updates, check SAP code isn't used by a DIFFERENT product
                $sapCodeCheck = Product::withoutGlobalScopes()->where('status', 'dropship')->where('sap_code', $get($row, 'sap_code'))
                    ->where('company_code', $companyCode)
                    ->where('id', '!=', $product->id)
                    ->first();
                if ($sapCodeCheck) {
                    $errors[] = "Row {$rowNum}: SAP Code '{$get($row, 'sap_code')}' is already in use by {$sapCodeCheck->name} (SKU: {$sapCodeCheck->sku})";
                    continue;
                }
            }

            // If SKU exists but is NOT dropship, reject it
            if ($product && !$isUpdate) {
                $errors[] = "Row {$rowNum}: SKU '{$sku}' is already in use by non-dropship product {$product->name}";
                continue;
            }

            $vendor = Vendor::where('company_name', 'LIKE', "%{$vendorName}%")->first();
            if (!$vendor) {
                $errors[] = "Row {$rowNum}: Vendor '{$vendorName}' not found.";
                continue;
            }

            $warehouseCode = $get($row, 'warehouse');
            $warehouse = $warehouseCode
                ? Warehouse::where('code', $warehouseCode)->where('company_code', $companyCode)->first()
                : null;
            if (!$warehouse) {
                $errors[] = "Row {$rowNum}: No warehouse found.";
                continue;
            }

            try {
                DB::beginTransaction();

                $productData = [
                    'name' => $productName,
                    'vendor_id' => $vendor->id,
                    'company_code' => $companyCode,
                    'status' => 'dropship',
                    'currency' => $get($row, 'currency') ?: $currency,
                ];

                if ($get($row, 'sap_code')) {
                    $productData['sap_code'] = $get($row, 'sap_code');
                }
                if ($get($row, 'barcode')) {
                    $productData['barcode'] = $get($row, 'barcode');
                }
                if ($get($row, 'description')) {
                    $productData['description'] = $get($row, 'description');
                }
                if ($get($row, 'material')) {
                    $productData['material'] = $get($row, 'material');
                }
                if ($get($row, 'color')) {
                    $productData['color'] = $get($row, 'color');
                }
                if ($get($row, 'length')) {
                    $productData['length'] = floatval($get($row, 'length'));
                }
                if ($get($row, 'width')) {
                    $productData['width'] = floatval($get($row, 'width'));
                }
                if ($get($row, 'height')) {
                    $productData['height'] = floatval($get($row, 'height'));
                }
                if ($get($row, 'weight')) {
                    $productData['weight'] = floatval($get($row, 'weight'));
                }
                if ($get($row, 'hsn')) {
                    $productData['hsn_code'] = $get($row, 'hsn');
                }
                if ($get($row, 'vendor_wsp')) {
                    $productData['vendor_wsp'] = floatval($get($row, 'vendor_wsp'));
                }
                if ($get($row, 'eb_wsp')) {
                    $productData['eb_wsp'] = floatval($get($row, 'eb_wsp'));
                }

                if ($get($row, 'fob')) {
                    $productData['fob_price'] = floatval($get($row, 'fob'));
                    $productData['vendor_price'] = floatval($get($row, 'fob'));
                }
                $l = floatval($get($row, 'length')) / 100;
                $w = floatval($get($row, 'width')) / 100;
                $h = floatval($get($row, 'height')) / 100;
                if ($l > 0 && $w > 0 && $h > 0) {
                    $productData['cbm'] = round($l * $w * $h, 6);
                }

                $productData['product_details_dropship'] = json_encode([
                    'product_finish' => ($get($row, 'product_finish')) ? $get($row, 'product_finish') : null,
                    'other_material' => ($get($row, 'other_material')) ? $get($row, 'other_material') : null,
                    'inner_length' => ($get($row, 'inner_length')) ? floatval($get($row, 'inner_length')) : null,
                    'inner_width' => ($get($row, 'inner_width')) ? floatval($get($row, 'inner_width')) : null,
                    'inner_height' => ($get($row, 'inner_height')) ? floatval($get($row, 'inner_height')) : null,
                    'qty_in_inner_pack' => ($get($row, 'qty_in_inner_pack')) ? floatval($get($row, 'qty_in_inner_pack')) : null,
                    'master_length' => ($get($row, 'master_length')) ? floatval($get($row, 'master_length')) : null,
                    'master_width' => ($get($row, 'master_width')) ? floatval($get($row, 'master_width')) : null,
                    "master_height" => ($get($row, 'master_height')) ? floatval($get($row, 'master_height')) : null,
                    "master_weight_kg" => ($get($row, 'master_weight_kg')) ? floatval($get($row, 'master_weight_kg')) : null,
                    'inventory_units_sets' => ($get($row, 'inventory_units_sets')) ? $get($row, 'inventory_units_sets') : null,
                    'comments' => ($get($row, 'comments')) ? $get($row, 'comments') : null,
                ], true);

                if ($isUpdate) {
                    // Update existing dropship product with all provided info
                    $product->update($productData);
                    // if ($qty > 0) {
                    //     $product->update(['stock_quantity' => Inventory::where('product_id', $product->id)->sum('quantity') + $qty]);
                    // }
                    $updated++;
                } else {
                    // Create new dropship product
                    $productData['sku'] = $sku;
                    $productData['stock_quantity'] = $qty;
                    $product = Product::create($productData);
                    $created++;

                    // Handle inventory
                    $inventory = Inventory::firstOrCreate(
                        ['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'company_code' => $companyCode],
                        ['quantity' => 0, 'reserved_quantity' => 0, 'available_quantity' => 0, 'received_date' => now()]
                    );

                }



                // if ($qty > 0) {
                //     $inventory->increment('quantity', $qty);
                //     $inventory->increment('available_quantity', $qty);

                //     InventoryLog::record($inventory, $isUpdate ? 'dropship_update' : 'dropship_inward', $qty, [
                //         'description' => ($isUpdate ? "Dropship update" : "Dropship upload") . ": {$qty} units of {$sku}",
                //         'reference_type' => 'dropship_upload',
                //         'reference_code' => "DS-" . now()->format('YmdHis'),
                //     ]);
                // }

                DB::commit();
            } catch (\Exception $e) {
                DB::rollBack();
                $errors[] = "Row {$rowNum}: Failed — " . $e->getMessage();
            }
        }
        return ['created' => $created, 'updated' => $updated, 'errors' => $errors, 'total_rows' => $totalRows];
    }

    public function updateInventory(Request $request)
    {
        $request->validate([
            'inventory_file' => 'required|file|max:10240',
            'update_mode'    => 'required|in:add,set',
        ]);

        $activeCompany = session('active_company');

        $file = $request->file('inventory_file');
        $ext = strtolower($file->getClientOriginalExtension());
        if (!in_array($ext, ['csv', 'xlsx', 'xls'])) {
            return back()->with('error', 'File must be CSV or XLSX.');
        }

        try {
            $rows = $this->readFile($file->getRealPath(), $ext);
            if (count($rows) < 2) {
                return back()->with('error', 'File is empty.');
            }

            $header = array_map(fn ($h) => strtolower(trim($h ?? '')), $rows[0]);
            $skuCol = null;
            $qtyCol = null;
            foreach ($header as $i => $h) {
                if (in_array($h, ['vendor sku', 'sku', 'style code'])) {
                    $skuCol = $i;
                }
                if (in_array($h, ['quantity', 'qty', 'stock'])) {
                    $qtyCol = $i;
                }
            }
            if ($skuCol === null || $qtyCol === null) {
                return back()->with('error', 'File must have "Vendor SKU" and "Quantity" columns.');
            }

            $mode = $request->update_mode;
            $updated = 0;
            $errors = [];

            for ($i = 1; $i < count($rows); $i++) {
                $row = $rows[$i];
                $rowNum = $i + 1;
                $sku = trim($row[$skuCol] ?? '');
                $qty = intval($row[$qtyCol] ?? 0);
                if (empty($sku)) {
                    continue;
                }
                if ($qty < 0) {
                    $errors[] = "Row {$rowNum}: Invalid quantity.";
                    continue;
                }

                $product = Product::withoutGlobalScopes()->where('sku', $sku)->where('status', 'dropship')->where('company_code', $activeCompany)->first();

                if (!$product) {
                    $errors[] = "Row {$rowNum}: SKU '{$sku}' not found.";
                    continue;
                }

                // Get warehouse from product's existing inventory record
                $inventory = Inventory::where('product_id', $product->id)
                    ->where('company_code', $activeCompany)
                    ->first();

                if (!$inventory) {
                    $errors[] = "Row {$rowNum}: No inventory record found for SKU '{$sku}'.";
                    continue;
                }

                try {
                    DB::beginTransaction();

                    $prevQty = $inventory->quantity;

                    if ($mode === 'set') {
                        $newAvail = max(0, $qty - $inventory->reserved_quantity);
                        $changeQty = $qty - $prevQty;
                        $inventory->update(['quantity' => $qty, 'available_quantity' => $newAvail]);
                        $desc = "Set to {$qty} (was {$prevQty}) for {$sku}";
                        $action = 'inventory_set';
                    } else {
                        $inventory->increment('quantity', $qty);
                        $inventory->increment('available_quantity', $qty);
                        $changeQty = $qty;
                        $desc = "Added {$qty} to {$sku} (was {$prevQty}, now " . ($prevQty + $qty) . ")";
                        $action = 'inventory_add';
                    }

                    $product->update(['stock_quantity' => Inventory::where('product_id', $product->id)->sum('quantity')]);

                    InventoryLog::record($inventory, $action, $changeQty, [
                        'description' => $desc,
                        'reference_type' => 'dropship_inventory_update',
                        'reference_code' => "DSU-" . now()->format('YmdHis'),
                        'metadata' => ['mode' => $mode, 'row' => $rowNum],
                    ]);

                    DB::commit();
                    $updated++;
                } catch (\Exception $e) {
                    DB::rollBack();
                    $errors[] = "Row {$rowNum}: Failed — " . $e->getMessage();
                }
            }

            ActivityLog::log('updated', 'dropship_inventory', auth()->user(), null, [
                'mode' => $mode,
                'updated' => $updated,
                'errors' => count($errors),
            ], "Dropship inventory: {$updated} SKUs ({$mode})");

            $msg = "{$updated} SKU(s) updated.";
            if (!empty($errors)) {
                $msg .= ' ' . count($errors) . ' error(s).';
            }

            return back()->with('inventory_result', ['updated' => $updated, 'errors' => $errors])
                ->with($updated > 0 ? 'success' : 'error', $msg);
        } catch (\Exception $e) {
            \Log::error('Dropship inventory update failed: ' . $e->getMessage());
            return back()->with('error', 'Failed: ' . $e->getMessage());
        }
    }

    private function readFile(string $fullPath, string $ext): array
    {
        if (in_array($ext, ['xlsx', 'xls'])) {
            $reader = new \PhpOffice\PhpSpreadsheet\Reader\Xlsx();
            $reader->setReadDataOnly(false);
            $spreadsheet = $reader->load($fullPath);
            return $spreadsheet->getActiveSheet()->toArray(null, true, true, false);
        }
        $rows = [];
        if (($handle = fopen($fullPath, 'r')) !== false) {
            while (($row = fgetcsv($handle)) !== false) {
                $rows[] = $row;
            }
            fclose($handle);
        }
        return $rows;
    }

    public function downloadProducts()
    {
        $activeCompany = session('active_company');
        $products = Product::withoutGlobalScopes()->where('status', 'dropship')->where('company_code', $activeCompany)->with('vendor', 'category')->orderBy('sku')->get();

        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Dropship Products');

        $headers = ['SKU', 'Product Name', 'Vendor Name', 'Description', 'Category', 'Material', 'Color', 'Length (inch)', 'Width (inch)', 'Height (inch)', 'Weight (kg)', 'CBM', 'HSN Code', 'EB Price','Vendor Price', 'Currency', 'SAP Code', 'Company Code', 'Created'];

        foreach ($headers as $i => $h) {
            $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
            $sheet->setCellValue($col . '1', $h);
            $sheet->getStyle($col . '1')->getFont()->setBold(true);
        }

        $row = 2;
        foreach ($products as $p) {
            $sheet->setCellValueExplicit('A' . $row, $p->sku ?? '', \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->setCellValue('B' . $row, $p->name ?? '');
            $sheet->setCellValue('C' . $row, $p->vendor->company_name ?? '');
            $sheet->setCellValue('D' . $row, substr($p->description ?? '', 0, 100));
            $sheet->setCellValue('E' . $row, $p->category->name ?? '');
            $sheet->setCellValue('F' . $row, $p->material ?? '');
            $sheet->setCellValue('G' . $row, $p->color ?? '');
            $sheet->setCellValue('H' . $row, $p->length ?? '');
            $sheet->setCellValue('I' . $row, $p->width ?? '');
            $sheet->setCellValue('J' . $row, $p->height ?? '');
            $sheet->setCellValue('K' . $row, $p->weight ?? '');
            $sheet->setCellValue('L' . $row, $p->cbm ?? '');
            $sheet->setCellValueExplicit('M' . $row, $p->hsn_code ?? '', \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->setCellValue('N' . $row, floatval($p->eb_wsp ?? 0));
            $sheet->setCellValue('O' . $row, floatval($p->vendor_wsp ?? 0));
            $sheet->setCellValue('P' . $row, $p->currency ?? 'USD');
            $sheet->setCellValueExplicit('Q' . $row, $p->sap_code ?? '', \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->setCellValue('R' . $row, $p->company_code ?? '');
            $sheet->setCellValue('T' . $row, $p->created_at?->format('Y-m-d') ?? '');
            $row++;
        }

        $fileName = 'Dropship-Products-' . now()->format('Y-m-d') . '.xlsx';
        $filePath = storage_path('app/temp/' . $fileName);
        @mkdir(dirname($filePath), 0755, true);
        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
        $writer->save($filePath);
        $spreadsheet->disconnectWorksheets();

        return response()->download($filePath, $fileName)->deleteFileAfterSend(true);
    }
    public function downloadInventory(Request $request)
    {
        $activeCompany = session('active_company');
        $inventory = Inventory::whereHas('product', fn ($q) => $q->where('status', 'dropship')->where('company_code', $activeCompany))
            ->with('product.vendor', 'warehouse')
            ->when($activeCompany, fn ($q, $v) => $q->where('company_code', $v))
            ->when($request->warehouse_id, fn ($q, $v) => $q->where('warehouse_id', $v))
            ->get();

        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Dropship Inventory');

        $headers = ['SKU', 'Product Name', 'Vendor Name', 'Warehouse', 'Quantity', 'Reserved', 'Available', 'Received Date', 'Company Code'];
        foreach ($headers as $i => $h) {
            $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
            $sheet->setCellValue($col . '1', $h);
            $sheet->getStyle($col . '1')->getFont()->setBold(true);
        }

        $row = 2;
        foreach ($inventory as $inv) {
            $sheet->setCellValueExplicit('A' . $row, $inv->product->sku ?? '', \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->setCellValue('B' . $row, $inv->product->name ?? '');
            $sheet->setCellValue('C' . $row, $inv->product->vendor->company_name ?? '');
            $sheet->setCellValue('D' . $row, $inv->warehouse->name ?? '');
            $sheet->setCellValue('E' . $row, $inv->quantity ?? 0);
            $sheet->setCellValue('F' . $row, $inv->reserved_quantity ?? 0);
            $sheet->setCellValue('G' . $row, $inv->available_quantity ?? 0);
            $sheet->setCellValue('H' . $row, $inv->received_date?->format('Y-m-d') ?? '');
            $sheet->setCellValue('I' . $row, $inv->company_code ?? '');
            $row++;
        }

        $fileName = 'Dropship-Inventory-' . now()->format('Y-m-d') . '.xlsx';
        $filePath = storage_path('app/temp/' . $fileName);
        @mkdir(dirname($filePath), 0755, true);
        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
        $writer->save($filePath);
        $spreadsheet->disconnectWorksheets();

        return response()->download($filePath, $fileName)->deleteFileAfterSend(true);
    }

    public function inventory(Request $request)
    {
        $activeCompany = session('active_company');

        $inventory = Inventory::whereHas('product', fn ($q) => $q->where('status', 'dropship')->where('company_code', $activeCompany))
            ->with('product.vendor', 'warehouse')
            ->when($request->search, fn ($q, $v) => $q->whereHas('product', fn ($q2) => $q2->where('name', 'like', "%{$v}%")->orWhere('sku', 'like', "%{$v}%")))
            ->when($request->vendor_id, fn ($q, $v) => $q->whereHas('product', fn ($q2) => $q2->where('vendor_id', $v)))
            ->when($request->warehouse_id, fn ($q, $v) => $q->where('warehouse_id', $v))
            ->when($request->stock_status, function ($q, $v) {
                if ($v === 'in_stock') {
                    return $q->where('available_quantity', '>', 0);
                }
                if ($v === 'out_of_stock') {
                    return $q->where('available_quantity', '<=', 0);
                }
            })
            ->latest()
            ->paginate(30)
            ->withQueryString();

        $vendors = Vendor::whereHas('products', fn ($q) => $q->where('status', 'dropship')->where('company_code', $activeCompany))
            ->orderBy('company_name')->get();
        $warehouses = Warehouse::active()->orderBy('name')->get();

        return view('hod.dropship.inventory', compact('inventory', 'vendors', 'warehouses'));
    }
}
