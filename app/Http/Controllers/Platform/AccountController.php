<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\PlatformAuditLog;
use App\Platform\TwoFactor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The signed-in team member's own password and recovery codes. Recovery
 * codes are shown once, right after they are made.
 */
class AccountController extends Controller
{
    public function show(Request $request): Response
    {
        $admin = Auth::guard('platform')->user();

        return Inertia::render('Platform/Account', [
            'account' => [
                'name' => $admin->name,
                'email' => $admin->email,
                'role' => $admin->role,
                'two_factor_since' => $admin->two_factor_confirmed_at?->format('d M Y'),
                'recovery_codes_left' => count($admin->two_factor_recovery_codes ?? []),
            ],
            'recoveryCodes' => $request->session()->get('recovery_codes'),
        ]);
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password:platform'],
            'password' => ['required', 'confirmed', Password::min(12)],
        ]);

        Auth::guard('platform')->user()->forceFill(['password' => $data['password']])->save();
        PlatformAuditLog::record('password.changed', 'Changed their password');

        return back()->with('status', 'Password changed');
    }

    public function regenerateRecoveryCodes(Request $request, TwoFactor $twoFactor): RedirectResponse
    {
        $request->validate(['current_password' => ['required', 'current_password:platform']]);

        $codes = $twoFactor->newRecoveryCodes();
        Auth::guard('platform')->user()->forceFill(['two_factor_recovery_codes' => $codes])->save();
        PlatformAuditLog::record('two_factor.recovery_codes', 'Made new recovery codes (the old ones stopped working)');

        return back()->with('status', 'New recovery codes made')->with('recovery_codes', $codes);
    }
}
