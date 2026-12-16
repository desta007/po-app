<?php

use App\Http\Controllers\Auth\ChangePasswordController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\Auth\ForgotPasswordController;
use App\Http\Controllers\Auth\ResetPasswordController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductImageController;
use App\Http\Controllers\PurchaseOrderController;
use App\Http\Controllers\PrintController;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\OrganizationLogoController;
use App\Http\Controllers\OnlineStoreSettingController;
use App\Http\Controllers\TeamMemberController;
use App\Http\Controllers\SuperAdminController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Controllers\PublicCatalogController;
use App\Http\Controllers\PublicPaymentController;
use App\Http\Controllers\QuotaController;
use App\Http\Controllers\WaitlistController;
use App\Http\Controllers\RestoTableController;
use Illuminate\Support\Facades\Route;

// Public routes (no auth)
Route::get('catalog/{slug}', [PublicCatalogController::class, 'show']);
Route::post('catalog/{slug}/checkout', [PublicCatalogController::class, 'checkout'])->middleware('throttle:catalog-checkout');
Route::get('catalog/{slug}/customer-lookup', [PublicCatalogController::class, 'customerLookup'])->middleware('throttle:catalog-order-status');
Route::get('catalog/{slug}/orders', [PublicCatalogController::class, 'orderList'])->middleware('throttle:catalog-order-status');
Route::get('catalog/{slug}/orders/{po_number}', [PublicCatalogController::class, 'orderStatus'])->middleware('throttle:catalog-order-status');
Route::post('catalog/{slug}/orders/{po_number}/pay', [PublicPaymentController::class, 'pay'])->middleware('throttle:catalog-pay');

// Midtrans server-to-server notification (authenticated by signature, not session)
Route::post('webhooks/midtrans/{slug}', [PublicPaymentController::class, 'webhook']);

// Render PDF cetak via URL bertanda-tangan sementara (untuk iOS/Bluefy yang tak
// bisa merender blob:/data: PDF). Divalidasi oleh middleware `signed`; org difilter
// manual di controller. URL diterbitkan oleh `POST print/sign` (terautentikasi).
Route::get('print/render', [PrintController::class, 'render'])
    ->middleware('signed')
    ->name('print.render');

// Authentication
Route::prefix('auth')->group(function () {
    Route::post('/register', [RegisterController::class, 'register'])->middleware('throttle:register');
    Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:login');
    Route::post('/forgot-password', [ForgotPasswordController::class, 'sendResetLink'])->middleware('throttle:password-reset');
    Route::post('/reset-password', [ResetPasswordController::class, 'reset'])->middleware('throttle:password-reset');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/logout', [LoginController::class, 'logout']);
        Route::post('/refresh', [LoginController::class, 'refresh']);
        Route::get('/me', [LoginController::class, 'me']);
        Route::put('/password', [ChangePasswordController::class, 'update'])->middleware('throttle:change-password');
    });
});

// Authenticated routes (no org required)
Route::middleware('auth:sanctum')->group(function () {
    Route::get('notifications', [NotificationController::class, 'index']);
    Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount']);
    Route::patch('notifications/{id}/read', [NotificationController::class, 'markRead']);
    Route::patch('notifications/read-all', [NotificationController::class, 'markAllRead']);
});

