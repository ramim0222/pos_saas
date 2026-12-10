<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('Profile/Edit', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => session('status'),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return Redirect::route('profile.edit');
    }

    /** English or Bangla, for this person only. */
    public function language(Request $request): RedirectResponse
    {
        $validated = $request->validate(['locale' => ['required', 'in:en,bn']]);
        $request->user()->forceFill(['locale' => $validated['locale']])->save();
        $request->session()->put('locale', $validated['locale']);

        return back();
    }

    /** The website's language switch for visitors who aren't signed in. */
    public function guestLanguage(Request $request): RedirectResponse
    {
        $validated = $request->validate(['locale' => ['required', 'in:en,bn']]);
        $request->session()->put('locale', $validated['locale']);

        return back();
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        // Deleting the owner would cascade away the store's subscription,
        // billing history and settings while leaving its data ownerless.
        if ($user->role === 'owner') {
            throw ValidationException::withMessages([
                'password' => __('The store owner account cannot be deleted here. Contact support to close your store.'),
            ]);
        }

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
