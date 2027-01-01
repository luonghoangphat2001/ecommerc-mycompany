<?php

use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\AttributeController;
use App\Http\Controllers\Admin\BrandController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\LanguageLineController;
use App\Http\Controllers\Admin\MailLogController;
use App\Http\Controllers\Admin\CommentController;
use App\Http\Controllers\Admin\MediaController;
use App\Http\Controllers\Admin\MenuController;
use App\Http\Controllers\Admin\MenuItemController;
use App\Http\Controllers\Admin\InventoryController;
use App\Http\Controllers\Admin\InventoryMovementController;
use App\Http\Controllers\Admin\InventoryRecordController;
use App\Http\Controllers\Admin\OrderController;
use App\Http\Controllers\Admin\PaymentController;
use App\Http\Controllers\Admin\PermissionController;
use App\Http\Controllers\Admin\PageController;
use App\Http\Controllers\Admin\PostCategoryController;
use App\Http\Controllers\Admin\PostController;
use App\Http\Controllers\Admin\ProductCategoryController;
use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\Admin\RefundController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\ShippingMethodController;
use App\Http\Controllers\Admin\ShippingZoneController;
use App\Http\Controllers\Admin\SettingController;
use App\Http\Controllers\Admin\TaxClassController;
use App\Http\Controllers\Admin\TaxRateController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\WebhookController;
use App\Http\Controllers\Admin\WebhookLogController;
use App\Http\Controllers\Admin\UpsellProductController;
use App\Http\Controllers\Admin\CrossSellProductController;
use App\Http\Controllers\Admin\ComboProductController;
use App\Http\Controllers\Admin\DepartmentController;
use App\Http\Controllers\Admin\DepartmentAgentController;
use App\Http\Controllers\Admin\DepartmentAuditLogController;
use App\Http\Controllers\Admin\DepartmentFinancialProposalController;
use App\Http\Controllers\Admin\DepartmentPayrollController;
use App\Http\Controllers\Admin\DepartmentPurchaseOrderController;
use App\Http\Controllers\Admin\DepartmentIncidentController;
use App\Http\Controllers\Admin\DepartmentCustomerReviewController;
use App\Http\Controllers\Admin\DepartmentEmployeeContractController;
use Illuminate\Support\Facades\Route;

$adminPrefix = trim((string) config('app.admin_prefix', 'admin'), '/');

Route::redirect('/', '/' . $adminPrefix . '/login');
Route::redirect('/home', '/' . $adminPrefix);

Route::get('/docs/webhook', function () {
    return view('docs.webhook');
})->name('docs.webhook');

