<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Finds stock cells whose quantity differs from the sum of their movements.
 * Phase 2's rule is that this list is always empty.
 */
class StockAudit
{
    /** @return Collection<int, object{store_id: int, product_id: int, variant_id: ?int, branch_id: int, quantity: int, moved: int}> */
    public static function mismatches(?int $storeId = null): Collection
    {
        $moved = DB::table('stock_movements')
            ->selectRaw('product_id, coalesce(variant_id, 0) as variant_key, branch_id, sum(quantity_delta) as moved')
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->groupBy('product_id', DB::raw('coalesce(variant_id, 0)'), 'branch_id');

        $fromLevels = DB::table('stock_levels as l')
            ->leftJoinSub($moved, 'm', fn ($j) => $j->on('m.product_id', '=', 'l.product_id')
                ->on('m.variant_key', '=', 'l.variant_key')->on('m.branch_id', '=', 'l.branch_id'))
            ->when($storeId, fn ($q) => $q->where('l.store_id', $storeId))
            ->whereRaw('l.quantity <> coalesce(m.moved, 0)')
            ->get(['l.store_id', 'l.product_id', 'l.variant_id', 'l.branch_id', 'l.quantity', DB::raw('coalesce(m.moved, 0) as moved')]);

        // Movements with no stock row at all (only a problem if they don't net to zero).
        $orphans = DB::table('stock_movements as s')
            ->leftJoin('stock_levels as l', fn ($j) => $j->on('l.product_id', '=', 's.product_id')
                ->on('l.variant_key', '=', DB::raw('coalesce(s.variant_id, 0)'))->on('l.branch_id', '=', 's.branch_id'))
            ->whereNull('l.id')
            ->when($storeId, fn ($q) => $q->where('s.store_id', $storeId))
            ->groupBy('s.store_id', 's.product_id', 's.variant_id', 's.branch_id')
            ->havingRaw('sum(s.quantity_delta) <> 0')
            ->get(['s.store_id', 's.product_id', 's.variant_id', 's.branch_id', DB::raw('0 as quantity'), DB::raw('sum(s.quantity_delta) as moved')]);

        return $fromLevels->concat($orphans)->values();
    }
}
