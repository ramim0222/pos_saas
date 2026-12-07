<?php

namespace App\Support;

/**
 * Single source for plan prices and limits until the plans table lands (Phase 4).
 * 'yearly' is the full price for twelve months. Enterprise is quoted by sales.
 * A null limit means unlimited.
 */
class Plans
{
    public const ALL = [
        'Starter' => ['monthly' => 999, 'yearly' => 9990, 'branches' => 1, 'staff' => 2],
        'Pro' => ['monthly' => 2499, 'yearly' => 24990, 'branches' => 5, 'staff' => 15],
        'Enterprise' => ['monthly' => null, 'yearly' => null, 'branches' => null, 'staff' => null],
    ];

    public const SELF_SERVE = ['Starter', 'Pro'];

    public const TRIAL_PLAN = 'Starter';

    public const TRIAL_DAYS = 14;

    public static function price(string $plan, string $cycle): ?int
    {
        return self::ALL[$plan][$cycle] ?? null;
    }

    public static function limit(?string $plan, string $resource): ?int
    {
        return self::ALL[$plan ?? self::TRIAL_PLAN][$resource] ?? null;
    }
}
