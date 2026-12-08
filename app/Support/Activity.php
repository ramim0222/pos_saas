<?php

namespace App\Support;

use App\Models\ActivityLog;
use App\Models\User;
use App\Platform\Impersonation;
use Illuminate\Support\Facades\Auth;

/**
 * Writes the store's activity log. Does nothing without a signed-in store user
 * (seeders, console), so demo data and jobs don't fill the log.
 */
class Activity
{
    public static function log(string $action, string $description, ?User $user = null): void
    {
        $user ??= Auth::user();

        if (! $user || ! $user->store_id) {
            return;
        }

        ActivityLog::create([
            'store_id' => $user->store_id,
            'user_id' => $user->id,
            'action' => $action,
            'description' => mb_strimwidth($description.Impersonation::suffix(), 0, 250, '…'),
            'ip_address' => request()?->ip(),
        ]);
    }
}