// Protected routes
Route::middleware(['auth:sanctum', 'org.access'])->group(function () {
    /*
     |-------------------------------------------------------------------
     | Read-only endpoints — available to every member (incl. viewer)
     |-------------------------------------------------------------------
     */
    Route::apiResource('customers', CustomerController::class)->only(['index', 'show']);

    Route::get('products/catalog-pdf', [ProductController::class, 'exportCatalogPdf']);
    Route::apiResource('products', ProductController::class)->only(['index', 'show']);

    // Stok (read): riwayat pergerakan, ringkasan, stok menipis, pengaturan
    Route::get('stock/movements', [StockController::class, 'movements']);
    Route::get('stock/summary', [StockController::class, 'summary']);
    Route::get('stock/low', [StockController::class, 'low']);
    Route::get('stock/export', [StockController::class, 'export']);
    Route::get('settings/stock', [StockController::class, 'settings']);

    // Terbitkan URL bertanda-tangan untuk cetak PDF di iOS/Bluefy (lihat PrintController).
    Route::post('print/sign', [PrintController::class, 'sign']);

    // Purchase order reads + exports (read-only, all members)
    Route::post('purchase-orders/bulk-export-pdf', [PurchaseOrderController::class, 'bulkExportPdf']);
    Route::post('purchase-orders/bulk-export-labels', [PurchaseOrderController::class, 'bulkExportLabels']);
    Route::post('purchase-orders/bulk-export-address-labels', [PurchaseOrderController::class, 'bulkExportAddressLabels']);
    Route::get('purchase-orders/export-excel', [PurchaseOrderController::class, 'exportExcel']);
    Route::apiResource('purchase-orders', PurchaseOrderController::class)->only(['index', 'show']);
    Route::get('purchase-orders/{purchase_order}/export-pdf', [PurchaseOrderController::class, 'exportPdf']);
    Route::get('purchase-orders/{purchase_order}/export-corporate-pdf', [PurchaseOrderController::class, 'exportCorporatePdf']);
    Route::get('purchase-orders/{purchase_order}/export-corporate-pdf-v2', [PurchaseOrderController::class, 'exportCorporatePdfV2']);
    Route::get('purchase-orders/{purchase_order}/export-image', [PurchaseOrderController::class, 'exportImage']);
    Route::get('purchase-orders/{purchase_order}/export-html', [PurchaseOrderController::class, 'exportHtml']);

    // Calendar (read)
    Route::get('calendar/events', [CalendarController::class, 'events']);

    // Dashboard
    Route::get('dashboard/today-summary', [DashboardController::class, 'todaySummary']);
    Route::get('dashboard/revenue-chart', [DashboardController::class, 'revenueChart']);
    Route::get('dashboard/top-customers', [DashboardController::class, 'topCustomers']);
    Route::get('dashboard/top-products', [DashboardController::class, 'topProducts']);
    Route::get('dashboard/pending-payments', [DashboardController::class, 'pendingPayments']);

    // Reports
    Route::get('reports/revenue', [ReportController::class, 'revenue']);
    Route::get('reports/profit', [ReportController::class, 'profitReport']);
    Route::get('reports/export-excel', [ReportController::class, 'exportExcel']);

    // Settings (reads) + self-service profile
    Route::get('settings/organization', [SettingController::class, 'getOrganization']);
    Route::put('settings/profile', [SettingController::class, 'updateProfile']);
    Route::put('settings/notifications', [SettingController::class, 'updateNotificationPrefs']);
    Route::get('settings/payment-methods', [SettingController::class, 'getPaymentMethods']);
    Route::get('settings/online-store', [OnlineStoreSettingController::class, 'show']);

    // Subscription (read + request)
    Route::get('subscription/status', [SubscriptionController::class, 'status']);
    Route::post('subscription/request', [SubscriptionController::class, 'requestUpgrade']);
    Route::get('subscription/{id}/invoice', [SubscriptionController::class, 'exportInvoice']);

    // Quota / usage
    Route::get('quota/usage', [QuotaController::class, 'usage']);

    /*
     |-------------------------------------------------------------------
     | Write endpoints — owner / admin / staff (viewer is read-only)
     |-------------------------------------------------------------------
     */
    Route::middleware('role:owner,admin,staff')->group(function () {
        Route::apiResource('customers', CustomerController::class)->only(['store', 'update', 'destroy']);

        Route::apiResource('products', ProductController::class)->only(['store', 'update', 'destroy']);
        Route::post('products/{product}/image', [ProductImageController::class, 'store']);
        Route::delete('products/{product}/image', [ProductImageController::class, 'destroy']);
        Route::post('products/{product}/stock/receive', [StockController::class, 'receive']);

        Route::apiResource('purchase-orders', PurchaseOrderController::class)->only(['store', 'update', 'destroy']);
        Route::patch('purchase-orders/{purchase_order}/status', [PurchaseOrderController::class, 'updateStatus']);
        Route::patch('purchase-orders/{purchase_order}/payment', [PurchaseOrderController::class, 'updatePayment']);
        Route::patch('purchase-orders/{purchase_order}/tracking', [PurchaseOrderController::class, 'updateTracking']);
        Route::post('purchase-orders/{purchase_order}/cancel', [PurchaseOrderController::class, 'cancel']);
        Route::post('purchase-orders/{purchase_order}/duplicate', [PurchaseOrderController::class, 'duplicate']);

        Route::patch('calendar/events/{purchase_order}/reschedule', [CalendarController::class, 'reschedule']);
    });

    /*
     |-------------------------------------------------------------------
     | Organization configuration + team management — owner / admin only
     |-------------------------------------------------------------------
     */
    Route::middleware('role:owner,admin')->group(function () {
        Route::put('settings/organization', [SettingController::class, 'updateOrganization']);
        Route::post('settings/organization/logo', [OrganizationLogoController::class, 'store']);
        Route::delete('settings/organization/logo', [OrganizationLogoController::class, 'destroy']);
        Route::put('settings/payment-methods', [SettingController::class, 'updatePaymentMethods']);

        // Stok: penyesuaian/opname (menimpa saldo) + kebijakan potong stok
        Route::post('products/{product}/stock/adjust', [StockController::class, 'adjust']);
        Route::put('settings/stock', [StockController::class, 'updateSettings']);

        Route::apiResource('team-members', TeamMemberController::class)->except(['show']);
        Route::put('settings/online-store', [OnlineStoreSettingController::class, 'update']);
        Route::post('settings/online-store/test-midtrans', [OnlineStoreSettingController::class, 'testMidtrans']);
    });

    /*
     |-------------------------------------------------------------------
     | Resto module — waiting list + table map (gated by 'module:resto')
     |-------------------------------------------------------------------
     */
    Route::middleware('module:resto')->group(function () {
        // Reads — available to every member (incl. viewer)
        Route::get('waitlist', [WaitlistController::class, 'index']);
        Route::get('waitlist/display', [WaitlistController::class, 'display']);
        Route::get('resto-tables', [RestoTableController::class, 'index']);

        // Writes — owner / admin / staff
        Route::middleware('role:owner,admin,staff')->group(function () {
            Route::post('waitlist', [WaitlistController::class, 'store']);
            Route::put('waitlist/{id}', [WaitlistController::class, 'update']);
            Route::post('waitlist/{id}/call', [WaitlistController::class, 'call']);
            Route::post('waitlist/{id}/seat', [WaitlistController::class, 'seat']);
            Route::post('waitlist/{id}/cancel', [WaitlistController::class, 'cancel']);

            Route::post('resto-tables', [RestoTableController::class, 'store']);
            Route::put('resto-tables/{id}', [RestoTableController::class, 'update']);
            Route::patch('resto-tables/{id}/status', [RestoTableController::class, 'updateStatus']);
            Route::delete('resto-tables/{id}', [RestoTableController::class, 'destroy']);
        });
    });
});

// Super Admin routes
Route::middleware(['auth:sanctum', 'super_admin'])->prefix('admin')->group(function () {
    Route::get('dashboard', [SuperAdminController::class, 'dashboard']);
    Route::get('users', [SuperAdminController::class, 'users']);
    Route::get('users/{id}', [SuperAdminController::class, 'userDetail']);
    Route::patch('users/{id}/toggle-status', [SuperAdminController::class, 'toggleUserStatus']);
    Route::post('users/{id}/reset-password', [SuperAdminController::class, 'resetUserPassword']);
    Route::get('organizations', [SuperAdminController::class, 'organizations']);
    Route::get('database/backup', [SuperAdminController::class, 'downloadDatabaseBackup']);

    // Subscription management
    Route::get('subscriptions', [SubscriptionController::class, 'subscriptions']);
    Route::patch('subscriptions/{id}/approve', [SubscriptionController::class, 'approveSubscription']);
    Route::patch('subscriptions/{id}/reject', [SubscriptionController::class, 'rejectSubscription']);
    Route::patch('subscriptions/{id}/cancel', [SubscriptionController::class, 'cancelSubscription']);
    Route::get('subscriptions/{id}/invoice', [SubscriptionController::class, 'exportInvoice']);
});
