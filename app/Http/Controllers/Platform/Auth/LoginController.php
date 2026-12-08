<?php

namespace App\Http\Controllers\Platform\Auth;

use App\Http\Controllers\Controller;
use App\Models\PlatformAdmin;
use App\Models\PlatformAuditLog;
use App\Platform\Impersonation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Platform sign-in, step one: email and password. Accounts with 2FA go on to
 * the code page and are only signed in there; accounts without it are signed
 * in and sent to set it up before anything else opens.
 */
class LoginController extends Controller
{
    public const PENDING_KEY = 'platform.login.pending';

    public function create(Request $request): Response
    {
        return Inertia::render('Platform/Auth/Login', [
            'status' => $request->session()->get('status'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        $key = 'platform-login:'.Str::lower($credentials['email']).'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages([
                'email' => trans('auth.throttle', ['seconds' => $seconds = RateLimiter::availableIn($key), 'minutes' => ceil($seconds / 60)]),
            ]);
        }

        $admin = PlatformAdmin::where('email', $credentials['email'])->first();

        if (! $admin || ! Hash::check($credentials['password'], $admin->password)) {
            RateLimiter::hit($key, 300);

            throw ValidationException::withMessages(['email' => trans('auth.failed')]);
        }

        RateLimiter::clear($key);

        if (! $admin->is_active) {
            throw ValidationException::withMessages(['email' => 'This account has been disabled.']);
        }

        if ($admin->hasTwoFactor()) {
            $request->session()->put(self::PENDING_KEY, ['id' => $admin->id, 'at' => now()->timestamp]);

            return redirect()->route('platform.two-factor.challenge');
        }

        self::signIn($request, $admin, 'Signed in (no authenticator app yet)');

        return redirect()->route('platform.two-factor.setup');
    }

    public function destroy(Request $request): RedirectResponse
    {
        Impersonation::end($request, 'signed_out');

        PlatformAuditLog::record('logout', 'Signed out');
        Auth::guard('platform')->logout();

        // A fresh session ID and CSRF token, without signing anyone else out.
        $request->session()->regenerate(true);
        $request->session()->regenerateToken();

        return redirect()->route('platform.login');
    }

    public static function signIn(Request $request, PlatformAdmin $admin, string $description): void
    {
        Auth::guard('platform')->login($admin);
        $request->session()->forget(self::PENDING_KEY);
        $request->session()->regenerate();

        $admin->forceFill(['last_login_at' => now()])->save();
        PlatformAuditLog::record('login', $description, admin: $admin);
    }
}
