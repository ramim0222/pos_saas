<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * Server text (validation errors, flash messages, emails sent during the
 * request) in the signed-in person's own language: users.locale, 'en' or
 * 'bn' (Phase 12). Visitors who aren't signed in choose on the website; it is
 * kept in their session and becomes their account's language if they sign up.
 * The platform team sees English.
 */
class SetLocale
{
    public const SUPPORTED = ['en', 'bn'];

    public function handle(Request $request, Closure $next): Response
    {
        App::setLocale($request->routeIs('platform.*') ? 'en' : self::for($request));

        return $next($request);
    }

    /** The language of this request: the person's own, else the one chosen on the website. */
    public static function for(Request $request): string
    {
        $user = $request->user();
        $locale = $user instanceof User ? $user->locale : ($request->hasSession() ? $request->session()->get('locale') : null);

        return in_array($locale, self::SUPPORTED, true) ? $locale : 'en';
    }
}
