<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\PurchaseOrder;
use App\Models\Sale;
use App\Models\StockLevel;
use App\Models\TillDevice;
use App\Support\DateRange;
use App\Support\Local;
use App\Support\SalesFigures;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Store owner's dashboard. Every figure is read from real sales, stock and
 * purchase order records — nothing here is sample data.
 */
class DashboardController extends Controller
{
    /** Branch IDs the viewer may see, or null for all. */
    private ?array $branchIds = null;

    public function index(Request $request): Response|RedirectResponse
    {
        // Roles without the dashboard land on their own first screen.
        if (Gate::denies('dashboard.view')) {
            foreach (config('permissions.home') as $ability => $route) {
                if (Gate::allows($ability)) {
                    return redirect()->route($route);
                }
            }

            abort(403);
        }

        $this->branchIds = $request->user()->accessibleBranchIds();

        // The store's own calendar: "today" starts at local midnight (B41).
        $today = Local::today();
        $yesterday = $today->subDay();
        $monthStart = $today->startOfMonth();
        $lastMonthStart = $monthStart->subMonth();
        // Same number of elapsed days in the previous month, so the comparison is fair.
        $lastMonthSameDay = $lastMonthStart->addDays(min($today->day, $lastMonthStart->daysInMonth) - 1);

        $todayTotals = $this->totals($today, $today);
        $yesterdayTotals = $this->totals($yesterday, $yesterday);
        $monthTotals = $this->totals($monthStart, $today);
        $lastMonthTotals = $this->totals($lastMonthStart, $lastMonthSameDay);
        $todayProfit = $this->profit($today);
        $yesterdayProfit = $this->profit($yesterday);

        $lowStock = $this->lowStockProducts();

        $pendingPurchaseOrders = $this->inBranches(PurchaseOrder::whereIn('status', ['sent', 'partially_received']))->count();

        return Inertia::render('Admin/Dashboard', [
            'stats' => [
                [
                    'id' => 'revenue_today',
                    'label' => __("Today's revenue"),
                    'value' => $todayTotals['revenue'],
                    'change' => $this->percentChange($todayTotals['revenue'], $yesterdayTotals['revenue']),
                    'changeLabel' => __('vs yesterday'),
                    'format' => 'currency',
                ],
                [
                    'id' => 'profit_today',
                    'label' => __('Gross profit today'),
                    'value' => $todayProfit['profit'],
                    'change' => $this->percentChange($todayProfit['profit'], $yesterdayProfit['profit']),
                    'changeLabel' => __('vs yesterday'),
                    'format' => 'currency',
                    // Lines with no cost price count as pure profit; say so rather than hide it.
                    'note' => $todayProfit['uncosted_revenue'] > 0
                        ? Local::money($todayProfit['uncosted_revenue']).' of today\'s sales have no cost price'
                        : null,
                ],
                [
                    'id' => 'transactions_today',
                    'label' => __('Transactions today'),
                    'value' => $todayTotals['count'],
                    'change' => $todayTotals['count'] - $yesterdayTotals['count'],
                    'changeLabel' => __('vs yesterday'),
                    'format' => 'number',
                ],
                [
                    'id' => 'revenue_month',
                    'label' => __('Revenue this month'),
                    'value' => $monthTotals['revenue'],
                    'change' => $this->percentChange($monthTotals['revenue'], $lastMonthTotals['revenue']),
                    'changeLabel' => __('vs same days last month'),
                    'format' => 'currency',
                ],
                [
                    'id' => 'low_stock',
                    'label' => __('Low or out of stock'),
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
            'recentSales' => $this->inBranches(Sale::query())->with(['branch:id,name', 'cashier:id,name', 'customer:id,name'])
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
                    'time' => Local::time($sale->sold_at),
                    'ago' => $sale->sold_at?->diffForHumans(),
                ]),
            'lowStock' => $lowStock->take(8)->values(),
            'expiring' => $this->expiringBatches($today),
            'pendingPurchaseOrders' => $pendingPurchaseOrders,
            'tills' => $this->tillsHoldingSales(),
        ]);
    }

    /**
     * Revenue and sale count for completed sales on whole local days.
     *
     * @return array{revenue: float, count: int}
     */
    private function totals(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $row = $this->inBranches(Sale::query())
            ->where('status', 'completed')
            ->whereBetween('sold_at', Local::between($from, $to))
            ->selectRaw('coalesce(sum(total - refunded_total), 0) as revenue, count(*) as sales_count')
            ->first();

        return [
            'revenue' => round((float) $row->revenue, 2),
            'count' => (int) $row->sales_count,
        ];
    }

    /**
     * Gross profit on one local day: kept line revenue (excluding tax) less cost.
     *
     * @return array{revenue: float, cogs: float, profit: float, uncosted_revenue: float}
     */
    private function profit(CarbonImmutable $day): array
    {
        return (new SalesFigures(new DateRange($day->startOfDay(), $day->endOfDay())))->profitTotals();
    }

    /**
     * Batches with stock left that expire within 30 days, or already have.
     */
    private function expiringBatches(CarbonImmutable $today): array
    {
        return $this->inBranches(ProductBatch::query())
            ->where('quantity', '>', 0)
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<=', $today->addDays(30)->toDateString())
            ->whereHas('product')
            ->with(['product:id,name,sku', 'variant:id,name', 'branch:id,name'])
            ->orderBy('expiry_date')
            ->limit(8)
            ->get()
            ->map(fn (ProductBatch $batch) => [
                'id' => $batch->id,
                'name' => $batch->product->name.($batch->variant ? ' — '.$batch->variant->name : ''),
                'batch_number' => $batch->batch_number,
                'branch' => $batch->branch?->name,
                'quantity' => (int) $batch->quantity,
                'expiry_date' => Local::date($batch->expiry_date, true),
                'days_left' => (int) $today->diffInDays($batch->expiry_date, false),
            ])
            ->all();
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

        $byDay = collect((new SalesFigures(new DateRange($from->startOfDay(), $today->endOfDay())))->revenueByDay())
            ->map(fn (array $day) => (float) $day['revenue']);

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
        $stockByProduct = $this->inBranches(StockLevel::query())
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

    /** Tills holding offline sales the server doesn't have yet (Phase 11). */
    private function tillsHoldingSales(): array
    {
        return $this->inBranches(TillDevice::query())
            ->with(['branch:id,name', 'user:id,name'])
            ->where(fn ($q) => $q->where('waiting', '>', 0)->orWhere('problems', '>', 0))
            ->orderBy('reported_at')
            ->limit(10)
            ->get()
            ->map(fn (TillDevice $d) => [
                'id' => $d->id,
                'label' => $d->label ?: 'Till',
                'branch' => $d->branch?->name,
                'user' => $d->user?->name,
                'waiting' => $d->waiting,
                'problems' => $d->problems,
                'total' => (float) $d->waiting_total,
                'oldest' => $d->oldest_waiting_at ? Local::dateTime($d->oldest_waiting_at) : null,
                'seen' => $d->reported_at?->diffForHumans(),
                'quiet' => $d->isQuiet(),
            ])
            ->all();
    }

    private function inBranches(Builder $query): Builder
    {
        return $this->branchIds === null ? $query : $query->whereIn($query->getModel()->qualifyColumn('branch_id'), $this->branchIds);
    }
}
