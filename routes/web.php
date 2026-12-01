<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Admin\AdminController;
use App\Http\Controllers\Vendor\VendorController;
use App\Http\Controllers\Sourcing\SourcingController;
use App\Http\Controllers\Logistics\LogisticsController;
use App\Http\Controllers\Cataloguing\CatalogueController;
use App\Http\Controllers\Sales\SalesController;
use App\Http\Controllers\Finance\FinanceController;
use App\Http\Controllers\Hod\HodController;
use App\Http\Controllers\Hod\DropshipController;
use Illuminate\Support\Facades\Auth;

// Auth routes — no middleware (guests can access login, forgot password etc.)
Route::prefix('auth')->name('auth.')->group(function () {
    Route::get('login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('login-password', [AuthController::class, 'loginWithPassword'])->name('login-password');
    Route::post('request-otp', [AuthController::class, 'requestOtp'])->name('request-otp');
    Route::get('verify-otp', [AuthController::class, 'showVerifyOtp'])->name('verify-otp');
    Route::post('verify-otp', [AuthController::class, 'verifyOtp'])->name('verify-otp.submit');
    Route::get('forgot-password', [AuthController::class, 'showForgotPassword'])->name('forgot-password');
    Route::post('forgot-password', [AuthController::class, 'sendResetOtp'])->name('forgot-password.send');
    Route::get('reset-password', [AuthController::class, 'showResetPassword'])->name('reset-password');
    Route::post('reset-password', [AuthController::class, 'resetPassword'])->name('reset-password.update');
    //Route::post('logout', [AuthController::class, 'logout'])->name('logout');
    Route::match(['get', 'post'], 'logout', [AuthController::class, 'logout'])->name('logout');

});




Route::get('/', fn () => redirect()->route('auth.login'));

// Default 'login' route alias — Laravel's built-in middleware expects this name
Route::redirect('/login', '/auth/login')->name('login');

Route::middleware(['auth'])->group(function () {

    Route::get('api/sku-search', [AdminController::class, 'skuSearch'])->name('api.sku-search');

    // Change password (any logged-in user)
    Route::get('change-password', [AuthController::class, 'showChangePassword'])->name('auth.change-password');
    Route::post('change-password', [AuthController::class, 'changePassword'])->name('auth.change-password.update');

    Route::get('admin/stop-impersonating', [AdminController::class, 'stopImpersonating'])->name('admin.stop-impersonating');
    // Vendor Access — available to admin + authorized users
    Route::middleware(['user.type:internal,admin'])->group(function () {
        Route::get('admin/vendor-access', [AdminController::class, 'vendorAccess'])->name('admin.vendor-access');
        Route::get('admin/vendors/{vendor}/impersonate', [AdminController::class, 'impersonateVendor'])->name('admin.vendors.impersonate');

Route::get('admin/dashboard', [AdminController::class, 'dashboard'])->name('admin.dashboard');

        // ── Masters ──
        Route::get('admin/categories', [AdminController::class, 'categories'])->name('admin.categories');
        Route::post('admin/categories', [AdminController::class, 'storeCategory'])->name('admin.categories.store');
        Route::get('admin/sales-channels', [AdminController::class, 'salesChannels'])->name('admin.sales-channels');
        Route::post('admin/sales-channels', [AdminController::class, 'storeSalesChannel'])->name('admin.sales-channels.store');
        Route::put('admin/sales-channels/{salesChannel}', [AdminController::class, 'updateSalesChannel'])->name('admin.sales-channels.update');
        Route::get('admin/warehouses', [AdminController::class, 'warehouses'])->name('admin.warehouses');
        Route::post('admin/warehouses', [AdminController::class, 'storeWarehouse'])->name('admin.warehouses.store');


    });

    // ADMIN
    Route::prefix('admin')->name('admin.')->middleware('user.type:admin')->group(function () {

        Route::post('users/{user}/reset-password', [AdminController::class, 'resetUserPassword'])->name('users.reset-password');

        // ── User Management ──
        Route::get('users', [AdminController::class, 'users'])->name('users');
        Route::get('users/create', [AdminController::class, 'createUser'])->name('users.create');
        Route::get('users/export', [AdminController::class, 'exportUsers'])->name('users.export');
        Route::post('users', [AdminController::class, 'storeUser'])->name('users.store');
        Route::post('users/bulk-action', [AdminController::class, 'bulkUserAction'])->name('users.bulk-action');
        Route::get('users/{user}', [AdminController::class, 'showUser'])->name('users.show');
        Route::get('users/{user}/edit', [AdminController::class, 'editUser'])->name('users.edit');
        Route::put('users/{user}', [AdminController::class, 'updateUser'])->name('users.update');
        Route::post('users/{user}/status/{status}', [AdminController::class, 'toggleUserStatus'])->name('users.toggle-status');
        Route::delete('users/{user}', [AdminController::class, 'deleteUser'])->name('users.delete');
        Route::post('users/{userId}/restore', [AdminController::class, 'restoreUser'])->name('users.restore');
        Route::delete('users/{userId}/force-delete', [AdminController::class, 'forceDeleteUser'])->name('users.force-delete');

        // ── User Permissions (NEW) ──
        Route::get('users/{user}/permissions', [AdminController::class, 'manageUserPermissions'])->name('users.permissions');
        Route::put('users/{user}/permissions', [AdminController::class, 'updateUserPermissions'])->name('users.permissions.update');

        // ── Vendors ──
        Route::get('vendors/pending', [AdminController::class, 'pendingVendors'])->name('vendors.pending');
        Route::get('vendors/{vendor}', [AdminController::class, 'showVendor'])->name('vendors.show');
        Route::post('vendors/{vendor}/approve', [AdminController::class, 'approveVendor'])->name('vendors.approve');
        Route::post('vendors/{vendor}/waive-membership', [AdminController::class, 'waiveMembership'])->name('vendors.waive-membership');

        // ── Roles & Permissions ──
        Route::get('roles', [AdminController::class, 'roles'])->name('roles');
        Route::post('roles', [AdminController::class, 'storeRole'])->name('roles.store');
        Route::get('roles/{role}/edit', [AdminController::class, 'editRole'])->name('roles.edit');
        Route::put('roles/{role}', [AdminController::class, 'updateRole'])->name('roles.update');
        Route::delete('roles/{role}', [AdminController::class, 'deleteRole'])->name('roles.delete');


        // ── System ──
        Route::post('live-sheets/{liveSheet}/unlock', [AdminController::class, 'unlockLiveSheet'])->name('live-sheets.unlock');
        Route::get('activity-log', [AdminController::class, 'activityLog'])->name('activity-log');

        // ── User Profile ──
        Route::get('profile', [AdminController::class, 'profile'])->name('profile');
        Route::get('profile/edit', [AdminController::class, 'editProfile'])->name('profile.edit');
        Route::put('profile', [AdminController::class, 'updateProfile'])->name('profile.update');


        //Route::get('vendor-access', [AdminController::class, 'vendorAccess'])->name('vendor-access');
        //Route::get('vendors/{vendor}/impersonate', [AdminController::class, 'impersonateVendor'])->name('vendors.impersonate');

    });

    // VENDOR (External)
    Route::prefix('vendor')->name('vendor.')->middleware('user.type:external,internal,admin')->group(function () {
        // Always accessible (before KYC approval)
        Route::get('dashboard', [VendorController::class, 'dashboard'])->name('dashboard');
        Route::get('kyc', [VendorController::class, 'kycForm'])->name('kyc');
        Route::post('kyc', [VendorController::class, 'submitKyc'])->name('kyc.submit');
        Route::get('contract/download', [VendorController::class, 'downloadContract'])->name('contract.download');

        // Protected — requires KYC approval
        Route::middleware('vendor.kyc.approved')->group(function () {
            Route::get('offer-sheets', [VendorController::class, 'offerSheets'])->name('offer-sheets');
            Route::get('offer-sheets/template', [VendorController::class, 'downloadOfferSheetTemplate'])->name('offer-sheets.template');
            Route::get('offer-sheets/create', [VendorController::class, 'createOfferSheet'])->name('offer-sheets.create');
            Route::post('offer-sheets', [VendorController::class, 'storeOfferSheet'])->name('offer-sheets.store');
            Route::get('offer-sheets/{offerSheet}', [VendorController::class, 'showOfferSheet'])->name('offer-sheets.show');
            Route::get('offer-sheets/{offerSheet}/download', [VendorController::class, 'downloadOfferSheet'])->name('offer-sheets.download');
            Route::post('offer-sheet/upload-image', [VendorController::class, 'uploadImage'])->name('offer-sheet.upload-image');
            Route::get('consignments', [VendorController::class, 'consignments'])->name('consignments');
            Route::post('consignments/{consignment}/inspection', [VendorController::class, 'uploadInspection'])->name('inspections.upload');
            // Route::post('consignments/{consignment}/commercial-invoice', [VendorController::class, 'uploadCommercialInvoice'])->name('commercial-invoices.upload');

            Route::post('consignments/{consignment}/commercial-invoice', [VendorController::class, 'uploadCommercialInvoice'])->name('commercial-invoices.upload');
            Route::post('consignments/{consignment}/packing-list', [VendorController::class, 'uploadPackingList'])->name('packing-list.upload');

            Route::post('consignments/{consignment}/shipping-bill', [VendorController::class, 'uploadShippingBill'])->name('shipping-bill.upload');
            Route::post('consignments/{consignment}/measurement', [VendorController::class, 'uploadMeasurement'])->name('measurement.upload');
            Route::post('consignments/{consignment}/hbl', [VendorController::class, 'uploadHbl'])->name('hbl.upload');
            Route::post('consignments/{consignment}/other-doc', [VendorController::class, 'uploadOtherDoc'])->name('other-doc.upload');

            Route::get('inspections', [VendorController::class, 'inspectionReports'])->name('inspections.index');
            Route::get('live-sheets', [VendorController::class, 'liveSheets'])->name('live-sheets');
            Route::get('live-sheets/blank-template', [VendorController::class, 'downloadLiveSheetBlankTemplate'])->name('live-sheets.blank-template');
            Route::get('live-sheets/{liveSheet}/edit', [VendorController::class, 'editLiveSheet'])->name('live-sheets.edit');
            Route::get('live-sheets/{liveSheet}/history', [VendorController::class, 'liveSheetHistory'])->name('live-sheets.history');
            Route::get('live-sheets/{liveSheet}/download', [VendorController::class, 'downloadLiveSheetTemplate'])->name('live-sheets.download');
            Route::post('live-sheets/{liveSheet}/upload', [VendorController::class, 'uploadLiveSheet'])->name('live-sheets.upload');
            Route::post('live-sheets/{liveSheet}', [VendorController::class, 'submitLiveSheet'])->name('live-sheets.submit');
            Route::post('live-sheets/{liveSheet}/create-consignment', [VendorController::class, 'createConsignment'])->name('live-sheets.create-consignment');
            Route::post('live-sheets/{liveSheet}/dates', [VendorController::class, 'saveLiveSheetDates'])->name('vendor.live-sheets.dates');
            Route::get('sales', [VendorController::class, 'salesReport'])->name('sales');
            Route::get('chargebacks', [VendorController::class, 'chargebacks'])->name('chargebacks');
            Route::get('grn', [VendorController::class, 'grn'])->name('grn');
            Route::get('grn/{grn}', [VendorController::class, 'showGrn'])->name('grn.show');
            Route::get('rate-card', [VendorController::class, 'rateCard'])->name('rate-card');
            Route::get('inventory', [VendorController::class, 'inventory'])->name('inventory');
            Route::get('payouts', [VendorController::class, 'payouts'])->name('payouts');
            Route::get('payouts/{payout}', [VendorController::class, 'showPayout'])->name('payouts.show');
            Route::post('payouts/{payout}/invoice', [VendorController::class, 'uploadInvoice'])->name('payouts.invoice');

            Route::post('offer-sheets/{offerSheet}/update-items', [VendorController::class, 'updateOfferSheetItems'])->name('offer-sheets.update-items');
            Route::get('payouts/{payout}/download', [VendorController::class, 'downloadPayout'])->name('payouts.download');

            Route::get('dashboard/sales-chart', [VendorController::class, 'salesChartData'])->name('dashboard.sales-chart');

            Route::get('best-selling/download', [VendorController::class, 'downloadBestSelling'])->name('best-selling.download');

        });
    });

    // SOURCING
    Route::prefix('sourcing')->name('sourcing.')->middleware('user.type:internal,admin', 'department:sourcing')->group(function () {
        Route::get('dashboard', [SourcingController::class, 'dashboard'])->name('dashboard');
        Route::get('vendors', [SourcingController::class, 'vendors'])->name('vendors');
        Route::get('vendors/create', [SourcingController::class, 'createVendor'])->name('vendors.create');
       
        Route::get('vendors/{vendor}/edit', [SourcingController::class, 'editVendor'])->name('vendors.edit');
        Route::put('vendors/{vendor}', [SourcingController::class, 'updateVendor'])->name('vendors.update');

        Route::get('vendors/{vendor}', [SourcingController::class, 'showVendor'])->name('vendors.show');
        Route::post('vendors', [SourcingController::class, 'storeVendor'])->name('vendors.store');

        // Step 1: Offer Sheet — Review & Select Products
        Route::get('offer-sheets', [SourcingController::class, 'offerSheets'])->name('offer-sheets');
        Route::get('offer-sheets/{offerSheet}/review', [SourcingController::class, 'reviewOfferSheet'])->name('offer-sheets.review');
        Route::post('offer-sheets/{offerSheet}/select', [SourcingController::class, 'selectProducts'])->name('offer-sheets.select');

        // Step 2: Create Live Sheet (from selected offer sheet)
        Route::post('offer-sheets/{offerSheet}/create-live-sheet', [SourcingController::class, 'createLiveSheet'])->name('offer-sheets.create-live-sheet');

        // Step 3: Live Sheet — Review, Approve & Lock
        Route::get('live-sheets', [SourcingController::class, 'liveSheets'])->name('live-sheets');
        Route::get('live-sheets/{liveSheet}', [SourcingController::class, 'showLiveSheet'])->name('live-sheets.show');
        Route::post('live-sheets/{liveSheet}/approve', [SourcingController::class, 'approveLiveSheet'])->name('live-sheets.approve');
        Route::post('live-sheets/{liveSheet}/update-sourcing', [SourcingController::class, 'updateSourcingFields'])->name('live-sheets.update-sourcing');
        Route::get('live-sheets/{liveSheet}/history', [SourcingController::class, 'liveSheetHistory'])->name('live-sheets.history');

        Route::get('live-sheets/{liveSheet}/barcode/download', [SourcingController::class, 'downloadBarcodes'])->name('live-sheets.barcode.download');
        Route::post('live-sheets/{liveSheet}/barcode/upload', [SourcingController::class, 'uploadBarcodes'])->name('live-sheets.barcode.upload');

        // Step 4: Create Consignment (from approved live sheet)
        Route::post('live-sheets/{liveSheet}/create-consignment', [SourcingController::class, 'createConsignment'])->name('live-sheets.create-consignment');

        // Consignments
        Route::get('consignments', [SourcingController::class, 'consignments'])->name('consignments');
        Route::get('consignments/{consignment}', [SourcingController::class, 'showConsignment'])->name('consignments.show');

        // Quality Inspections
        Route::get('inspections', [SourcingController::class, 'inspections'])->name('inspections');
        Route::get('inspections/{consignment}/upload', [SourcingController::class, 'uploadInspection'])->name('inspections.upload');
        Route::post('inspections/{consignment}', [SourcingController::class, 'storeInspection'])->name('inspections.store');
        Route::get('inspections/{inspection}', [SourcingController::class, 'showInspection'])->name('inspections.show');
        Route::delete('inspections/{inspection}', [SourcingController::class, 'deleteInspection'])->name('inspections.delete');

        // Chargebacks
        Route::get('chargebacks', [SourcingController::class, 'pendingChargebacks'])->name('chargebacks');
        Route::post('chargebacks/{chargeback}/confirm', [SourcingController::class, 'confirmChargeback'])->name('chargebacks.confirm');

        Route::get('offer-sheets/{offerSheet}/download', [SourcingController::class, 'downloadOfferSheet'])->name('offer-sheets.download');
        Route::get('live-sheets/{liveSheet}/download', [SourcingController::class, 'downloadLiveSheet'])->name('live-sheets.download');
        Route::post('live-sheets/{liveSheet}/update-items', [SourcingController::class, 'updateLiveSheetItems'])->name('live-sheets.update-items');

        // Delete offer sheet + items
        Route::delete('offer-sheets/{offerSheet}', [SourcingController::class, 'deleteOfferSheet'])->name('offer-sheets.delete');
        Route::delete('offer-sheets/{offerSheet}/item/{item}', [SourcingController::class, 'deleteOfferSheetItem'])->name('offer-sheets.item.delete');

        // Delete live sheet + items
        Route::delete('live-sheets/{liveSheet}', [SourcingController::class, 'deleteLiveSheet'])->name('live-sheets.delete');
        Route::delete('live-sheets/{liveSheet}/item/{item}', [SourcingController::class, 'deleteLiveSheetItem'])->name('live-sheets.item.delete');


    });
    // LOGISTICS
    Route::prefix('logistics')->name('logistics.')->middleware('user.type:internal,admin,external', 'module:logistics')
        ->group(function () {
            Route::get('dashboard', [LogisticsController::class, 'dashboard'])->name('dashboard');
            Route::get('container-planning', [LogisticsController::class, 'containerPlanning'])->name('container-planning');

            Route::get('container-planning/download-livesheet/{consignment}', [LogisticsController::class, 'downloadLiveSheet'])->name('container-planning.download-livesheet');

            Route::post('shipments/create', [LogisticsController::class, 'createShipment'])->name('shipments.create');
            Route::get('shipments', [LogisticsController::class, 'shipments'])->name('shipments');
            Route::get('shipments/{shipment}', [LogisticsController::class, 'showShipment'])->name('shipments.show');
            Route::post('shipments/{shipment}/lock', [LogisticsController::class, 'lockShipment'])->name('shipments.lock');
            Route::post('shipments/{shipment}/logistics', [LogisticsController::class, 'saveLogistics'])->name('shipments.logistics');
            Route::post('shipments/{shipment}/entry-summary', [LogisticsController::class, 'uploadEntrySummary'])->name('shipments.entry-summary');
            Route::post('shipments/{shipment}/update-status', [LogisticsController::class, 'updateShipmentStatus'])->name('shipments.update-status');
            Route::post('shipments/{shipment}/update-pallets', [LogisticsController::class, 'updatePallets'])->name('shipments.update-pallets');
            Route::post('shipments/{shipment}/change-status', [LogisticsController::class, 'changeShipmentStatus'])->name('shipments.change-status');

            Route::get('warehouse-pallets', [LogisticsController::class, 'warehousePallets'])->name('warehouse-pallets');
            Route::post('warehouse-pallets', [LogisticsController::class, 'storeWarehousePallet'])->name('warehouse-pallets.store');

            // Route::get('grn', [LogisticsController::class, 'grnList'])->name('grn');

            Route::get('grn', [LogisticsController::class, 'grnList'])->middleware('permission:logistics.grn.view')->name('grn');

            Route::get('grn/{grn}/show', [LogisticsController::class, 'showGrn'])->name('grn.show');
            Route::get('grn/{grn}/download', [LogisticsController::class, 'downloadGrn'])->name('grn.download');
            Route::get('grn/{shipment}/upload', [LogisticsController::class, 'uploadGrn'])->name('grn.upload');
            Route::post('grn/{shipment}', [LogisticsController::class, 'storeGrn'])->name('grn.store');
            Route::get('asn/{asn}/download', [LogisticsController::class, 'downloadAsn'])->name('asn.download');
            Route::get('inventory', [LogisticsController::class, 'inventory'])->name('inventory');
            Route::get('inventory/download', [LogisticsController::class, 'downloadInventory'])->name('inventory.download');
            Route::get('inventory/ageing', [LogisticsController::class, 'inventoryAgeing'])->name('inventory.ageing');
            Route::get('inventory/allocation', [LogisticsController::class, 'warehouseAllocation'])->name('inventory.allocation');
            Route::post('inventory/transfer', [LogisticsController::class, 'transferInventory'])->name('inventory.transfer');
            Route::get('inventory/transfer-template', [LogisticsController::class, 'downloadTransferTemplate'])->name('inventory.transfer-template');
            Route::get('warehouse-charges', [LogisticsController::class, 'warehouseCharges'])->name('warehouse-charges');
            Route::get('warehouse-charges/vendor-allocation', [LogisticsController::class, 'vendorChargeAllocation'])->name('warehouse-charges.vendor-allocation');
            Route::post('warehouse-charges/{charge}/receipt', [LogisticsController::class, 'uploadChargeReceipt'])->name('warehouse-charges.receipt');
            Route::post('warehouse-charges/calculate', [LogisticsController::class, 'calculateCharges'])->name('warehouse-charges.calculate');
            Route::post('warehouse-charges/bulk-calculate', [LogisticsController::class, 'bulkCalculateCharges'])->name('warehouse-charges.bulk-calculate');
            Route::post('warehouse-charges/run', [LogisticsController::class, 'runMonthlyCharges'])->name('warehouse-charges.run');
            Route::post('warehouse-charges/{charge}/invoice', [LogisticsController::class, 'uploadWarehouseInvoice'])->name('warehouse-charges.invoice');
            Route::post('warehouse-charges/{charge}/approve', [LogisticsController::class, 'approveCharge'])->name('warehouse-charges.approve');
            Route::get('warehouse-charges/variance', [LogisticsController::class, 'varianceReport'])->name('warehouse-charges.variance');
            Route::get('warehouse-charges/download', [LogisticsController::class, 'downloadChargesReport'])->name('warehouse-charges.download');
            Route::get('vendor-rate-cards', [LogisticsController::class, 'vendorRateCards'])->name('vendor-rate-cards');
            Route::post('vendor-rate-cards', [LogisticsController::class, 'storeVendorRateCard'])->name('vendor-rate-cards.store');
            Route::put('vendor-rate-cards/{vendorRateCard}', [LogisticsController::class, 'updateVendorRateCard'])->name('vendor-rate-cards.update');
            Route::get('rate-cards', [LogisticsController::class, 'rateCards'])->name('rate-cards');
            Route::put('rate-cards/{warehouse}', [LogisticsController::class, 'updateRateCard'])->name('rate-cards.update');

            // Warehouse Rate Cards (company-level)
            Route::get('warehouse-rate-cards', [LogisticsController::class, 'warehouseRateCards'])->name('warehouse-rate-cards');
            Route::post('warehouse-rate-cards', [LogisticsController::class, 'storeWarehouseRateCard'])->name('warehouse-rate-cards.store');
            Route::post('warehouse-rate-cards/{warehouseRateCard}/submit', [LogisticsController::class, 'submitWarehouseRateCard'])->name('warehouse-rate-cards.submit');
            Route::post('warehouse-rate-cards/{warehouseRateCard}/approve', [LogisticsController::class, 'approveWarehouseRateCard'])->name('warehouse-rate-cards.approve');

            // Warehouse Monthly Charges (calculation + invoice + variance)
            Route::get('warehouse-monthly-charges', [LogisticsController::class, 'warehouseMonthlyCharges'])->name('warehouse-monthly-charges');
            Route::post('warehouse-monthly-charges/run', [LogisticsController::class, 'runWarehouseCharges'])->name('warehouse-monthly-charges.run');
            Route::post('warehouse-monthly-charges/{warehouseMonthlyCharge}/invoice', [LogisticsController::class, 'enterWarehouseInvoice'])->name('warehouse-monthly-charges.invoice');
            Route::post('warehouse-monthly-charges/{warehouseMonthlyCharge}/explanations', [LogisticsController::class, 'saveVarianceExplanations'])->name('warehouse-monthly-charges.explanations');
            Route::post('warehouse-monthly-charges/{warehouseMonthlyCharge}/approve', [LogisticsController::class, 'approveWarehouseCharge'])->name('warehouse-monthly-charges.approve');
            Route::post('grn/{grn}/adjust', [LogisticsController::class, 'adjustGrnQty'])->name('grn.adjust');

            Route::post('container-planning/{consignment}/remarks', [LogisticsController::class, 'updateConsignmentRemarks'])->name('container-planning.remarks');
            Route::post('shipments/{shipment}/cancel', [LogisticsController::class, 'cancelShipment'])->name('shipments.cancel');

            Route::post('consignments/update-values', [LogisticsController::class, 'bulkUpdateConsignmentValues'])->name('consignments.update-values');

        });


    // CATALOGUING
    Route::prefix('cataloguing')->name('cataloguing.')->middleware('user.type:internal,admin', 'department:cataloguing')->group(function () {
        Route::get('dashboard', [CatalogueController::class, 'dashboard'])->name('dashboard');
        Route::get('pricing-sheets', [CatalogueController::class, 'pricingSheets'])->name('pricing-sheets');
        Route::get('pricing-sheets/download', [CatalogueController::class, 'downloadPricingSheet'])->name('pricing-sheets.download');
        Route::post('catalogue/upload', [CatalogueController::class, 'uploadCatalogue'])->name('catalogue.upload');
        Route::get('listing-panel', [CatalogueController::class, 'listingPanel'])->name('listing-panel');
        Route::get('listing-panel/download-template', [CatalogueController::class, 'downloadListingTemplate'])->name('listing-panel.download-template');
        Route::post('listing-panel/upload', [CatalogueController::class, 'uploadListings'])->name('listing-panel.upload');
        Route::post('listings/update', [CatalogueController::class, 'updateListings'])->name('listings.update');

        Route::get('sku-dashboard', [CatalogueController::class, 'skuDashboard'])->name('sku-dashboard');
    });


    // SALES

    Route::prefix('sales')->name('sales.')->middleware('user.type:internal,admin', 'department:sales')->group(function () {
                Route::get('upload-errors/download', [SalesController::class, 'downloadUploadErrors'])->name('upload-errors.download');
        Route::get('dashboard', [SalesController::class, 'dashboard'])->name('dashboard');
        Route::get('orders', [SalesController::class, 'orders'])->name('orders');
        Route::get('orders/download', [SalesController::class, 'downloadOrders'])->name('orders.download');
        Route::get('orders/{order}', [SalesController::class, 'showOrder'])->name('orders.show');
        Route::get('upload', [SalesController::class, 'uploadSales'])->name('upload');
        Route::post('upload', [SalesController::class, 'storeSales'])->name('upload.store');
        Route::post('upload/manual', [SalesController::class, 'storeManualOrders'])->name('upload.manual');
        Route::get('upload/template', [SalesController::class, 'downloadTemplate'])->name('upload.template');
        Route::get('to-be-shipped', [SalesController::class, 'toBeShipped'])->name('to-be-shipped');
        Route::post('to-be-shipped/{order}/update', [SalesController::class, 'updateShipping'])->name('to-be-shipped.update');
        Route::get('order-management', [SalesController::class, 'orderManagement'])->name('order-management');
        Route::post('order-management/{order}/update-costs', [SalesController::class, 'updateCosts'])->name('order-management.update-costs');
        Route::get('order-management', [SalesController::class, 'orderManagement'])->name('order-management');
        Route::post('order-management/{order}/update', [SalesController::class, 'updateOrderManagement'])->name('order-management.update');
        Route::post('orders/{order}/tracking', [SalesController::class, 'storeTracking'])->name('orders.tracking.store');
        Route::post('orders/{order}/cancel', [SalesController::class, 'cancelOrder'])->name('orders.cancel');
        Route::post('orders/{order}/status', [SalesController::class, 'updateOrderStatus'])->name('orders.status.update');

        Route::get('download-template', [SalesController::class, 'downloadTemplate'])->name('download-template');
        Route::post('orders/{order}/update-tracking', [SalesController::class, 'updateTracking'])->name('orders.update-tracking');
        Route::post('orders/bulk-tracking', [SalesController::class, 'bulkUpdateTracking'])->name('orders.bulk-tracking');

        // Order Returns
        Route::get('returns', [SalesController::class, 'returns'])->name('returns');
        Route::get('returns/create', [SalesController::class, 'createReturn'])->name('returns.create');
        Route::post('returns', [SalesController::class, 'storeReturn'])->name('returns.store');
       
        Route::get('returns/download', [SalesController::class, 'downloadReturns'])->name('returns.download');
         Route::get('returns/{orderReturn}', [SalesController::class, 'showReturn'])->name('returns.show');
        Route::post('returns/{orderReturn}/update-status', [SalesController::class, 'updateReturnStatus'])->name('returns.update-status');
        Route::post('returns/{orderReturn}/restock', [SalesController::class, 'restockReturn'])->name('returns.restock');
        Route::delete('orders/{order}', [SalesController::class, 'deleteOrder'])->name('orders.delete');

        Route::get('download-to-be-shipped', [SalesController::class, 'downloadToBeShipped'])->name('download-to-be-shipped');
        Route::get('download-store-pickup', [SalesController::class, 'downloadStorePickup'])->name('download-store-pickup');

        Route::post('orders/upload-to-be-shipped-csv', [SalesController::class, 'uploadToBeShippedCsv'])->name('orders.upload-to-be-shipped-csv');
        Route::post('orders/upload-store-pickup-csv', [SalesController::class, 'uploadStorePickupCsv'])->name('orders.upload-store-pickup-csv');



        Route::post('amazon/pull', [SalesController::class, 'pullAmazonOrders'])->name('amazon.pull');


    });



    // FINANCE
    Route::prefix('finance')->name('finance.')->middleware('user.type:internal,admin', 'department:finance')->group(function () {
        Route::get('dashboard', [FinanceController::class, 'dashboard'])->name('dashboard');
        Route::get('kyc', [FinanceController::class, 'pendingKyc'])->name('kyc');
        Route::post('kyc/{vendor}/approve', [FinanceController::class, 'approveKyc'])->name('kyc.approve');
        Route::post('kyc/{vendor}/reject', [FinanceController::class, 'rejectKyc'])->name('kyc.reject');
        Route::get('receivables', [FinanceController::class, 'receivables'])->name('receivables');
        Route::get('receivables/download', [FinanceController::class, 'downloadReceivablesTemplate'])->name('receivables.download');
        Route::post('receivables/{receivable}/deductions', [FinanceController::class, 'updateDeductions'])->name('receivables.deductions');
        Route::post('receivables/{receivable}/payment', [FinanceController::class, 'recordPayment'])->name('receivables.payment');
        Route::get('chargebacks', [FinanceController::class, 'chargebacks'])->name('chargebacks');

        Route::post('orders/{orderNumber}/chargeback', [FinanceController::class, 'raiseChargeback'])->name('orders.chargeback');
        //        Route::post('orders/{order}/chargeback', [FinanceController::class, 'raiseChargeback'])->name('chargebacks.raise');
        Route::get('payouts', [FinanceController::class, 'payouts'])->name('payouts');
        Route::get('payouts/{payout}', [FinanceController::class, 'showPayout'])->name('payouts.show');
        Route::post('payouts/calculate', [FinanceController::class, 'calculatePayout'])->name('payouts.calculate');
        Route::post('payouts/{payout}/process', [FinanceController::class, 'processPayment'])->name('payouts.process');
        Route::get('payouts/{payout}/advice', [FinanceController::class, 'downloadPaymentAdvice'])->name('payouts.advice');
        Route::post('payouts/{payout}/invoice', [FinanceController::class, 'uploadVendorInvoice'])->name('payouts.invoice');
        Route::get('pricing-review', [FinanceController::class, 'pricingReview'])->name('pricing-review');
        Route::post('pricing/{asn}/approve', [FinanceController::class, 'approvePricing'])->name('pricing.approve');

        // Vendor Rate Cards & Charges
        Route::get('vendor-rate-cards', [FinanceController::class, 'vendorRateCards'])->name('vendor-rate-cards');
        Route::post('vendor-rate-cards', [FinanceController::class, 'storeVendorRateCard'])->name('vendor-rate-cards.store');
        Route::post('vendor-rate-cards/{vendorRateCard}/submit', [FinanceController::class, 'submitVendorRateCard'])->name('vendor-rate-cards.submit');
        Route::post('vendor-rate-cards/{vendorRateCard}/approve', [FinanceController::class, 'approveVendorRateCard'])->name('vendor-rate-cards.approve');
        Route::get('vendor-charges', [FinanceController::class, 'vendorCharges'])->name('vendor-charges');
        Route::post('vendor-charges/run', [FinanceController::class, 'runVendorCharges'])->name('vendor-charges.run');
        Route::post('vendor-charges/{vendorMonthlyCharge}/approve', [FinanceController::class, 'approveVendorCharge'])->name('vendor-charges.approve');
        Route::get('vendor-charges/statement/{vendor}', [FinanceController::class, 'vendorStatement'])->name('vendor-charges.statement');
        Route::get('vendor-charges/download', [FinanceController::class, 'downloadVendorCharges'])->name('vendor-charges.download');
        Route::post('pricing/{asn}/approve', [FinanceController::class, 'approvePricing'])->name('pricing.approve');


        // Live Sheets — SAP Code Update
        Route::get('live-sheets', [FinanceController::class, 'liveSheets'])->name('live-sheets');
        Route::get('live-sheets/{liveSheet}', [FinanceController::class, 'showLiveSheet'])->name('live-sheets.show');
        Route::post('live-sheets/{liveSheet}/sap', [FinanceController::class, 'updateSapCodes'])->name('live-sheets.sap');
        // Route::post('live-sheets/{liveSheet}/commission',   [FinanceController::class, 'updateCommission'])->name('live-sheets.commission.update');

        Route::post('live-sheets/{liveSheet}/commission', [FinanceController::class, 'storeCommissionRevision'])->name('live-sheets.commission.store');
        Route::delete('commission-revision/{revision}', [FinanceController::class, 'deleteCommissionRevision'])->name('commission-revision.delete');

        // NEW — Download pre-filled SAP Excel template
        Route::get('live-sheets/{liveSheet}/sap-download', [FinanceController::class, 'downloadSapTemplate'])
            ->name('live-sheets.sap-download');   // → finance.live-sheets.sap-download

        // NEW — Upload filled SAP Excel and apply codes
        Route::post('live-sheets/{liveSheet}/sap-upload', [FinanceController::class, 'uploadSapCodes'])
            ->name('live-sheets.sap-upload');     // → finance.live-sheets.sap-upload


        Route::post('live-sheets/{liveSheet}/wsp', [FinanceController::class, 'storeWspRevision'])->name('live-sheets.wsp.store');
        Route::delete('wsp-revision/{revision}', [FinanceController::class, 'deleteWspRevision'])->name('wsp-revision.delete');

        Route::get('payouts/{payout}/download', [FinanceController::class, 'downloadPayout'])->name('payouts.download');

        Route::post('payouts/{payout}/payment', [FinanceController::class, 'recordPayoutPayment'])->name('payouts.payment');
        Route::delete('payout-payment/{payment}', [FinanceController::class, 'deletePayoutPayment'])->name('payout-payment.delete');

        Route::post('vendor-charges/{charge}/supersede', [FinanceController::class, 'supersedeCharge'])->name('vendor-charges.supersede');
        Route::post('vendor-charges/{charge}/restore', [FinanceController::class, 'restoreCharge'])->name('vendor-charges.restore');

        // Warehouse Charge Adjustments

        // Warehouse Charge Adjustments
        Route::post('payouts/{payout}/warehouse-adjustment', [FinanceController::class, 'storeWarehouseAdjustment'])
            ->name('payouts.warehouse-adjustment');

        Route::delete('payout-warehouse-adjustment/{adjustment}', [FinanceController::class, 'deleteWarehouseAdjustment'])
            ->name('payout-warehouse-adjustment.delete');
        // Route::post('payouts/{payout}/warehouse-adjustment', [FinanceController::class, 'storeWarehouseAdjustment'])
        //     ->name('finance.payouts.warehouse-adjustment');

        // Route::delete('payout-warehouse-adjustment/{adjustment}', [FinanceController::class, 'deleteWarehouseAdjustment'])
        //     ->name('finance.payout-warehouse-adjustment.delete');

    });


    // HOD / MANAGEMENT
    Route::prefix('hod')->name('hod.')->middleware('user.type:internal,admin', 'department:hod')->group(function () {
        Route::get('dashboard', [HodController::class, 'dashboard'])->name('dashboard');
        Route::get('asn', [HodController::class, 'asnList'])->name('asn-list');
        Route::get('pricing/{asn}/prepare', [HodController::class, 'preparePricing'])->name('pricing.prepare');
        Route::get('pricing/{asn}/status', [HodController::class, 'pricingStatus'])->name('pricing.status');
        Route::get('pricing/{asn}/download', [HodController::class, 'downloadPricing'])->name('pricing.download');
        Route::get('pricing/{asn}/pricing-input-template', [HodController::class, 'downloadPricingInputTemplate'])->name('pricing.pricing-input-template');

        Route::post('pricing/{asn}/finalize', [HodController::class, 'finalizePricing'])->name('pricing.finalize');
        Route::post('pricing/{asn}/pricing-input-upload', [HodController::class, 'uploadPricingInput'])->name('pricing.pricing-input-upload');
        Route::post('pricing/{asn}/update-channel-factor', [HodController::class, 'updateChannelFactor'])->name('pricing.update-channel-factor');

        Route::post('pricing/{asn}', [HodController::class, 'storePricing'])->name('pricing.store');

        // Dropship
        Route::get('dropship', [DropshipController::class, 'index'])->name('dropship');
        Route::post('dropship/upload-products', [DropshipController::class, 'uploadProducts'])->name('dropship.upload.products');
        Route::post('dropship/update-inventory', [DropshipController::class, 'updateInventory'])->name('dropship.update.inventory');
        Route::get('dropship/template/products', [DropshipController::class, 'downloadProductTemplate'])->name('dropship.template.products');
        Route::get('dropship/template/inventory', [DropshipController::class, 'downloadInventoryTemplate'])->name('dropship.template.inventory');
        Route::get('dropship/download/products', [DropshipController::class, 'downloadProducts'])->name('dropship.download.products');
        Route::get('dropship/download/inventory', [DropshipController::class, 'downloadInventory'])->name('dropship.download.inventory');
    });

    // NOTIFICATIONS
    Route::get('notifications', fn () => view('components.notifications', ['notifications' => auth()->user()->unreadNotifications()->take(50)->get()]))->name('notifications');
    Route::post('notifications/{id}/read', fn ($id) => tap(back(), fn () => auth()->user()->notifications()->where('id', $id)->update(['read_at' => now()])))->name('notifications.read');
    Route::post('notifications/mark-all-read', fn () => tap(back(), fn () => auth()->user()->unreadNotifications->markAsRead()))->name('notifications.mark-all-read');
});
