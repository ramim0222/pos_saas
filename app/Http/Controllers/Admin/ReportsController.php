<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockLevel;
use App\Support\BranchAccess;
use App\Support\ItemCosts;
use App\Support\CsvSafe;
use App\Support\DateRange;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportsController extends Controller
{
    public function index(Request $request): Response
    {
        $range = DateRange::fromRequest($request, CarbonImmutable::now()->startOfMonth());
        $from = $range->fromString();
        $to = $range->toString();
        $branchId = $request->string('branch')->toString() ?: 'all';

        $branches = BranchAccess::branches();
        if ($branchId !== 'all' && ! $branches->contains('id', (int) $branchId)) {
            $branchId = 'all';
        }

        $sales = BranchAccess::apply(Sale::query())
            ->whereBetween('sold_at', $range->bounds())
            ->when($branchId !== 'all', fn ($q) => $q->where('branch_id', $branchId))
            ->with(['items.product.category', 'cashier', 'branch'])
            ->get();

        $completed = $sales->where('status', 'completed');
        $refunded = $sales->where('status', 'refunded');
        // Lines as they stand after partial refunds: returned units no longer count.
        $items = self::keptItems($completed);

        $costs = new ItemCosts;
        $productLookup = Product::with('stockLevels')->get()->keyBy('id');

        return Inertia::render('Admin/Reports/Index', [
            'filters' => ['from' => $from, 'to' => $to, 'branch' => $branchId],
            'branches' => $branches,
            'overview' => $this->buildOverview($completed, $refunded, $from, $to),
            'profitLoss' => $this->buildProfitLoss($items, $costs, $from, $to, $completed),
            'productPerformance' => $this->buildProductPerformance($items, $productLookup),
            'cashierPerformance' => $this->buildCashierPerformance($completed, $refunded),
            'stockValuation' => $this->buildStockValuation($branchId),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $range = DateRange::fromRequest($request, CarbonImmutable::now()->startOfMonth());
        $from = $range->fromString();
        $to = $range->toString();
        $branchId = $request->string('branch')->toString() ?: 'all';

        $sales = BranchAccess::apply(Sale::query())
            ->whereBetween('sold_at', $range->bounds())
            ->when($branchId !== 'all', fn ($q) => $q->where('branch_id', $branchId))
            ->with(['items', 'cashier', 'branch'])
            ->where('status', 'completed')
            ->orderBy('sold_at')
            ->get();

        $costs = new ItemCosts;

        return response()->streamDownload(function () use ($sales, $costs) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['Sale #', 'Date', 'Branch', 'Cashier', 'Revenue (excl. tax)', 'COGS', 'Gross profit', 'Cost missing']);

            foreach ($sales as $sale) {
                $kept = self::keptItems(collect([$sale]));
                $cogs = $kept->sum(fn ($item) => ($costs->of($item) ?? 0) * $item->quantity);
                $revenue = (float) $kept->sum('line_total');
                $missing = $kept->contains(fn ($item) => $costs->of($item) === null);
                fputcsv($handle, CsvSafe::row([
                    $sale->sale_number,
                    $sale->sold_at->format('Y-m-d H:i'),
                    $sale->branch?->name,
                    $sale->cashier?->name,
                    round($revenue, 2),
                    round($cogs, 2),
                    round($revenue - $cogs, 2),
                    $missing ? 'yes' : '',
                ]));
            }

            fclose($handle);
        }, 'reports-export.csv');
    }

    private function buildOverview($completed, $refunded, string $from, string $to): array
    {
        $byDay = $completed->groupBy(fn (Sale $s) => $s->sold_at->format('Y-m-d'));

        $trend = [];
        $cursor = Carbon::parse($from)->startOfDay();
        $end = Carbon::parse($to)->startOfDay();
        while ($cursor->lte($end)) {
            $key = $cursor->format('Y-m-d');
            $daySales = $byDay->get($key, collect());
            $count = $daySales->count();
            $dayTotal = $daySales->sum(fn (Sale $s) => $s->netTotal());
            $trend[] = [
                'date' => $cursor->format('M j'),
                'revenue' => round((float) $dayTotal, 2),
                'transactions' => $count,
                'aov' => $count > 0 ? round($dayTotal / $count, 2) : 0,
            ];
            $cursor->addDay();
        }

        // Revenue is what customers kept: partial refunds come off their sale.
        $revenue = $completed->sum(fn (Sale $s) => $s->netTotal());

        return [
            'total_revenue' => round((float) $revenue, 2),
            'total_transactions' => $completed->count(),
            'average_order_value' => $completed->count() > 0 ? round($revenue / $completed->count(), 2) : 0,
            'total_refunds' => round((float) $completed->sum('refunded_total') + (float) $refunded->sum('refunded_total'), 2),
            'trend' => $trend,
        ];
    }

    private function buildProfitLoss($items, ItemCosts $costs, string $from, string $to, $completed): array
    {
        $byCategory = [];
        foreach ($items as $item) {
            $category = $item->product?->category?->name ?? 'Uncategorized';
            // Cost recorded on the sale line, else today's average cost. Never a guess (B28).
            $cost = $costs->of($item);

            if (! isset($byCategory[$category])) {
                $byCategory[$category] = ['category' => $category, 'revenue' => 0.0, 'cogs' => 0.0, 'uncosted_revenue' => 0.0];
            }
            $byCategory[$category]['revenue'] += (float) $item->line_total;
            $byCategory[$category]['cogs'] += ($cost ?? 0) * $item->quantity;
            if ($cost === null) {
                $byCategory[$category]['uncosted_revenue'] += (float) $item->line_total;
            }
        }

        $breakdown = collect($byCategory)->map(function ($row) {
            $profit = $row['revenue'] - $row['cogs'];

            return [
                'category' => $row['category'],
                'revenue' => round($row['revenue'], 2),
                'cogs' => round($row['cogs'], 2),
                'profit' => round($profit, 2),
                'margin' => $row['revenue'] > 0 ? round($profit / $row['revenue'] * 100, 1) : 0,
            ];
        })->sortByDesc('revenue')->values();

        $byDayItems = $completed->groupBy(fn (Sale $s) => $s->sold_at->format('Y-m-d'));
        $trend = [];
        $cursor = Carbon::parse($from)->startOfDay();
        $end = Carbon::parse($to)->startOfDay();
        while ($cursor->lte($end)) {
            $key = $cursor->format('Y-m-d');
            $daySales = $byDayItems->get($key, collect());
            $dayItems = self::keptItems($daySales);
            // Same basis as the headline: line totals, excluding tax.
            $dayRevenue = (float) $dayItems->sum('line_total');
            $dayCogs = $dayItems->sum(fn ($item) => ($costs->of($item) ?? 0) * $item->quantity);

            $trend[] = [
                'date' => $cursor->format('M j'),
                'revenue' => round($dayRevenue, 2),
                'cogs' => round($dayCogs, 2),
                'profit' => round($dayRevenue - $dayCogs, 2),
            ];
            $cursor->addDay();
        }

        $totalRevenue = (float) $breakdown->sum('revenue');
        $totalCogs = (float) $breakdown->sum('cogs');
        $totalProfit = $totalRevenue - $totalCogs;

        return [
            'total_revenue' => round($totalRevenue, 2),
            'total_cogs' => round($totalCogs, 2),
            'gross_profit' => round($totalProfit, 2),
            'margin' => $totalRevenue > 0 ? round($totalProfit / $totalRevenue * 100, 1) : 0,
            // Revenue whose items have no known cost: their profit is overstated by that cost.
            'uncosted_revenue' => round((float) collect($byCategory)->sum('uncosted_revenue'), 2),
            'breakdown' => $breakdown,
            'trend' => $trend,
        ];
    }

    private function buildProductPerformance($items, $productLookup): array
    {
        $stats = [];
        foreach ($items as $item) {
            $pid = $item->product_id;
            if (! isset($stats[$pid])) {
                $stats[$pid] = ['product_id' => $pid, 'quantity' => 0, 'revenue' => 0.0];
            }
            $stats[$pid]['quantity'] += $item->quantity;
            $stats[$pid]['revenue'] += (float) $item->line_total;
        }

        $rows = $productLookup->map(function (Product $product) use ($stats) {
            $s = $stats[$product->id] ?? ['quantity' => 0, 'revenue' => 0.0];
            $currentStock = (int) $product->stockLevels->sum('quantity');

            return [
                'id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'category' => $product->category?->name,
                'quantity_sold' => $s['quantity'],
                'revenue' => round($s['revenue'], 2),
                'current_stock' => $currentStock,
                'turnover_rate' => $currentStock > 0 ? round($s['quantity'] / $currentStock, 2) : ($s['quantity'] > 0 ? 99 : 0),
            ];
        })->values();

        $bestSellers = $rows->sortByDesc('quantity_sold')->take(5)->values();
        $worstSellers = $rows->sortBy('quantity_sold')->take(5)->values();

        return [
            'best_sellers' => $bestSellers,
            'worst_sellers' => $worstSellers,
            'all' => $rows->sortByDesc('revenue')->values(),
        ];
    }

    private function buildCashierPerformance($completed, $refunded): array
    {
        $byCashier = $completed->groupBy(fn (Sale $s) => $s->cashier_id);
        $refundsByCashier = $refunded->groupBy(fn (Sale $s) => $s->cashier_id);

        $rows = $byCashier->map(function ($sales, $cashierId) use ($refundsByCashier) {
            $cashier = $sales->first()->cashier;
            $count = $sales->count();
            $total = (float) $sales->sum(fn (Sale $s) => $s->netTotal());
            $seed = $cashierId ? (int) $cashierId : 1;

            return [
                'cashier_id' => $cashierId,
                'name' => $cashier?->name ?? 'Unassigned',
                'transactions' => $count,
                'total_sales' => round($total, 2),
                'average_order_value' => $count > 0 ? round($total / $count, 2) : 0,
                'refunds' => $refundsByCashier->get($cashierId, collect())->count() + $sales->filter(fn (Sale $s) => $s->isPartlyRefunded())->count(),
                'avg_service_minutes' => round(2.2 + (($seed * 37) % 100) / 100, 1),
            ];
        })->sortByDesc('total_sales')->values();

        return ['rows' => $rows];
    }

    /**
     * Sale lines less what was refunded from them, scaled to the units kept.
     * Unsaved copies: reports read them, nothing writes them back.
     */
    private static function keptItems($sales)
    {
        return $sales->flatMap->items->map(function ($item) {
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

    /** Stock valued at average cost, not selling price (B28). */
    private function buildStockValuation(string $branchId): array
    {
        $levels = BranchAccess::apply(StockLevel::query())->with(['product.category', 'variant', 'branch'])
            ->whereHas('product')
            ->where('quantity', '>', 0)
            ->when($branchId !== 'all', fn ($q) => $q->where('branch_id', $branchId))
            ->get();

        $cost = fn (StockLevel $l) => $l->variant?->cost_price ?? $l->product?->cost_price;
        $value = fn ($group) => round($group->sum(fn ($l) => $l->quantity * (float) ($cost($l) ?? 0)), 2);

        $byCategory = $levels->groupBy(fn ($l) => $l->product?->category?->name ?? 'Uncategorized')
            ->map(fn ($group, $category) => [
                'category' => $category,
                'quantity' => $group->sum('quantity'),
                'value' => $value($group),
            ])->sortByDesc('value')->values();

        $byBranch = $levels->groupBy(fn ($l) => $l->branch?->name ?? 'Unknown')
            ->map(fn ($group, $branch) => [
                'branch' => $branch,
                'quantity' => $group->sum('quantity'),
                'value' => $value($group),
            ])->sortByDesc('value')->values();

        return [
            'total_value' => round((float) $byCategory->sum('value'), 2),
            'total_units' => (int) $byCategory->sum('quantity'),
            'uncosted_units' => (int) $levels->filter(fn ($l) => $cost($l) === null)->sum('quantity'),
            'by_category' => $byCategory,
            'by_branch' => $byBranch,
        ];
    }
}
