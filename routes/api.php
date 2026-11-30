<?php

use App\Http\Controllers\AkilSecurity\CatalogCategoryController;
use App\Http\Controllers\AkilSecurity\CatalogController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BusinessSourceController;
use App\Http\Controllers\ChatGpt\ReadOnlyController as ChatGptReadOnlyController;
use App\Http\Controllers\CityController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DeliveryServiceController;
use App\Http\Controllers\EmxShipmentController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\MenuController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrderItemController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PaymentModeController;
use App\Http\Controllers\ProductCategoryController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\TemplateController;
use App\Http\Controllers\WhatsappClientController;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    Log::channel('health')->info('Backend is working');
    return "Backend is working";
});

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

Route::get('/top-menu', [MenuController::class, 'getTopmenu']);
Route::get('/side-menu', [MenuController::class, 'getSidemenu']);

Route::post('/login', [AuthController::class, 'login']);
Route::get('/me', [AuthController::class, 'me'])->middleware('auth:sanctum');
Route::get('/logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');
Route::post('/generate_otp/{useId}', [AuthController::class, 'generateOTP']);
Route::post('/check_otp/{otp}', [AuthController::class, 'checkOTP']);

Route::apiResource('products', ProductController::class);
Route::get('product-list', [ProductController::class, "dropDown"]);
Route::post('products-update', [ProductController::class, "updateProduct"]);

Route::apiResource('business-sources', BusinessSourceController::class);
Route::get('business-source-list', [BusinessSourceController::class, "dropDown"]);

Route::apiResource('payments', PaymentController::class);
Route::get('payment-list', [PaymentController::class, "dropDown"]);

Route::apiResource('payment-modes', PaymentModeController::class);
Route::get('payment-mode-list', [PaymentModeController::class, "dropDown"]);

Route::apiResource('product-categories', ProductCategoryController::class);
Route::get('product-category-list', [ProductCategoryController::class, "dropDown"]);

Route::apiResource('customers', CustomerController::class);
Route::get('customer-list', [CustomerController::class, "dropDown"]);
Route::get('get-customer', [CustomerController::class, "getCustomer"]);

Route::apiResource('products', ProductController::class);
Route::get('product-list', [ProductController::class, "dropDown"]);

Route::apiResource('delivery-services', DeliveryServiceController::class);
Route::get('delivery-service-list', [DeliveryServiceController::class, "dropDown"]);

Route::apiResource('orders', OrderController::class);
Route::get('orders-stats', [OrderController::class, "stats"]);
Route::get('order-list', [OrderController::class, "dropDown"]);
Route::get('lattest-order', [OrderController::class, "latestOrder"]);
Route::post('order-creater-acknowledge', [OrderController::class, "orderCreateAcknowledge"]);
Route::post('cancel-order', [OrderController::class, "cancelOrder"]);
Route::post('return-order', [OrderController::class, "returnOrder"]);

Route::get('refunds', [\App\Http\Controllers\RefundController::class, "index"]);
Route::get('refunds/lookup', [\App\Http\Controllers\RefundController::class, "lookup"]);
Route::post('refunds', [\App\Http\Controllers\RefundController::class, "store"]);
Route::delete('refunds/{id}', [\App\Http\Controllers\RefundController::class, "destroy"]);

Route::get('customer-product-report', [\App\Http\Controllers\CustomerProductReportController::class, "index"]);

Route::get('website-order-audit', [\App\Http\Controllers\WebsiteOrderAuditController::class, "index"]);

Route::get('monthly-sales-report', [\App\Http\Controllers\MonthlySalesReportController::class, "index"]);
Route::post('monthly-sales-report/refund', [\App\Http\Controllers\MonthlySalesReportController::class, "saveRefund"]);
Route::post('revert-order-to-processing', [OrderController::class, "revertToProcessing"]);
Route::get('status-list', [OrderController::class, "getStatusesDropdown"]);
Route::get('order-qty-by-date', [OrderController::class, "orderQtyByDate"]);
Route::get('order-sum-by-date', [OrderController::class, "orderSumByDate"]);
Route::get('orders-stats-by-date', [OrderController::class, "statsByDate"]);
Route::post('whatsapp-order', [OrderController::class, "WhatsappStore"]);

