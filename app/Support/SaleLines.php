<?php

namespace App\Support;

use Illuminate\Support\Collection;

/**
 * What a set of completed sales actually earned, line by line.
 *
 * Revenue is line_total: after discounts and excluding tax, which belongs to
 * the government. Returned units no longer count. Cost is what ItemCosts
 * knows; lines with no known cost are reported, never guessed (B28).
 */
class SaleLines
{
    /**
     * Sale lines less what was refunded from them, scaled to the units kept.
     * Unsaved copies: reports read them, nothing writes them back.
     */
    public static function kept(iterable $sales): Collection
    {
        return collect($sales)->flatMap->items->map(function ($item) {
            $kept = $item->quantity - (int) $item->refunded_quantity;
            if ($kept <= 0) {
                return null;
            }
            if ($kept === (int) $item->quantity) {
                return $item;
            }

            $copy = clone $item;
            $share = $kept / $item->quantity;
            $copy->quantity = $kept;
            $copy->line_total = round((float) $item->line_total * $share, 2);
            $copy->tax = round((float) $item->tax * $share, 2);

            return $copy;
        })->filter()->values();
    }

    /**
     * @return array{revenue: float, cogs: float, profit: float, uncosted_revenue: float}
     */
    public static function profit(Collection $lines, ?ItemCosts $costs = null): array
    {
        $costs ??= new ItemCosts;
        $revenue = 0.0;
        $cogs = 0.0;
        $uncosted = 0.0;

        foreach ($lines as $item) {
            $cost = $costs->of($item);
            $revenue += (float) $item->line_total;
            $cogs += ($cost ?? 0) * $item->quantity;
            if ($cost === null) {
                $uncosted += (float) $item->line_total;
            }
        }

        return [
            'revenue' => round($revenue, 2),
            'cogs' => round($cogs, 2),
            'profit' => round($revenue - $cogs, 2),
            'uncosted_revenue' => round($uncosted, 2),
        ];
    }
}
