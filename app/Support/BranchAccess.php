<?php

namespace App\Support;

use App\Models\Branch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * Branch-level limits inside a store: owners see every branch, other roles
 * only the branches they are assigned to (B38).
 */
class BranchAccess
{
    /** Branch IDs the signed-in user may use, or null for all. */
    public static function ids(): ?array
    {
        return Auth::user()?->accessibleBranchIds();
    }

    public static function apply(Builder $query, string $column = 'branch_id'): Builder
    {
        $ids = self::ids();

        if ($ids === null) {
            return $query;
        }

        $qualified = str_contains($column, '.') ? $column : $query->getModel()->qualifyColumn($column);

        return $query->whereIn($qualified, $ids);
    }

    /** Branches the user can pick from, for filters and forms. */
    public static function branches(bool $activeOnly = false): Collection
    {
        return self::apply(Branch::query(), 'id')
            ->when($activeOnly, fn (Builder $q) => $q->where('is_active', true))
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    public static function allows(int|string|null $branchId): bool
    {
        $ids = self::ids();

        return $ids === null || in_array((int) $branchId, $ids, true);
    }

    /** Treat another branch's record as not found. */
    public static function authorize(int|string|null $branchId): void
    {
        abort_unless(self::allows($branchId), 404);
    }
}
