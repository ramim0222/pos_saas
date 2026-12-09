<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(prepend: [
            \App\Http\Middleware\SecurityHeaders::class,
        ]);
        $middleware->web(append: [
            \App\Http\Middleware\EnsureAccountIsActive::class,
            \App\Http\Middleware\HandleImpersonation::class,
            \App\Http\Middleware\HandleInertiaRequests::class,
            \Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::class,
        ]);

        $middleware->alias([
            'store' => \App\Http\Middleware\EnsureUserHasStore::class,
            'subscription' => \App\Http\Middleware\EnsureSubscriptionAllowsWrites::class,
            'platform' => \App\Http\Middleware\EnsurePlatformAdmin::class,
        ]);

        // /platform has its own sign-in page and home.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->routeIs('platform.*') ? route('platform.login') : route('login'));
        $middleware->redirectUsersTo(fn (Request $request) => $request->routeIs('platform.*') ? route('platform.dashboard') : '/');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Server errors also go to the ops address (config/monitoring.php).
        $exceptions->report(function (Throwable $e) {
            app(\App\Ops\ErrorAlerts::class)->notify($e);
        });
    })->create();
