<?php

namespace App\Http\Controllers;

use App\Models\{Product, Inventory, Vendor, InventoryLog};
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\IOFactory;

class DropshipController extends Controller
{
    public function index()
    {
        return view('dropship.index');
    }

    public function upload(Request $request)
    {
        $request->validate([
            'dropship_file' => 'required|file|mimes:xlsx,xls,csv|max:10240',
        ]);

        $activeCompany = session('active_company');

        $file = $request->file('dropship_file');
        // $path = $file->store('temp', 'local');
        // $fullPath = storage_path('app/' . $path);

        $originalName = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        $ext = $file->getClientOriginalExtension();
        $fileName = $originalName . '_' . $activeCompany . '_' . date('Y-m-d_His') . '.' . $ext;

        $path = $file->storeAs('dropship-uploads/' . date('Y-m'), $fileName, \App\Helpers\FileStorage::disk());
        $fullPath = $file->getRealPath();

        try {
            $spreadsheet = IOFactory::load($fullPath);
            $sheet = $spreadsheet->getActiveSheet();
            $rows = $sheet->toArray();

            //@unlink($fullPath);

            $created = 0;
            $updated = 0;
            $errors = [];

            foreach ($rows as $key => $row) {
                if ($key === 0) {
                    continue;
                }

                $vendorSku = trim($row[0] ?? '');
                $productName = trim($row[1] ?? '');
                $vendorName = trim($row[2] ?? '');
                $qty = (int)($row[3] ?? 0);
                $unitPrice = (float)($row[4] ?? 0);
                $vendorPayoutPrice = (float)($row[5] ?? 0);

                if (empty($vendorSku) || empty($productName) || $qty <= 0) {
                    $errors[] = "Row " . ($key + 1) . ": Invalid data";
                    continue;
                }

                $vendor = Vendor::where('company_name', 'LIKE', "%{$vendorName}%")->first();

                if (!$vendor) {
                    $errors[] = "Row " . ($key + 1) . ": Vendor not found - " . \Str::limit($vendorName, 30);
                    continue;
                }

                $product = Product::withoutGlobalScopes()->updateOrCreate(
                    ['sku' => $vendorSku, 'company_code' => $activeCompany],
                    [
                        'name' => $productName,
                        'vendor_id' => $vendor->id,
                        'vendor_sku' => $vendorSku,
                        'vendor_payout_price' => $vendorPayoutPrice,
                        'status' => 'active',
                    ]
                );

                $inventory = Inventory::updateOrCreate(
                    ['product_id' => $product->id, 'warehouse_id' => 1, 'company_code' => $activeCompany],
                    ['quantity' => $qty]
                );

                InventoryLog::create([
                    'product_id' => $product->id,
                    'warehouse_id' => 1,
                    'type' => 'dropship_upload',
                    'qty_before' => $inventory->quantity - $qty,
                    'qty_after' => $inventory->quantity,
                    'qty_change' => $qty,
                    'remarks' => 'Dropship bulk upload',
                    'created_by' => auth()->id(),
                ]);

                $product->wasRecentlyCreated ? $created++ : $updated++;
            }

            $msg = "{$created} products created, {$updated} updated. Inventory updated.";

            // Store errors in cache (not session) to prevent logout
            if (!empty($errors)) {
                $msg .= ' ' . count($errors) . ' error(s).';
                $errorKey = 'upload_errors_' . auth()->id() . '_' . time();
                \Cache::put($errorKey, array_slice($errors, 0, 20), now()->addMinutes(10));

                return back()->with('success', $msg)->with('error_key', $errorKey);
            }

            return back()->with('success', $msg);
        } catch (\Exception $e) {
            // @unlink($fullPath);
            \App\Helpers\FileStorage::delete($path);
            return back()->with('error', 'Upload failed: ' . \Str::limit($e->getMessage(), 150));
        }
    }
}