Route::prefix($adminPrefix)->name('admin.')->group(function () {
    Route::middleware('setLocale')->group(function () {
        Route::middleware('guest')->group(function () {
            Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
            Route::post('/login', [AuthController::class, 'login'])->name('login.submit');
        });

        Route::middleware(['auth', 'admin.access'])->group(function () {
            Route::get('/', DashboardController::class)->name('dashboard');
            Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

            $crud = function (string $uri, string $controller, string $name): void {
                Route::get($uri . '/export', [$controller, 'export'])->name($name . '.export');
                Route::post($uri . '/import', [$controller, 'import'])->name($name . '.import');
                Route::post($uri . '/reorder', [$controller, 'reorder'])->name($name . '.reorder');
                Route::resource($uri, $controller)->names($name);
            };

            $crud('users', UserController::class, 'users');
            $crud('roles', RoleController::class, 'roles');
            $crud('permissions', PermissionController::class, 'permissions');

            $crud('products', ProductController::class, 'products');
            Route::post('attributes/inline-store', [AttributeController::class, 'inlineStore'])->name('attributes.inline-store');
            Route::get('attributes/json', [AttributeController::class, 'listJson'])->name('attributes.json');
            Route::post('attributes/{attribute}/toggle-status', [AttributeController::class, 'toggleStatus'])->name('attributes.toggle-status');
            $crud('attributes', AttributeController::class, 'attributes');
            Route::post('brands/{brand}/toggle-status', [BrandController::class, 'toggleStatus'])->name('brands.toggle-status');
            $crud('brands', BrandController::class, 'brands');
            Route::post('product-categories/bulk-action', [ProductCategoryController::class, 'bulkAction'])->name('product-categories.bulk-action');
            Route::post('product-categories/{product_category}/toggle-status', [ProductCategoryController::class, 'toggleStatus'])->name('product-categories.toggle-status');
            $crud('product-categories', ProductCategoryController::class, 'product-categories');
            $crud('tax-classes', TaxClassController::class, 'tax-classes');
            $crud('tax-rates', TaxRateController::class, 'tax-rates');
            $crud('shipping-zones', ShippingZoneController::class, 'shipping-zones');
            $crud('shipping-methods', ShippingMethodController::class, 'shipping-methods');
            Route::get('shipping-carriers', [\App\Http\Controllers\Admin\ShippingCarrierController::class, 'index'])->name('shipping-carriers.index');
            Route::post('shipping-carriers/{carrier}/test', [\App\Http\Controllers\Admin\ShippingCarrierController::class, 'testConnection'])->name('shipping-carriers.test');
            Route::put('shipping-carriers/{carrier}', [\App\Http\Controllers\Admin\ShippingCarrierController::class, 'update'])->name('shipping-carriers.update');
            Route::get('shipping-orders', [\App\Http\Controllers\Admin\ShippingOrderController::class, 'index'])->name('shipping-orders.index');
            Route::get('shipping-orders/{orderShipping}/track', [\App\Http\Controllers\Admin\ShippingOrderController::class, 'track'])->name('shipping-orders.track');
            $crud('inventories', InventoryController::class, 'inventories');
            Route::post('inventory-records/{inventory_record}/process', [InventoryRecordController::class, 'process'])->name('inventory-records.process');
            $crud('inventory-records', InventoryRecordController::class, 'inventory-records');
            $crud('inventory-movements', InventoryMovementController::class, 'inventory-movements');
            Route::middleware('marketing.module:upsell_enabled')->group(function () use ($crud) {
                $crud('upsell-products', UpsellProductController::class, 'upsell-products');
            });
            Route::middleware('marketing.module:cross_sell_enabled')->group(function () use ($crud) {
                $crud('cross-sell-products', CrossSellProductController::class, 'cross-sell-products');
            });
            Route::middleware('marketing.module:combo_enabled')->group(function () use ($crud) {
                $crud('combo-products', ComboProductController::class, 'combo-products');
            });
            Route::middleware('marketing.module:enable_coupons')->group(function () use ($crud) {
                $crud('coupons', \App\Http\Controllers\Admin\CouponController::class, 'coupons');
            });
            Route::middleware('marketing.module:loyalty_enabled')->group(function () use ($crud) {
                $crud('loyalty-points', \App\Http\Controllers\Admin\LoyaltyPointController::class, 'loyalty-points');
            });

            $crud('orders', OrderController::class, 'orders');
            Route::post('orders/{order}/status', [OrderController::class, 'updateStatus'])->name('orders.status');
            Route::post('orders/{order}/payments', [OrderController::class, 'storePayment'])->name('orders.payments.store');
            Route::post('orders/{order}/refunds', [OrderController::class, 'storeRefund'])->name('orders.refunds.store');
            $crud('payments', PaymentController::class, 'payments');
            $crud('refunds', RefundController::class, 'refunds');

            $crud('posts', PostController::class, 'posts');
            Route::post('post-categories/{post_category}/toggle-status', [PostCategoryController::class, 'toggleStatus'])->name('post-categories.toggle-status');
            $crud('post-categories', PostCategoryController::class, 'post-categories');
            $crud('comments', CommentController::class, 'comments');
            $crud('pages', PageController::class, 'pages');
            $crud('menus', MenuController::class, 'menus');
            $crud('menu-items', MenuItemController::class, 'menu-items');
            $crud('departments', DepartmentController::class, 'departments');
            $crud('department-agents', DepartmentAgentController::class, 'department-agents');
            $crud('webhook-logs', WebhookLogController::class, 'webhook-logs');
            $crud('department-audit-logs', DepartmentAuditLogController::class, 'department-audit-logs');
            $crud('financial-proposals', DepartmentFinancialProposalController::class, 'financial-proposals');
            Route::post('financial-proposals/{id}/quick-status', [DepartmentFinancialProposalController::class, 'quickStatus'])->name('financial-proposals.quick-status');
            $crud('payrolls', DepartmentPayrollController::class, 'payrolls');
            $crud('purchase-orders', DepartmentPurchaseOrderController::class, 'purchase-orders');
            $crud('incidents', DepartmentIncidentController::class, 'incidents');
            Route::post('incidents/{id}/quick-status', [DepartmentIncidentController::class, 'quickStatus'])->name('incidents.quick-status');
            $crud('customer-reviews', DepartmentCustomerReviewController::class, 'customer-reviews');
            $crud('employee-contracts', DepartmentEmployeeContractController::class, 'employee-contracts');

            Route::prefix('workspace')->name('workspace.')->group(function () {
                Route::get('{code}/export', [\App\Http\Controllers\Admin\DepartmentWorkspaceController::class, 'export'])->name('export');
                Route::post('{code}/import', [\App\Http\Controllers\Admin\DepartmentWorkspaceController::class, 'import'])->name('import');
                Route::get('{code}', [\App\Http\Controllers\Admin\DepartmentWorkspaceController::class, 'show'])->name('show');
            });
            Route::post('language-lines/sync', [LanguageLineController::class, 'syncFromFiles'])->name('language-lines.sync');
            $crud('language-lines', LanguageLineController::class, 'language-lines');
            Route::post('upload-media', [MediaController::class, 'upload'])->name('media.upload');
            $crud('media', MediaController::class, 'media');

            Route::post('settings/update-group', [SettingController::class, 'updateGroup'])->name('settings.update-group');
            $crud('settings', SettingController::class, 'settings');
            Route::middleware('setting.check:WebhookSettings,enabled')->group(function () use ($crud) {
                $crud('webhooks', WebhookController::class, 'webhooks');
                Route::resource('webhook-logs', WebhookLogController::class)->only(['index', 'show'])->names('webhook-logs');
            });
            Route::resource('mail-logs', MailLogController::class)->only(['index', 'show'])->names('mail-logs');

            Route::post('departments/{department}/agents', [DepartmentAgentController::class, 'storeForDepartment'])->name('departments.agents.store');
            Route::delete('departments/{department}/agents/{agent}', [DepartmentAgentController::class, 'destroyForDepartment'])->name('departments.agents.destroy');
            Route::post('departments/{department}/agents/{agent}/regenerate', [DepartmentAgentController::class, 'regenerateTokens'])->name('departments.agents.regenerate');
        });
    });
});
