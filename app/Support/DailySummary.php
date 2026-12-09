<?php

namespace App\Support;

use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Sale;
use App\Models\StockLevel;
use Carbon\CarbonImmutable;

/**
 * One local day of the current store in a few numbers, for the morning email.
 * Same basis as the dashboard and reports: completed sales less refunds.
 */
class DailySummary
{
    public static function for(CarbonImmutable $day): array
    {
        $sales = Sale::query()
            ->whereBetween('sold_at', Local::between($day, $day))
            ->with('items.product:id,name')
            ->get();

        $completed = $sales->where('status', 'completed');
        $lines = SaleLines::kept($completed);
        $profit = SaleLines::profit($lines);
        $revenue = (float) $completed->sum(fn (Sale $s) => $s->netTotal());

        $top = $lines->groupBy('product_id')
            ->map(fn ($group) => [
                'name' => $group->first()->product?->name ?? 'Deleted product',
                'quantity' => (int) $group->sum('quantity'),
                'revenue' => round((float) $group->sum('line_total'), 2),
            ])
            ->sortByDesc('revenue')
            ->take(3)
            ->values()
            ->all();

        $stock = StockLevel::selectRaw('product_id, sum(quantity) as stock')->groupBy('product_id')->pluck('stock', 'product_id');
        $lowStock = Product::get(['id', 'reorder_point'])
            ->filter(fn (Product $p) => (int) ($stock[$p->id] ?? 0) <= (int) $p->reorder_point)
            ->count();

        $expiring = ProductBatch::where('quantity', '>', 0)
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<=', $day->addDays(8)->toDateString())
            ->whereHas('product')
            ->count();

        return [
            'date' => Local::date($day, true),
            'revenue' => round($revenue, 2),
            'transactions' => $completed->count(),
            'average' => $completed->count() > 0 ? round($revenue / $completed->count(), 2) : 0,
            'refunds' => round((float) $sales->where('status', '!=', 'voided')->sum('refunded_total'), 2),
            'gross_profit' => $profit['profit'],
            'uncosted_revenue' => $profit['uncosted_revenue'],
            'tax' => round((float) $lines->sum('tax'), 2),
            'top_products' => $top,
            'low_stock' => $lowStock,
            'expiring' => $expiring,
        ];
    }
}
