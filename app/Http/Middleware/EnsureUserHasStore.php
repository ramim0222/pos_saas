<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The store admin is only for members of a store. Platform staff have no
 * store and get their own area in Phase 5.
 */
class EnsureUserHasStore
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_if(! $request->user()?->store_id, 403, 'This account does not belong to a store.');

        return $next($request);
    }
}
