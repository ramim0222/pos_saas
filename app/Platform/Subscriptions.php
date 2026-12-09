<?php

namespace App\Platform;

use App\Support\Local;
use App\Models\Subscription;

/**
 * Cross-store subscription helpers for the platform admin.
 */
class Subscriptions
{
    /**
     * Moves on subscriptions whose dates have passed (normally billing:run
     * does this hourly), so lists and filters by status are right even if
     * the scheduler hasn't run. Only touches rows that are behind.
     */
    public static function catchUp(): void
    {
        $today = Local::businessToday();

        Subscription::acrossStores()
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->whereIn('status', ['trial', 'active'])->whereDate('current_period_end', '<=', $today))
                ->orWhere(fn ($q) => $q->where('status', 'grace')->whereDate('grace_ends_at', '<=', $today)))
            ->each(fn (Subscription $subscription) => $subscription->advance($today));
    }

    public static function statusLabel(?string $status): string
    {
        return match ($status) {
            'trial' => 'Trial',
            'active' => 'Active',
            'grace' => 'Grace period',
            'suspended' => 'Read-only',
            default => 'No subscription',
        };
    }
}
