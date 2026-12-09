<?php

namespace App\Http\Middleware;

use App\Models\Subscription;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A store whose subscription has lapsed past its grace period is read-only:
 * everything can still be viewed and exported, but nothing can be changed
 * until the owner renews. Billing stays open, and so does closing a till
 * shift, so the drawer can still be counted.
 */
class EnsureSubscriptionAllowsWrites
{
    private const ALWAYS_ALLOWED = [
        'admin.billing.*',
        'admin.notifications.*',
        // Sales made offline before the store went read-only (the controller checks the time).
        'admin.pos.sync',
        // A till reporting the sales it still holds changes nothing in the store.
        'admin.pos.device',
        'admin.pos.shift.close',
        'admin.shifts.close',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->store_id) {
            return $next($request);
        }

        $subscription = Subscription::current();
        $subscription->advance();
        $request->attributes->set('subscription', $subscription);

        if (! $subscription->isReadOnly() || $request->isMethodSafe() || $request->routeIs(...self::ALWAYS_ALLOWED)) {
            return $next($request);
        }

        $message = 'Your subscription has ended, so the store is read-only. '
            .($request->user()->can('billing.manage')
                ? 'Renew on the Billing page to make changes again.'
                : 'Ask the store owner to renew to make changes again.');

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 402);
        }

        return back()->withErrors(['billing' => $message]);
    }
}
