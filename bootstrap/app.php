<?php

use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\EnsurePlatformAdmin;
use App\Http\Middleware\EnsureSubscriptionAllowsWrites;
use App\Http\Middleware\EnsureUserHasStore;
use App\Http\Middleware\HandleImpersonation;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
use App\Ops\ErrorAlerts;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(prepend: [
            SecurityHeaders::class,
        ]);
        $middleware->web(append: [
            EnsureAccountIsActive::class,
            SetLocale::class,
            HandleImpersonation::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        $middleware->alias([
            'store' => EnsureUserHasStore::class,
            'subscription' => EnsureSubscriptionAllowsWrites::class,
            'platform' => EnsurePlatformAdmin::class,
        ]);

        // /platform has its own sign-in page and home.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->routeIs('platform.*') ? route('platform.login') : route('login'));
        $middleware->redirectUsersTo(fn (Request $request) => $request->routeIs('platform.*') ? route('platform.dashboard') : '/');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Server errors also go to the ops address (config/monitoring.php).
        $exceptions->report(function (Throwable $e) {
            app(ErrorAlerts::class)->notify($e);
        });
    })->create();
