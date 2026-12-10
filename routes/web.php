<?php

use App\Http\Controllers\Admin\BillingController as AdminBillingController;
use App\Http\Controllers\Admin\BranchController as AdminBranchController;
use App\Http\Controllers\Admin\CatalogController as AdminCatalogController;
use App\Http\Controllers\Admin\CustomerController as AdminCustomerController;
use App\Http\Controllers\Admin\CustomerGroupController as AdminCustomerGroupController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\InventoryController as AdminInventoryController;
use App\Http\Controllers\Admin\NotificationController as AdminNotificationController;
use App\Http\Controllers\Admin\PosController as AdminPosController;
use App\Http\Controllers\Admin\ProductController as AdminProductController;
use App\Http\Controllers\Admin\PurchaseOrderController as AdminPurchaseOrderController;
use App\Http\Controllers\Admin\ReportsController as AdminReportsController;
use App\Http\Controllers\Admin\SalesController as AdminSalesController;
use App\Http\Controllers\Admin\SettingsController as AdminSettingsController;
use App\Http\Controllers\Admin\ShiftController as AdminShiftController;
use App\Http\Controllers\Admin\StaffController as AdminStaffController;
use App\Http\Controllers\Admin\SupplierController as AdminSupplierController;
use App\Http\Controllers\Auth\InvitationController;
use App\Http\Controllers\Billing\BkashCallbackController;
use App\Http\Controllers\Billing\FakeBkashController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\OpsController;
use App\Http\Controllers\ProfileController;
use App\Support\Plans;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Inertia::render('Front/Home', [
        'canLogin' => Route::has('login'),
        'canRegister' => Route::has('register'),
        'plans' => Plans::forDisplay(),
    ]);
})->name('home');

Route::get('/features', function () {
    return Inertia::render('Front/Features', [
        'canLogin' => Route::has('login'),
        'canRegister' => Route::has('register'),
    ]);
})->name('features');

Route::get('/pricing', function () {
    return Inertia::render('Front/Pricing', [
        'canLogin' => Route::has('login'),
        'canRegister' => Route::has('register'),
        'plans' => Plans::forDisplay(),
    ]);
})->name('pricing');

Route::get('/about', function () {
    return Inertia::render('Front/About', [
        'canLogin' => Route::has('login'),
        'canRegister' => Route::has('register'),
    ]);
})->name('about');

// Terms and privacy policy (resources/js/Pages/Front/Legal.jsx).
foreach (['terms', 'privacy'] as $doc) {
    Route::get('/'.$doc, fn () => Inertia::render('Front/Legal', [
        'doc' => $doc,
        'canLogin' => Route::has('login'),
        'canRegister' => Route::has('register'),
    ]))->name($doc);
}

// bKash returns the owner here after its payment screen. No session needed:
// the payment is confirmed with bKash itself.
Route::get('/billing/bkash/callback', BkashCallbackController::class)->name('billing.bkash.callback');

// The local stand-in for bKash's payment screen; 404 unless BKASH_DRIVER=fake outside production.
Route::get('/billing/bkash/fake/{paymentId}', [FakeBkashController::class, 'show'])->name('billing.bkash.fake');
Route::post('/billing/bkash/fake/{paymentId}', [FakeBkashController::class, 'decide'])->name('billing.bkash.fake.decide');

Route::get('/contact', [ContactController::class, 'create'])->name('contact');

// The website's language switch for visitors (signed-in people use profile.language).
Route::put('/language', [ProfileController::class, 'guestLanguage'])->name('language')->middleware(['guest', 'throttle:30,1']);
Route::post('/contact', [ContactController::class, 'store'])->name('contact.store')->middleware('throttle:contact');

// Operations: an uptime monitor's check, and errors reported by browsers.
Route::get('/health', [OpsController::class, 'health'])->name('health');
Route::post('/client-errors', [OpsController::class, 'clientError'])->name('client-errors')->middleware('throttle:20,1');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::put('/profile/language', [ProfileController::class, 'language'])->name('profile.language');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

// Staff invitations: the signed link in the invite email lets the person set a password.
Route::middleware(['guest', 'signed'])->group(function () {
    Route::get('/invitation/{user}', [InvitationController::class, 'show'])->name('invitation.show');
    Route::post('/invitation/{user}', [InvitationController::class, 'accept'])->name('invitation.accept')->middleware('throttle:6,1');
});

