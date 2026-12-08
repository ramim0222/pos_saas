<?php

namespace App\Platform;

use App\Models\ActivityLog;
use App\Models\PlatformAdmin;
use App\Models\PlatformAuditLog;
use App\Models\Store;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

/**
 * Lets a platform team member see a store exactly as its owner does, to help
 * with support. Every session is:
 *
 * - tied to the signed-in platform account (signing out of /platform ends it);
 * - given a reason, written to the platform audit log and to the store's own
 *   activity log, so the owner can see who came in and why;
 * - limited to MINUTES, after which the next request ends it;
 * - unable to change the owner's password, email or account, pay, change the
 *   plan, or manage staff (see HandleImpersonation).
 *
 * It signs in on the "web" guard without touching the owner's remember token,
 * so the owner's own devices stay signed in.
 */
class Impersonation
{
    public const SESSION_KEY = 'impersonation';

    public const MINUTES = 60;

    public static function current(): ?array
    {
        return session(self::SESSION_KEY);
    }

    /** Text added to store activity log entries made during a session. */
    public static function suffix(): string
    {
        $session = self::current();

        return $session ? " (by Dokan support: {$session['admin_name']})" : '';
    }

    public static function start(Request $request, PlatformAdmin $admin, Store $store, string $reason): User
    {
        $owner = $store->owner;

        if (! $owner || (int) $owner->store_id !== (int) $store->id) {
            throw new RuntimeException('This store has no owner account to sign in as.');
        }

        if ($owner->staff_status !== 'active') {
            throw new RuntimeException('The owner account is not active.');
        }

        if (self::current()) {
            self::end($request, 'replaced');
        }

        // Set before signing in, so the login listener knows this is a support session.
        $request->session()->put(self::SESSION_KEY, [
            'admin_id' => $admin->id,
            'admin_name' => $admin->name,
            'user_id' => $owner->id,
            'store_id' => $store->id,
            'store_name' => $store->name,
            'reason' => $reason,
            'started_at' => now()->timestamp,
            'expires_at' => now()->addMinutes(self::MINUTES)->timestamp,
        ]);

        Auth::guard('web')->login($owner);

        PlatformAuditLog::record(
            'impersonation.started',
            "Signed in as {$owner->name} ({$owner->email}). Reason: {$reason}",
            $store,
            ['user_id' => $owner->id, 'reason' => $reason],
            $admin,
        );

        ActivityLog::create([
            'store_id' => $store->id,
            'user_id' => $owner->id,
            'action' => 'support.access',
            'description' => mb_strimwidth("Dokan support ({$admin->name}) signed in to your account. Reason: {$reason}", 0, 250, '…'),
            'ip_address' => $request->ip(),
        ]);

        return $owner;
    }

    /**
     * Ends the session (if any) and signs out of the store admin. Returns the
     * store ID it was for.
     */
    public static function end(Request $request, string $why = 'ended'): ?int
    {
        $session = $request->session()->pull(self::SESSION_KEY);

        if (! $session) {
            return null;
        }

        // logoutCurrentDevice() leaves the owner's remember token alone.
        if (Auth::guard('web')->id() === $session['user_id']) {
            Auth::guard('web')->logoutCurrentDevice();
        }

        $minutes = max(1, (int) ceil((now()->timestamp - $session['started_at']) / 60));
        $how = match ($why) {
            'expired' => 'timed out',
            'signed_out' => 'ended by signing out of the platform',
            'replaced' => 'replaced by a new session',
            default => 'ended',
        };

        PlatformAuditLog::create([
            'platform_admin_id' => PlatformAdmin::whereKey($session['admin_id'])->exists() ? $session['admin_id'] : null,
            'store_id' => Store::whereKey($session['store_id'])->exists() ? $session['store_id'] : null,
            'action' => 'impersonation.ended',
            'description' => "Session as the owner of {$session['store_name']} {$how} after {$minutes} min.",
            'meta' => ['user_id' => $session['user_id'], 'why' => $why, 'minutes' => $minutes],
            'ip_address' => $request->ip(),
        ]);

        if (User::whereKey($session['user_id'])->exists()) {
            ActivityLog::create([
                'store_id' => $session['store_id'],
                'user_id' => $session['user_id'],
                'action' => 'support.access',
                'description' => "Dokan support ({$session['admin_name']}) signed out after {$minutes} min.",
                'ip_address' => $request->ip(),
            ]);
        }

        return (int) $session['store_id'];
    }
}
