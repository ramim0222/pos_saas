<?php

namespace App\Http\Controllers\Platform\Auth;

use App\Http\Controllers\Controller;
use App\Models\PlatformAdmin;
use App\Models\PlatformAuditLog;
use App\Platform\TwoFactor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Authenticator-app codes: the sign-in challenge (step two), and connecting
 * an app, which every platform account must do before using the admin.
 */
class TwoFactorController extends Controller
{
    private const SETUP_SECRET_KEY = 'platform.two-factor.secret';

    /** A password check is good for this long before the code must be entered. */
    private const PENDING_SECONDS = 300;

    public function __construct(private readonly TwoFactor $twoFactor) {}

    public function challenge(Request $request): Response|RedirectResponse
    {
        if (! $this->pendingAdmin($request)) {
            return redirect()->route('platform.login');
        }

        return Inertia::render('Platform/Auth/TwoFactorChallenge');
    }

    public function verify(Request $request): RedirectResponse
    {
        $admin = $this->pendingAdmin($request);

        if (! $admin) {
            return redirect()->route('platform.login')->withErrors(['email' => 'Please sign in again.']);
        }

        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:20'],
            'recovery_code' => ['nullable', 'string', 'max:40'],
        ]);

        $key = "platform-2fa:{$admin->id}";
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages([
                'code' => 'Too many attempts. Try again in '.RateLimiter::availableIn($key).' seconds.',
            ]);
        }

        $usedRecovery = filled($data['recovery_code'] ?? null);
        $valid = $usedRecovery
            ? $this->twoFactor->useRecoveryCode($admin, $data['recovery_code'])
            : $this->twoFactor->verify($admin, $admin->two_factor_secret, $data['code'] ?? '');

        if (! $valid) {
            RateLimiter::hit($key, 300);

            throw ValidationException::withMessages([
                $usedRecovery ? 'recovery_code' : 'code' => $usedRecovery ? 'That recovery code is not valid.' : 'That code is not valid.',
            ]);
        }

        RateLimiter::clear($key);

        if (! $admin->is_active) {
            return redirect()->route('platform.login')->withErrors(['email' => 'This account has been disabled.']);
        }

        LoginController::signIn($request, $admin, $usedRecovery
            ? 'Signed in with a recovery code ('.count($admin->two_factor_recovery_codes ?? []).' left)'
            : 'Signed in');

        // The intended URL is shared with the store sign-in; only follow it within /platform.
        $intended = (string) $request->session()->pull('url.intended');

        return redirect(str_starts_with((string) parse_url($intended, PHP_URL_PATH), '/platform') ? $intended : route('platform.dashboard'));
    }

    public function setup(Request $request): Response|RedirectResponse
    {
        $admin = Auth::guard('platform')->user();

        if ($admin->hasTwoFactor()) {
            return redirect()->route('platform.dashboard');
        }

        $secret = $request->session()->get(self::SETUP_SECRET_KEY);
        if (! $secret) {
            $secret = $this->twoFactor->newSecret();
            $request->session()->put(self::SETUP_SECRET_KEY, $secret);
        }

        return Inertia::render('Platform/Auth/TwoFactorSetup', [
            'qrCode' => $this->twoFactor->qrCodeSvg($admin, $secret),
            'secret' => trim(chunk_split($secret, 4, ' ')),
        ]);
    }

    public function confirm(Request $request): RedirectResponse
    {
        $admin = Auth::guard('platform')->user();
        $secret = $request->session()->get(self::SETUP_SECRET_KEY);

        if ($admin->hasTwoFactor() || ! $secret) {
            return redirect()->route('platform.two-factor.setup');
        }

        $request->validate(['code' => ['required', 'string', 'max:20']]);

        if (! $this->twoFactor->verify($admin, $secret, $request->input('code'))) {
            throw ValidationException::withMessages(['code' => 'That code is not valid. Check the time on your phone and try the newest code.']);
        }

        $codes = $this->twoFactor->newRecoveryCodes();
        $admin->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => $codes,
            'two_factor_confirmed_at' => now(),
        ])->save();
        $request->session()->forget(self::SETUP_SECRET_KEY);

        PlatformAuditLog::record('two_factor.enabled', 'Connected an authenticator app');

        return redirect()->route('platform.account')
            ->with('status', 'Authenticator app connected')
            ->with('recovery_codes', $codes);
    }

    private function pendingAdmin(Request $request): ?PlatformAdmin
    {
        $pending = $request->session()->get(LoginController::PENDING_KEY);

        if (! $pending || now()->timestamp - $pending['at'] > self::PENDING_SECONDS) {
            $request->session()->forget(LoginController::PENDING_KEY);

            return null;
        }

        $admin = PlatformAdmin::find($pending['id']);

        return $admin?->hasTwoFactor() ? $admin : null;
    }
}
