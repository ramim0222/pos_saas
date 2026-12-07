<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Sale;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Store owner's dashboard. Every figure is read from real sales, stock and
 * purchase order records — nothing here is sample data.
 */
class DashboardController extends Controller
{
    public function index(Request $request): Response
    {
        $today = CarbonImmutable::today();
        $yesterday = $today->subDay();
        $monthStart = $today->startOfMonth();
        $lastMonthStart = $monthStart->subMonth();
        // Same number of elapsed days in the previous month, so the comparison is fair.
        $lastMonthSameDay = $lastMonthStart->addDays(min($today->day, $lastMonthStart->daysInMonth) - 1)->endOfDay();

        $todayTotals = $this->totals($today, $today->endOfDay());
        $yesterdayTotals = $this->totals($yesterday, $yesterday->endOfDay());
        $monthTotals = $this->totals($monthStart, $today->endOfDay());
        $lastMonthTotals = $this->totals($lastMonthStart, $lastMonthSameDay);

        $lowStock = $this->lowStockProducts();

        $pendingPurchaseOrders = PurchaseOrder::whereIn('status', ['sent', 'partially_received'])->count();

        return Inertia::render('Admin/Dashboard', [
            'stats' => [
                [
                    'id' => 'revenue_today',
                    'label' => "Today's revenue",
                    'value' => $todayTotals['revenue'],
                    'change' => $this->percentChange($todayTotals['revenue'], $yesterdayTotals['revenue']),
                    'changeLabel' => 'vs yesterday',
                    'format' => 'currency',
                ],
                [
                    'id' => 'transactions_today',
                    'label' => 'Transactions today',
                    'value' => $todayTotals['count'],
                    'change' => $todayTotals['count'] - $yesterdayTotals['count'],
                    'changeLabel' => 'vs yesterday',
                    'format' => 'number',
                ],
                [
                    'id' => 'revenue_month',
                    'label' => 'Revenue this month',
                    'value' => $monthTotals['revenue'],
                    'change' => $this->percentChange($monthTotals['revenue'], $lastMonthTotals['revenue']),
                    'changeLabel' => 'vs same days last month',
                    'format' => 'currency',
                ],
                [
                    'id' => 'low_stock',
                    'label' => 'Low or out of stock',
                    'value' => $lowStock->count(),
                    'changeLabel' => null,
                    'format' => 'number',
                    'tone' => 'warning',
                ],
            ],
            'revenueTrend' => [
                '7d' => $this->revenueSeries(7, $today),
                '30d' => $this->revenueSeries(30, $today),
            ],
            'recentSales' => Sale::with(['branch:id,name', 'cashier:id,name', 'customer:id,name'])
                ->latest('sold_at')
                ->limit(8)
                ->get()
                ->map(fn (Sale $sale) => [
                    'id' => $sale->id,
                    'sale_number' => $sale->sale_number,
                    'total' => (float) $sale->total,
                    'status' => $sale->status,
                    'branch' => $sale->branch?->name,
                    'cashier' => $sale->cashier?->name,
                    'customer' => $sale->customer?->name,
                    'time' => $sale->sold_at?->diffForHumans(),
                ]),
            'lowStock' => $lowStock->take(8)->values(),
            'pendingPurchaseOrders' => $pendingPurchaseOrders,
        ]);
    }

    /**
     * Revenue and sale count for completed sales between two moments.
     *
     * @return array{revenue: float, count: int}
     */
    private function totals(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $row = Sale::query()
            ->where('status', 'completed')
            ->whereBetween('sold_at', [$from, $to])
            ->selectRaw('coalesce(sum(total), 0) as revenue, count(*) as sales_count')
            ->first();

        return [
            'revenue' => round((float) $row->revenue, 2),
            'count' => (int) $row->sales_count,
        ];
    }

    private function percentChange(float $current, float $previous): float
    {
        if ($previous <= 0) {
            return 0;
        }

        return round((($current - $previous) / $previous) * 100, 1);
    }

    /**
     * One point per day, including days with no sales.
     */
    private function revenueSeries(int $days, CarbonImmutable $today): array
    {
        $from = $today->subDays($days - 1);

        $byDay = Sale::query()
            ->where('status', 'completed')
            ->whereBetween('sold_at', [$from, $today->endOfDay()])
            ->get(['sold_at', 'total'])
            ->groupBy(fn (Sale $sale) => $sale->sold_at->toDateString())
            ->map(fn ($sales) => (float) $sales->sum('total'));

        $series = [];
        for ($date = $from; $date->lte($today); $date = $date->addDay()) {
            $series[] = [
                'date' => $date->format('M j'),
                'revenue' => round($byDay->get($date->toDateString(), 0), 2),
            ];
        }

        return $series;
    }

    /**
     * Products whose total stock across all branches is at or below their reorder point.
     */
    private function lowStockProducts()
    {
        $stockByProduct = DB::table('stock_levels')
            ->select('product_id', DB::raw('sum(quantity) as stock'))
            ->groupBy('product_id')
            ->pluck('stock', 'product_id');

        return Product::query()
            ->get(['id', 'name', 'sku', 'reorder_point'])
            ->map(function (Product $product) use ($stockByProduct) {
                $stock = (int) ($stockByProduct[$product->id] ?? 0);

                return [
                    'id' => $product->id,
                    'name' => $product->name,
                    'sku' => $product->sku,
                    'stock' => $stock,
                    'reorder_point' => (int) $product->reorder_point,
                    'status' => $stock <= 0 ? 'out' : 'low',
                ];
            })
            ->filter(fn (array $row) => $row['stock'] <= $row['reorder_point'])
            ->sortBy('stock')
            ->values();
    }
}
