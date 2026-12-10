<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Activity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Landing page for the signed link in a staff invitation email.
 * The `signed` middleware rejects tampered or expired links.
 */
class InvitationController extends Controller
{
    public function show(Request $request, User $user): Response|RedirectResponse
    {
        App::setLocale($user->preferredLocale());

        if ($user->staff_status !== 'invited') {
            return redirect()->route('login')->with('status', __('This invitation has already been used. Sign in instead.'));
        }

        return Inertia::render('Auth/AcceptInvitation', [
            'name' => $user->name,
            'email' => $user->email,
            'storeName' => $user->store?->name,
            'language' => $user->preferredLocale(),
            // The signed URL authorises the POST as well.
            'action' => $request->fullUrl(),
        ]);
    }

    public function accept(Request $request, User $user): RedirectResponse
    {
        App::setLocale($user->preferredLocale());

        if ($user->staff_status !== 'invited') {
            return redirect()->route('login')->with('status', __('This invitation has already been used. Sign in instead.'));
        }

        $validated = $request->validate([
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);

        $user->forceFill([
            'password' => Hash::make($validated['password']),
            'staff_status' => 'active',
            // They proved they own the address by opening the emailed link.
            'email_verified_at' => $user->email_verified_at ?? now(),
        ])->save();

        Activity::log('staff.accept_invite', 'Accepted the invitation and set a password', $user);

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('admin.dashboard');
    }
}