Route::middleware('auth:sanctum')->prefix('external')->group(function () {
    Route::get('orders', [\App\Http\Controllers\External\OrderController::class, 'index']);
});


Route::apiResource('invoices', InvoiceController::class);
Route::get('invoice-list', [InvoiceController::class, "dropDown"]);
Route::get('invoices-stats', [InvoiceController::class, "stats"]);
Route::patch('invoices/{Invoice}/company-profile', [InvoiceController::class, "updateCompanyProfile"]);

Route::post('/whatsapp-client-json', [WhatsappClientController::class, 'store']);
Route::get('/whatsapp-client-json', [WhatsappClientController::class, 'show']);
Route::get('/whatsapp-all-clients', [WhatsappClientController::class, 'list']);

Route::resource('template', TemplateController::class);
Route::get('template-list', [TemplateController::class, "dropDown"]);
Route::get('template-types', [TemplateController::class, "templateTypes"]);

Route::get('report-products', [ReportController::class, "products"]);
Route::get('report-payment-modes', [ReportController::class, "payment_modes"]);
Route::get('report-sources', [ReportController::class, "sources"]);

Route::get('manifest-report', [ReportController::class, "manifestReport"]);
Route::get('awb-print-report', [ReportController::class, "awbPrintReport"]);
Route::get('sales-analysis', [ReportController::class, "salesAnalysis"]);
Route::get('sales-analysis-pdf', [ReportController::class, "salesAnalysisPdf"]);

Route::get('product-report', [ProductController::class, "report"]);
Route::get('source-report', [BusinessSourceController::class, "report"]);
Route::get('deliver-service-report', [DeliveryServiceController::class, "report"]);
Route::get('payment-mode-report', [PaymentModeController::class, "report"]);
Route::get('city-report', [CityController::class, "report"]);
Route::get('customer-report', [CustomerController::class, "report"]);
Route::get('repeated-customer-report', [CustomerController::class, "repeatedCustomerReport"]);

Route::apiResource('akil-security-catalog', CatalogController::class);
Route::get('akil-security-catalog-list', [CatalogController::class, "dropDown"]);
Route::post('akil-security-catalog-update', [CatalogController::class, "updateProduct"]);

Route::apiResource('catalog-categories', CatalogCategoryController::class);
Route::get('catalog-category-list', [CatalogCategoryController::class, "dropDown"]);


Route::get('order-items-list', [OrderItemController::class, "dropDown"]);
Route::get('order-items', [OrderItemController::class, "index"]);

/*
|--------------------------------------------------------------------------
| Inventory / Stock management
|--------------------------------------------------------------------------
*/

// Vendors (suppliers) — managed separately, linked to purchasing
Route::apiResource('vendors', \App\Http\Controllers\Inventory\VendorController::class)->only(['index', 'show', 'store', 'update', 'destroy']);
Route::get('vendor-list', [\App\Http\Controllers\Inventory\VendorController::class, "dropDown"]);

// Purchase Orders (creating a PO never changes stock)
Route::apiResource('purchase-orders', \App\Http\Controllers\Inventory\PurchaseOrderController::class);
Route::get('purchase-order-list', [\App\Http\Controllers\Inventory\PurchaseOrderController::class, "dropDown"]);
Route::get('purchase-orders-next-number', [\App\Http\Controllers\Inventory\PurchaseOrderController::class, "nextNumber"]);
Route::post('purchase-orders/{purchaseOrder}/cancel', [\App\Http\Controllers\Inventory\PurchaseOrderController::class, "cancel"]);
Route::post('purchase-orders/{purchaseOrder}/attachments', [\App\Http\Controllers\Inventory\PurchaseOrderController::class, "storeAttachments"]);
Route::delete('purchase-order-attachments/{attachment}', [\App\Http\Controllers\Inventory\PurchaseOrderController::class, "destroyAttachment"]);
Route::get('purchase-order-report', [\App\Http\Controllers\Inventory\PurchaseOrderController::class, "report"]);

