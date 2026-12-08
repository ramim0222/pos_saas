<?php

namespace App\Support;

use App\Models\Plan;
use Illuminate\Support\Collection;

/**
 * Reads plans from the plans table, the single source for prices and limits.
 * 'yearly' is the full price for twelve months. A null price means the plan
 * is quoted by sales; a null limit means unlimited.
 */
class Plans
{
    public const TRIAL_PLAN = 'Starter';

    public const TRIAL_DAYS = 14;

    /** Days of full access after a period ends without payment. Then the store is read-only. */
    public const GRACE_DAYS = 7;

    /**
     * Loaded once per request or queued job (the scoped 'plans.all' binding
     * in AppServiceProvider, so long-running workers don't keep old prices).
     *
     * @return Collection<string, Plan> keyed by name, in display order
     */
    public static function all(): Collection
    {
        return app('plans.all');
    }

    public static function flush(): void
    {
        app()->forgetInstance('plans.all');
    }

    public static function find(?string $name): ?Plan
    {
        return $name === null ? null : self::all()->get($name);
    }

    public static function names(): array
    {
        return self::all()->keys()->all();
    }

    public static function isSelfServe(?string $name): bool
    {
        return (bool) self::find($name)?->self_serve;
    }

    public static function price(?string $plan, string $cycle): ?int
    {
        $model = self::find($plan);

        return $cycle === 'yearly' ? $model?->yearly_price : $model?->monthly_price;
    }

    public static function limit(?string $plan, string $resource): ?int
    {
        $model = self::find($plan ?? self::TRIAL_PLAN);

        return match ($resource) {
            'branches' => $model?->max_branches,
            'staff' => $model?->max_staff,
            default => null,
        };
    }

    /** Higher is a bigger plan; plans priced by sales rank above all others. */
    public static function rank(?string $plan): int
    {
        $model = self::find($plan);

        return $model ? (int) $model->sort_order : 0;
    }

    public static function forDisplay(): array
    {
        return self::all()->map(fn (Plan $plan) => $plan->toPublicArray())->values()->all();
    }
}
