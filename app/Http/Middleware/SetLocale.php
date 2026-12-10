<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * Server text (validation errors, flash messages, emails sent during the
 * request) in the signed-in person's own language: users.locale, 'en' or
 * 'bn' (Phase 12). Guests and the platform team see English.
 */
class SetLocale
{
    public const SUPPORTED = ['en', 'bn'];

    public function handle(Request $request, Closure $next): Response
    {
        $locale = $request->routeIs('platform.*') ? 'en' : ($request->user()?->locale ?: 'en');
        App::setLocale(in_array($locale, self::SUPPORTED, true) ? $locale : 'en');

        return $next($request);
    }
}