// Warehouses — PO delivery destination (Deliver To)
Route::apiResource('warehouses', \App\Http\Controllers\Inventory\WarehouseController::class)->only(['index', 'store', 'update', 'destroy']);
Route::get('warehouse-list', [\App\Http\Controllers\Inventory\WarehouseController::class, "dropDown"]);

// Goods Receiving (GRN) — stock increases here, partial receiving supported
Route::apiResource('goods-receipts', \App\Http\Controllers\Inventory\GoodsReceiptController::class)->only(['index', 'show', 'store']);

// Inventory item catalog (master items)
Route::get('inventory-items/{inventoryItem}/history', [\App\Http\Controllers\Inventory\InventoryItemController::class, "history"]);
Route::apiResource('inventory-items', \App\Http\Controllers\Inventory\InventoryItemController::class)->only(['index', 'store', 'update', 'destroy']);

// Inventory list / low stock / reorder level
Route::get('inventory', [\App\Http\Controllers\Inventory\InventoryController::class, "index"]);
Route::get('inventory-list', [\App\Http\Controllers\Inventory\InventoryController::class, "dropDown"]);
Route::get('inventory-low-stock', [\App\Http\Controllers\Inventory\InventoryController::class, "lowStock"]);
Route::post('inventory-reorder-level', [\App\Http\Controllers\Inventory\InventoryController::class, "setReorderLevel"]);
Route::post('inventory-opening-stock', [\App\Http\Controllers\Inventory\InventoryController::class, "openingStock"]);
Route::get('inventory-stock-sync', [\App\Http\Controllers\Inventory\InventoryController::class, "stockSyncStatus"]);
Route::post('inventory-stock-sync', [\App\Http\Controllers\Inventory\InventoryController::class, "setStockSync"]);

// Inventory dashboard
Route::get('inventory-dashboard', [\App\Http\Controllers\Inventory\InventoryDashboardController::class, "index"]);
Route::get('inventory-dashboard-recent', [\App\Http\Controllers\Inventory\InventoryDashboardController::class, "recentMovements"]);

// WordPress product -> inventory item mapping (drives stock sync on convert-to-invoice)
Route::get('wp-product-map-products', [\App\Http\Controllers\Inventory\WpProductMapController::class, "products"]);
Route::post('wp-product-map', [\App\Http\Controllers\Inventory\WpProductMapController::class, "store"]);
Route::delete('wp-product-map/{id}', [\App\Http\Controllers\Inventory\WpProductMapController::class, "destroy"]);
// What each fixed bundle contains, for listing under its line on an invoice.
Route::get('bundle-contents-list', [\App\Http\Controllers\Inventory\WpProductMapController::class, "contents"]);

// In routes/web.php
Route::get('/test-mail', function() {
    Mail::raw('Test text', function ($message) {
        $message->to('akildevs1000@gmail.com')->subject('Test');
    });
    return 'Check your inbox/logs';
});
/*
|--------------------------------------------------------------------------
| EMX bookings from the v2 panel
|--------------------------------------------------------------------------
|
| v2.rozeskin.com can only read this database, so it books EMX shipments by
| asking this app, which owns the write. Server to server, behind a shared
| key (EMX_BRIDGE_KEY in both apps' .env) - not Sanctum, because the caller is
| v2's server rather than a signed-in user, and each request names the person
| who asked in `requested_by` for the log. See EmxShipmentController.
*/
Route::post('emx/shipments', [EmxShipmentController::class, 'store'])
    ->middleware(['force.json', 'throttle:30,1']);

