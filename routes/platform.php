<?php

use App\Http\Controllers\Platform\AccountController;
use App\Http\Controllers\Platform\ActivityController;
use App\Http\Controllers\Platform\Auth\LoginController;
use App\Http\Controllers\Platform\Auth\PasswordResetController;
use App\Http\Controllers\Platform\Auth\TwoFactorController;
use App\Http\Controllers\Platform\DashboardController;
use App\Http\Controllers\Platform\ImpersonationController;
use App\Http\Controllers\Platform\InboxController;
use App\Http\Controllers\Platform\PaymentController;
use App\Http\Controllers\Platform\PlanController;
use App\Http\Controllers\Platform\StoreController;
use App\Http\Controllers\Platform\TeamController;
use Illuminate\Support\Facades\Route;

/*
 * The Dokan team's admin. Separate accounts (guard "platform"), mandatory
 * authenticator-app 2FA, and every change written to the platform audit log.
 * Store data is read across stores here, so controllers use acrossStores().
 */
Route::prefix('platform')->name('platform.')->group(function () {
    Route::middleware('guest:platform')->group(function () {
        Route::get('/login', [LoginController::class, 'create'])->name('login');
        Route::post('/login', [LoginController::class, 'store'])->name('login.store');
        Route::get('/two-factor-challenge', [TwoFactorController::class, 'challenge'])->name('two-factor.challenge');
        Route::post('/two-factor-challenge', [TwoFactorController::class, 'verify'])->name('two-factor.verify');
        Route::get('/forgot-password', [PasswordResetController::class, 'request'])->name('password.request');
        Route::post('/forgot-password', [PasswordResetController::class, 'email'])->name('password.email')->middleware('throttle:6,1');
        Route::get('/reset-password/{token}', [PasswordResetController::class, 'edit'])->name('password.reset');
        Route::post('/reset-password', [PasswordResetController::class, 'update'])->name('password.store')->middleware('throttle:6,1');
    });

    Route::middleware(['auth:platform', 'platform'])->group(function () {
        Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');
        Route::get('/two-factor/setup', [TwoFactorController::class, 'setup'])->name('two-factor.setup');
        Route::post('/two-factor/setup', [TwoFactorController::class, 'confirm'])->name('two-factor.setup.confirm')->middleware('throttle:10,1');

        Route::get('/', [DashboardController::class, 'index'])->name('dashboard');

        Route::prefix('stores')->name('stores.')->controller(StoreController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/{store}', 'show')->name('show');
            Route::post('/{store}/impersonate', 'impersonate')->name('impersonate');
            Route::put('/{store}/subscription', 'updateSubscription')->name('subscription')->middleware('platform:admin');
            Route::delete('/{store}', 'destroy')->name('destroy')->middleware(['platform:admin', 'throttle:6,1']);
        });

        Route::prefix('payments')->name('payments.')->controller(PaymentController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/manual/{submission}/screenshot', 'screenshot')->name('manual.screenshot')->whereNumber('submission');
            Route::post('/manual/{submission}/approve', 'approve')->name('manual.approve')->whereNumber('submission');
            Route::post('/manual/{submission}/reject', 'reject')->name('manual.reject')->whereNumber('submission');
        });

        Route::get('/plans', [PlanController::class, 'index'])->name('plans.index');
        Route::put('/plans/{plan}', [PlanController::class, 'update'])->name('plans.update')->middleware('platform:admin');

        Route::prefix('inbox')->name('inbox.')->controller(InboxController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/{message}/read', 'read')->name('read');
            Route::post('/{message}/unread', 'unread')->name('unread');
            Route::post('/{message}/archive', 'archive')->name('archive');
            Route::post('/{message}/restore', 'restore')->name('restore');
        });

        Route::prefix('team')->name('team.')->controller(TeamController::class)->group(function () {
            Route::get('/', 'index')->name('index');

            Route::middleware('platform:admin')->group(function () {
                Route::post('/', 'store')->name('store');
                Route::put('/{member}', 'update')->name('update');
                Route::post('/{member}/password-link', 'sendPasswordLink')->name('password-link');
                Route::post('/{member}/reset-two-factor', 'resetTwoFactor')->name('reset-two-factor');
            });
        });

        Route::get('/activity', [ActivityController::class, 'index'])->name('activity.index');

        Route::get('/account', [AccountController::class, 'show'])->name('account');
        Route::put('/account/password', [AccountController::class, 'updatePassword'])->name('account.password');
        Route::post('/account/recovery-codes', [AccountController::class, 'regenerateRecoveryCodes'])->name('account.recovery-codes');
    });
});

// Ends a support session from the banner in the store admin.
Route::post('/impersonation/stop', [ImpersonationController::class, 'stop'])->name('impersonation.stop');
