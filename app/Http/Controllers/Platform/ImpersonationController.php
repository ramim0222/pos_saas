<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Platform\Impersonation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * "End session" on the support banner in the store admin.
 */
class ImpersonationController extends Controller
{
    public function stop(Request $request): RedirectResponse
    {
        $storeId = Impersonation::end($request);

        return $storeId
            ? redirect()->route('platform.stores.show', $storeId)->with('status', 'Support session ended')
            : redirect()->route('platform.dashboard');
    }
}