/*
|--------------------------------------------------------------------------
| Orders and invoices from the v2 panel
|--------------------------------------------------------------------------
|
| The SAME controller actions as `orders` and `invoices` above - the ones the
| old screens and the website use - reached through V2Bridge, which adds the
| shared key and a plain JSON answer around them. Nothing in those actions
| changes, so an order made in v2 is made exactly as any other.
*/
Route::prefix('v2')->middleware(['force.json', 'throttle:60,1'])->group(function () {
    Route::post('orders', [OrderController::class, 'store'])->middleware('v2.bridge:order');
    Route::post('invoices', [InvoiceController::class, 'store'])->middleware('v2.bridge:invoice');

    // Phase 2: the old screens that change what exists - again their own, unchanged actions.
    // Edit (Orders list) | Edit invoice, incl. its Paid / Unpaid status | Record Payment | Cancel | Return
    Route::put('orders/{order}', [OrderController::class, 'update'])->middleware('v2.bridge:order-update');
    Route::put('invoices/{invoice}', [InvoiceController::class, 'update'])->middleware('v2.bridge:invoice-update');
    Route::post('payments', [PaymentController::class, 'store'])->middleware('v2.bridge:payment');
    Route::post('cancel-order', [OrderController::class, 'cancelOrder'])->middleware('v2.bridge:cancel');
    Route::post('return-order', [OrderController::class, 'returnOrder'])->middleware('v2.bridge:return');

    // Phase 3: Revert to processing | Delete order (Orders list) | Delete invoice (invoice list) | the API's Delete payment
    Route::post('revert-order-to-processing', [OrderController::class, 'revertToProcessing'])->middleware('v2.bridge:revert');
    Route::delete('orders/{order}', [OrderController::class, 'destroy'])->middleware('v2.bridge:order-delete');
    Route::delete('invoices/{invoice}', [InvoiceController::class, 'destroy'])->middleware('v2.bridge:invoice-delete');
    Route::delete('payments/{payment}', [PaymentController::class, 'destroy'])->middleware('v2.bridge:payment-delete');
});

// v2's EMX PDF (30 Nov 2026): the old convert screen's own AWB sheet, read-only. The key is checked in the controller.
Route::get('v2/orders/{order}/emx-pdf', [\App\Http\Controllers\V2EmxPdfController::class, 'show'])->middleware(['force.json', 'throttle:60,1']);

/*
|--------------------------------------------------------------------------
| ChatGPT read-only integration
|--------------------------------------------------------------------------
|
| Deliberately GET-only. Four independent layers stop this from ever writing:
|   1. only GET routes are registered here;
|   2. `readonly` rejects anything that is not GET/HEAD;
|   3. the Sanctum token carries the `read` ability and nothing else;
|   4. `db.readonly` runs the whole request on a Postgres role with SELECT
|      permission only (database/readonly/chatgpt_reader.sql).
|
| Customer contact details are masked unless the token also has `read-pii`.
| Issue a token with:  php artisan chatgpt:token "ChatGPT Read Only"
*/
Route::prefix('chatgpt')
    ->middleware(['force.json', 'auth:sanctum', 'abilities:read', 'readonly', 'db.readonly', 'chatgpt.log', 'throttle:60,1'])
    ->group(function () {
        Route::get('orders', [ChatGptReadOnlyController::class, 'orders']);
        Route::get('orders/{reference}', [ChatGptReadOnlyController::class, 'order']);

        Route::get('customers', [ChatGptReadOnlyController::class, 'customers']);
        Route::get('customers/{id}', [ChatGptReadOnlyController::class, 'customer'])->whereNumber('id');
        Route::get('customers/{id}/orders', [ChatGptReadOnlyController::class, 'customerOrders'])->whereNumber('id');
        Route::get('customers/{id}/spend', [ChatGptReadOnlyController::class, 'customerSpend'])->whereNumber('id');

        Route::get('invoices', [ChatGptReadOnlyController::class, 'invoices']);
        Route::get('invoices/{reference}', [ChatGptReadOnlyController::class, 'invoice']);

        Route::get('search', [ChatGptReadOnlyController::class, 'search']);
        Route::get('reports/orders-summary', [ChatGptReadOnlyController::class, 'ordersSummary']);
    });
