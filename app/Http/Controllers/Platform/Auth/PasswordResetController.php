<?php

namespace App\Http\Controllers\Platform\Auth;

use App\Http\Controllers\Controller;
use App\Models\PlatformAdmin;
use App\Models\PlatformAuditLog;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Forgot password" and the link new team members get. Setting a password
 * does not sign in or skip 2FA: the code is still asked for at sign-in.
 */
class PasswordResetController extends Controller
{
    public function request(): Response
    {
        return Inertia::render('Platform/Auth/ForgotPassword', [
            'status' => session('status'),
        ]);
    }

    public function email(Request $request): RedirectResponse
    {
        $request->validate(['email' => ['required', 'email']]);

        Password::broker('platform_admins')->sendResetLink($request->only('email'));

        // Same answer whether or not the address has an account.
        return back()->with('status', 'If that address has a platform account, a link is on its way.');
    }

    public function edit(Request $request, string $token): Response
    {
        return Inertia::render('Platform/Auth/ResetPassword', [
            'email' => $request->query('email'),
            'token' => $token,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $request->validate([
            'token' => ['required'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', PasswordRule::min(12)],
        ]);

        $status = Password::broker('platform_admins')->reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (PlatformAdmin $admin) use ($request) {
                $admin->forceFill([
                    'password' => $request->password,
                    'remember_token' => Str::random(60),
                ])->save();

                PlatformAuditLog::record('password.reset', 'Set a new password from an email link', admin: $admin);
                event(new PasswordReset($admin));
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => [trans($status)]]);
        }

        return redirect()->route('platform.login')->with('status', 'Password set. You can sign in now.');
    }
}