/*
 * Store admin. Every route needs a verified, signed-in member of a store; each
 * area is then limited by role (config/permissions.php). Records from other
 * stores are invisible here: models are store-scoped, so their IDs 404.
 */
Route::prefix('admin')->name('admin.')->middleware(['auth', 'verified', 'store', 'subscription'])->group(function () {
    // Sends each role to its own home if it can't see the dashboard.
    Route::get('/dashboard', [AdminDashboardController::class, 'index'])->name('dashboard');

    // The bell: every signed-in member sees only their own notifications.
    Route::post('/notifications/read-all', [AdminNotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::post('/notifications/{id}', [AdminNotificationController::class, 'open'])->name('notifications.open')->whereUuid('id');

    Route::prefix('products')->name('products.')->group(function () {
        Route::get('/', [AdminProductController::class, 'index'])->name('index')->middleware('can:products.view');
        Route::get('/export', [AdminProductController::class, 'export'])->name('export')->middleware(['can:products.view', 'throttle:exports']);
        Route::get('/labels', [AdminProductController::class, 'labels'])->name('labels')->middleware('can:products.view');

        Route::middleware('can:products.manage')->group(function () {
            Route::post('/', [AdminProductController::class, 'store'])->name('store');
            Route::put('/{product}', [AdminProductController::class, 'update'])->name('update');
            Route::delete('/{product}', [AdminProductController::class, 'destroy'])->name('destroy');
            Route::post('/{product}/duplicate', [AdminProductController::class, 'duplicate'])->name('duplicate');
            Route::post('/bulk-destroy', [AdminProductController::class, 'bulkDestroy'])->name('bulk-destroy');
            Route::post('/bulk-category', [AdminProductController::class, 'bulkUpdateCategory'])->name('bulk-category');
            Route::post('/import', [AdminProductController::class, 'import'])->name('import')->middleware('throttle:exports');
        });
    });

    Route::prefix('inventory')->name('inventory.')->group(function () {
        Route::get('/', [AdminInventoryController::class, 'index'])->name('index')->middleware('can:inventory.view');
        Route::get('/products', [AdminInventoryController::class, 'products'])->name('products')->middleware('can:inventory.view');

        Route::middleware('can:inventory.manage')->group(function () {
            Route::post('/adjust', [AdminInventoryController::class, 'adjust'])->name('adjust');
            Route::post('/transfer', [AdminInventoryController::class, 'transfer'])->name('transfer');
            Route::post('/transfer-requests', [AdminInventoryController::class, 'requestTransfer'])->name('transfer-requests.store');
            Route::post('/counts', [AdminInventoryController::class, 'count'])->name('counts.store');
        });
    });

    // Categories, brands and units of sale.
    Route::prefix('catalog')->name('catalog.')->middleware('can:products.manage')->group(function () {
        Route::get('/', [AdminCatalogController::class, 'index'])->name('index');
        Route::post('/{type}', [AdminCatalogController::class, 'store'])->name('store')->whereIn('type', AdminCatalogController::TYPES);
        Route::put('/{type}/{id}', [AdminCatalogController::class, 'update'])->name('update')->whereIn('type', AdminCatalogController::TYPES)->whereNumber('id');
        Route::delete('/{type}/{id}', [AdminCatalogController::class, 'destroy'])->name('destroy')->whereIn('type', AdminCatalogController::TYPES)->whereNumber('id');
    });

    Route::prefix('purchases')->name('purchases.')->group(function () {
        Route::get('/', [AdminPurchaseOrderController::class, 'index'])->name('index')->middleware('can:purchases.view');
        Route::get('/suppliers/{supplier}/history', [AdminPurchaseOrderController::class, 'history'])->name('suppliers.history')->middleware('can:purchases.view');

        Route::prefix('orders')->name('orders.')->group(function () {
            Route::post('/{purchaseOrder}/receive', [AdminPurchaseOrderController::class, 'receive'])->name('receive')->middleware('can:purchases.receive');

            Route::middleware('can:purchases.manage')->group(function () {
                Route::post('/', [AdminPurchaseOrderController::class, 'store'])->name('store');
                Route::put('/{purchaseOrder}', [AdminPurchaseOrderController::class, 'update'])->name('update');
                Route::delete('/{purchaseOrder}', [AdminPurchaseOrderController::class, 'destroy'])->name('destroy');
                Route::post('/{purchaseOrder}/send', [AdminPurchaseOrderController::class, 'send'])->name('send');
                Route::post('/{purchaseOrder}/cancel', [AdminPurchaseOrderController::class, 'cancel'])->name('cancel');
            });
        });

        Route::prefix('suppliers')->name('suppliers.')->middleware('can:purchases.manage')->group(function () {
            Route::post('/', [AdminSupplierController::class, 'store'])->name('store');
            Route::put('/{supplier}', [AdminSupplierController::class, 'update'])->name('update');
            Route::post('/{supplier}/deactivate', [AdminSupplierController::class, 'deactivate'])->name('deactivate');
            Route::post('/{supplier}/payments', [AdminSupplierController::class, 'storePayment'])->name('payments.store');
        });
    });

    Route::prefix('sales')->name('sales.')->group(function () {
        Route::get('/', [AdminSalesController::class, 'index'])->name('index')->middleware('can:sales.view');
        Route::get('/export', [AdminSalesController::class, 'export'])->name('export')->middleware(['can:sales.export', 'throttle:exports']);
        Route::get('/{sale}/receipt', [AdminSalesController::class, 'receipt'])->name('receipt')->middleware('can:sales.view');

        Route::middleware('can:sales.refund')->group(function () {
            Route::post('/{sale}/refund', [AdminSalesController::class, 'refund'])->name('refund');
            Route::post('/{sale}/void', [AdminSalesController::class, 'void'])->name('void');
        });
    });

    // The till. Pricing, checkout, customers, held carts and returns answer in JSON.
    Route::prefix('pos')->name('pos.')->middleware('can:pos.use')->controller(AdminPosController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/shift', 'openShift')->name('shift.open');
        Route::post('/shift/cash', 'cash')->name('shift.cash');
        Route::post('/shift/close', 'closeShift')->name('shift.close');
        Route::get('/catalog', 'catalog')->name('catalog');
        Route::post('/device', 'device')->name('device')->middleware('throttle:30,1');
        Route::post('/quote', 'quote')->name('quote');
        Route::post('/checkout', 'checkout')->name('checkout');
        Route::post('/sync', 'sync')->name('sync');
        Route::get('/customers', 'customers')->name('customers');
        Route::post('/customers', 'storeCustomer')->name('customers.store');
        Route::post('/customers/{customer}/due', 'collectDue')->name('customers.due');
        Route::post('/held', 'hold')->name('held.store');
        Route::post('/held/{heldCart}/resume', 'resume')->name('held.resume');
        Route::delete('/held/{heldCart}', 'discardHeld')->name('held.destroy');
        Route::get('/sales/find', 'findSale')->name('sales.find');

        Route::middleware('can:sales.refund')->group(function () {
            Route::post('/sales/{sale}/return', 'returnItems')->name('sales.return');
            Route::post('/sales/{sale}/exchange', 'exchange')->name('sales.exchange');
        });
    });

    Route::prefix('shifts')->name('shifts.')->controller(AdminShiftController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:shifts.view');
        // Cashiers can open their own report; the controller checks whose shift it is.
        Route::get('/{shift}/report', 'report')->name('report')->middleware('can:pos.use');
        Route::post('/{shift}/close', 'close')->name('close')->middleware('can:shifts.manage');
    });

    Route::prefix('customers')->name('customers.')->group(function () {
        Route::get('/', [AdminCustomerController::class, 'index'])->name('index')->middleware('can:customers.view');

        Route::middleware('can:customers.manage')->group(function () {
            Route::post('/', [AdminCustomerController::class, 'store'])->name('store');
            Route::put('/{customer}', [AdminCustomerController::class, 'update'])->name('update');
        });
        Route::post('/{customer}/points', [AdminCustomerController::class, 'adjustPoints'])->name('points')->middleware('can:customers.points');
        Route::post('/{customer}/due', [AdminCustomerController::class, 'collectDue'])->name('due')->middleware('can:customers.manage');

        Route::prefix('groups')->name('groups.')->middleware('can:customers.groups')->group(function () {
            Route::post('/', [AdminCustomerGroupController::class, 'store'])->name('store');
            Route::put('/{group}', [AdminCustomerGroupController::class, 'update'])->name('update');
        });
    });

    Route::prefix('reports')->name('reports.')->middleware('can:reports.view')->group(function () {
        Route::get('/', [AdminReportsController::class, 'index'])->name('index');
        Route::get('/export', [AdminReportsController::class, 'export'])->name('export')->middleware('throttle:exports');
    });

    Route::prefix('billing')->name('billing.')->middleware('can:billing.manage')->group(function () {
        Route::get('/', [AdminBillingController::class, 'index'])->name('index');
        Route::middleware('throttle:billing')->group(function () {
            Route::post('/pay-now', [AdminBillingController::class, 'payNow'])->name('pay-now');
            Route::post('/change-plan', [AdminBillingController::class, 'changePlan'])->name('change-plan');
            Route::post('/manual-payment', [AdminBillingController::class, 'submitManualPayment'])->name('manual-payment');
        });
        Route::get('/manual-payment/{submission}/screenshot', [AdminBillingController::class, 'screenshot'])->name('manual-payment.screenshot');
        Route::get('/invoices/{payment}', [AdminBillingController::class, 'invoice'])->name('invoice');
        Route::post('/reminders', [AdminBillingController::class, 'updateReminders'])->name('reminders');
    });

    Route::prefix('staff')->name('staff.')->group(function () {
        Route::get('/', [AdminStaffController::class, 'index'])->name('index')->middleware('can:staff.view');

        Route::middleware('can:staff.manage')->group(function () {
            Route::post('/', [AdminStaffController::class, 'invite'])->name('invite');
            Route::put('/{staff}/role', [AdminStaffController::class, 'updateRole'])->name('role');
            Route::put('/{staff}/branches', [AdminStaffController::class, 'reassignBranches'])->name('branches');
            Route::post('/{staff}/suspend', [AdminStaffController::class, 'suspend'])->name('suspend');
            Route::post('/{staff}/reactivate', [AdminStaffController::class, 'reactivate'])->name('reactivate');
            Route::post('/{staff}/resend-invite', [AdminStaffController::class, 'resendInvite'])->name('resend-invite');
            Route::delete('/{staff}', [AdminStaffController::class, 'remove'])->name('remove');
        });
    });

    Route::prefix('settings')->name('settings.')->middleware('can:settings.manage')->group(function () {
        Route::get('/', [AdminSettingsController::class, 'index'])->name('index');
        Route::post('/profile', [AdminSettingsController::class, 'updateProfile'])->name('profile');
        Route::post('/receipt', [AdminSettingsController::class, 'updateReceipt'])->name('receipt');
        Route::post('/tax', [AdminSettingsController::class, 'updateTax'])->name('tax');
        Route::post('/loyalty', [AdminSettingsController::class, 'updateLoyalty'])->name('loyalty');
        Route::post('/localization', [AdminSettingsController::class, 'updateLocalization'])->name('localization');
        Route::post('/notifications', [AdminSettingsController::class, 'updateNotifications'])->name('notifications');
        Route::get('/export', [AdminSettingsController::class, 'exportData'])->name('export')->middleware('throttle:exports');
    });

    Route::prefix('branches')->name('branches.')->group(function () {
        Route::get('/', [AdminBranchController::class, 'index'])->name('index')->middleware('can:branches.view');

        Route::middleware('can:branches.manage')->group(function () {
            Route::post('/', [AdminBranchController::class, 'store'])->name('store');
            Route::put('/{branch}', [AdminBranchController::class, 'update'])->name('update');
            Route::post('/{branch}/deactivate', [AdminBranchController::class, 'deactivate'])->name('deactivate');
            Route::post('/{branch}/reactivate', [AdminBranchController::class, 'reactivate'])->name('reactivate');
        });

        Route::middleware('can:transfers.decide')->group(function () {
            Route::post('/transfers/{transferRequest}/approve', [AdminBranchController::class, 'approveTransfer'])->name('transfers.approve');
            Route::post('/transfers/{transferRequest}/reject', [AdminBranchController::class, 'rejectTransfer'])->name('transfers.reject');
        });
    });
});

require __DIR__.'/auth.php';
require __DIR__.'/platform.php';
