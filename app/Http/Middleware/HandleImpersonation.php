<?php

namespace App\Http\Middleware;

use App\Platform\Impersonation;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps a support session (a platform admin signed in as a store owner) in
 * bounds. Runs on every web request while one is active.
 */
class HandleImpersonation
{
    /** Writes that stay with the real owner. */
    private const BLOCKED = [
        'profile.update',
        // The owner's own language choice is theirs to make.
        'profile.language',
        'profile.destroy',
        'password.update',
        'admin.billing.pay-now',
        'admin.billing.change-plan',
        'admin.billing.manual-payment',
        'admin.staff.*',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $session = Impersonation::current();

        if (! $session) {
            return $next($request);
        }

        $admin = Auth::guard('platform')->user();
        $stillValid = $admin
            && $admin->is_active
            && $admin->id === $session['admin_id']
            && Auth::guard('web')->id() === $session['user_id'];
        $expired = now()->timestamp >= $session['expires_at'];

        if (! $stillValid || $expired) {
            $storeId = Impersonation::end($request, $expired ? 'expired' : 'signed_out');

            if ($request->routeIs('platform.*')) {
                return $next($request);
            }

            return $admin
                ? redirect()->route('platform.stores.show', $storeId)->with('status', $expired ? 'Support session timed out.' : 'Support session ended.')
                : redirect()->route('platform.login');
        }

        // "Log out" in the store admin ends the support session, not the platform one.
        if ($request->routeIs('logout')) {
            $storeId = Impersonation::end($request);

            return redirect()->route('platform.stores.show', $storeId)->with('status', 'Support session ended.');
        }

        if (! $request->isMethodSafe() && $request->routeIs(...self::BLOCKED)) {
            $message = 'Not available while signed in as the owner from Dokan support.';

            return $request->expectsJson()
                ? response()->json(['message' => $message], 403)
                : back()->withErrors(['status' => $message]);
        }

        return $next($request);
    }
}
