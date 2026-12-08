<?php

namespace App\Http\Middleware;

use App\Platform\Impersonation;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs after auth:platform on every platform page.
 *
 * - A disabled account is signed out on its next request.
 * - Until an authenticator app is connected, the only page is the 2FA setup.
 * - "platform:admin" limits a route to the admin role.
 */
class EnsurePlatformAdmin
{
    public function handle(Request $request, Closure $next, ?string $role = null): Response
    {
        $admin = Auth::guard('platform')->user();

        if (! $admin->is_active) {
            Impersonation::end($request, 'signed_out');
            Auth::guard('platform')->logout();
            $request->session()->regenerate(true);

            return redirect()->route('platform.login')->withErrors(['email' => 'This account has been disabled.']);
        }

        if (! $admin->hasTwoFactor() && ! $request->routeIs('platform.two-factor.setup*', 'platform.logout')) {
            return redirect()->route('platform.two-factor.setup');
        }

        if ($role === 'admin' && ! $admin->isAdmin()) {
            abort(403, 'Only platform admins can do this.');
        }

        return $next($request);
    }
}
