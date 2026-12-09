<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockLevel;
use App\Models\StoreSetting;
use App\Support\BranchAccess;
use App\Support\CsvSafe;
use App\Support\DateRange;
use App\Support\ItemCosts;
use App\Support\Local;
use App\Support\SaleLines;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Every report reads the same sales: completed in the date range (local
 * days), less what was refunded since. Revenue excludes tax, which is the
 * government's; the VAT tab shows that tax on its own.
 */
class ReportsController extends Controller
{
    public function index(Request $request): Response
    {
        [$range, $branchId, $branches] = $this->filters($request);

        $sales = $this->salesQuery($range, $branchId)
            ->with(['items.product:id,name,sku,category_id', 'items.product.category:id,name', 'cashier:id,name'])
            ->get();

        $completed = $sales->where('status', 'completed');
        $refunded = $sales->where('status', 'refunded');
        // Lines as they stand after partial refunds: returned units no longer count.
        $items = SaleLines::kept($completed);
        $costs = new ItemCosts;

        return Inertia::render('Admin/Reports/Index', [
            'filters' => ['from' => $range->fromString(), 'to' => $range->toString(), 'branch' => $branchId],
            'branches' => $branches,
            'overview' => $this->buildOverview($completed, $refunded, $range),
            'profitLoss' => $this->buildProfitLoss($items, $costs, $range, $completed),
            'productPerformance' => $this->buildProductPerformance($items),
            'cashierPerformance' => $this->buildCashierPerformance($completed, $refunded),
            'vat' => $this->buildVat($items),
            'stockValuation' => $this->buildStockValuation($branchId),
        ]);
    }

    /** Profit per sale, or with ?report=vat the tax collected per sale and rate. */
    public function export(Request $request): StreamedResponse
    {
        [$range, $branchId] = $this->filters($request);

        $sales = $this->salesQuery($range, $branchId)
            ->with(['items', 'cashier:id,name', 'branch:id,name'])
            ->where('status', 'completed')
            ->orderBy('sold_at')
            ->get();

        if ($request->string('report')->toString() === 'vat') {
            return $this->exportVat($sales, $range);
        }

        $costs = new ItemCosts;

        return response()->streamDownload(function () use ($sales, $costs) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['Sale #', 'Date', 'Branch', 'Cashier', 'Revenue (excl. tax)', 'COGS', 'Gross profit', 'Cost missing']);

            foreach ($sales as $sale) {
                $profit = SaleLines::profit(SaleLines::kept([$sale]), $costs);
                fputcsv($handle, CsvSafe::row([
                    $sale->sale_number,
                    Local::at($sale->sold_at)->format('Y-m-d H:i'),
                    $sale->branch?->name,
                    $sale->cashier?->name,
                    $profit['revenue'],
                    $profit['cogs'],
                    $profit['profit'],
                    $profit['uncosted_revenue'] > 0 ? 'yes' : '',
                ]));
            }

            fclose($handle);
        }, "profit-{$range->fromString()}-to-{$range->toString()}.csv");
    }

    private function exportVat(Collection $sales, DateRange $range): StreamedResponse
    {
        return response()->streamDownload(function () use ($sales) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['Sale #', 'Date', 'Branch', 'VAT rate %', 'Taxable amount', 'VAT', 'Total with VAT']);

            foreach ($sales as $sale) {
                foreach ($this->byRate(SaleLines::kept([$sale])) as $row) {
                    fputcsv($handle, CsvSafe::row([
                        $sale->sale_number,
                        Local::at($sale->sold_at)->format('Y-m-d H:i'),
                        $sale->branch?->name,
                        $row['rate'],
                        $row['taxable'],
                        $row['tax'],
                        $row['gross'],
                    ]));
                }
            }

            fclose($handle);
        }, "vat-{$range->fromString()}-to-{$range->toString()}.csv");
    }

    /** @return array{0: DateRange, 1: string, 2: Collection} */
    private function filters(Request $request): array
    {
        $range = DateRange::fromRequest($request, Local::today()->startOfMonth());
        $branchId = $request->string('branch')->toString() ?: 'all';

        $branches = BranchAccess::branches();
        if ($branchId !== 'all' && ! $branches->contains('id', (int) $branchId)) {
            $branchId = 'all';
        }

        return [$range, $branchId, $branches];
    }

    private function salesQuery(DateRange $range, string $branchId): Builder
    {
        return BranchAccess::apply(Sale::query())
            ->whereBetween('sold_at', $range->bounds())
            ->when($branchId !== 'all', fn ($q) => $q->where('branch_id', $branchId));
    }

    /**
     * One row per local day in the range, filled by $value for that day's sales.
     *
     * @param  callable(Collection): array  $value
     */
    private function daily(Collection $sales, DateRange $range, callable $value): array
    {
        $byDay = $sales->groupBy(fn (Sale $s) => Local::dateOf($s->sold_at));
        $rows = [];

        for ($day = CarbonImmutable::parse($range->fromString()); $day->lte($range->to); $day = $day->addDay()) {
            $rows[] = ['date' => $day->format('M j'), ...$value($byDay->get($day->toDateString(), collect()))];
        }

        return $rows;
    }

    private function buildOverview(Collection $completed, Collection $refunded, DateRange $range): array
    {
        // Revenue is what customers kept: partial refunds come off their sale.
        $revenue = $completed->sum(fn (Sale $s) => $s->netTotal());

        return [
            'total_revenue' => round((float) $revenue, 2),
            'total_transactions' => $completed->count(),
            'average_order_value' => $completed->count() > 0 ? round($revenue / $completed->count(), 2) : 0,
            'total_refunds' => round((float) $completed->sum('refunded_total') + (float) $refunded->sum('refunded_total'), 2),
            'trend' => $this->daily($completed, $range, function (Collection $day) {
                $total = $day->sum(fn (Sale $s) => $s->netTotal());

                return [
                    'revenue' => round((float) $total, 2),
                    'transactions' => $day->count(),
                    'aov' => $day->count() > 0 ? round($total / $day->count(), 2) : 0,
                ];
            }),
        ];
    }

    /** Headline, categories and chart all use the same basis: kept lines, excluding tax (B27). */
    private function buildProfitLoss(Collection $items, ItemCosts $costs, DateRange $range, Collection $completed): array
    {
        $breakdown = $items->groupBy(fn ($item) => $item->product?->category?->name ?? 'Uncategorized')
            ->map(function (Collection $lines, string $category) use ($costs) {
                $p = SaleLines::profit($lines, $costs);

                return [
                    'category' => $category,
                    'revenue' => $p['revenue'],
                    'cogs' => $p['cogs'],
                    'profit' => $p['profit'],
                    'margin' => $p['revenue'] > 0 ? round($p['profit'] / $p['revenue'] * 100, 1) : 0,
                ];
            })->sortByDesc('revenue')->values();

        $total = SaleLines::profit($items, $costs);

        return [
            'total_revenue' => $total['revenue'],
            'total_cogs' => $total['cogs'],
            'gross_profit' => $total['profit'],
            'margin' => $total['revenue'] > 0 ? round($total['profit'] / $total['revenue'] * 100, 1) : 0,
            // Revenue whose items have no known cost: their profit is overstated by that cost.
            'uncosted_revenue' => $total['uncosted_revenue'],
            'breakdown' => $breakdown,
            'trend' => $this->daily($completed, $range, function (Collection $day) use ($costs) {
                $p = SaleLines::profit(SaleLines::kept($day), $costs);

                return ['revenue' => $p['revenue'], 'cogs' => $p['cogs'], 'profit' => $p['profit']];
            }),
        ];
    }

    private function buildProductPerformance(Collection $items): array
    {
        $stats = $items->groupBy('product_id')->map(fn (Collection $lines) => [
            'quantity' => (int) $lines->sum('quantity'),
            'revenue' => (float) $lines->sum('line_total'),
        ]);

        $stock = BranchAccess::apply(StockLevel::query())
            ->selectRaw('product_id, sum(quantity) as stock')
            ->groupBy('product_id')
            ->pluck('stock', 'product_id');

        $rows = Product::with('category:id,name')->get(['id', 'name', 'sku', 'category_id'])
            ->map(function (Product $product) use ($stats, $stock) {
                $s = $stats[$product->id] ?? ['quantity' => 0, 'revenue' => 0.0];
                $currentStock = (int) ($stock[$product->id] ?? 0);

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

        return [
            'best_sellers' => $rows->sortByDesc('quantity_sold')->take(5)->values(),
            'worst_sellers' => $rows->sortBy('quantity_sold')->take(5)->values(),
            'all' => $rows->sortByDesc('revenue')->values(),
        ];
    }

    /** Only what was recorded: no invented service times (B29). */
    private function buildCashierPerformance(Collection $completed, Collection $refunded): array
    {
        $refundsByCashier = $refunded->groupBy('cashier_id');

        $rows = $completed->groupBy('cashier_id')->map(function (Collection $sales, $cashierId) use ($refundsByCashier) {
            $count = $sales->count();
            $total = (float) $sales->sum(fn (Sale $s) => $s->netTotal());
            $units = SaleLines::kept($sales)->sum('quantity');

            return [
                'cashier_id' => $cashierId ?: null,
                'name' => $sales->first()->cashier?->name ?? 'Unassigned',
                'transactions' => $count,
                'total_sales' => round($total, 2),
                'average_order_value' => $count > 0 ? round($total / $count, 2) : 0,
                'items_per_sale' => $count > 0 ? round($units / $count, 1) : 0,
                'discounts' => round((float) $sales->sum('discount_total'), 2),
                'refunds' => $refundsByCashier->get($cashierId, collect())->count() + $sales->filter(fn (Sale $s) => $s->isPartlyRefunded())->count(),
            ];
        })->sortByDesc('total_sales')->values();

        return ['rows' => $rows];
    }

    /**
     * Output VAT collected, by rate, net of refunds. The rate is the one
     * stored on each sale line, so later changes to tax classes don't
     * rewrite what was charged.
     */
    private function buildVat(Collection $items): array
    {
        $settings = StoreSetting::current();
        $labels = collect($settings->tax_classes ?: StoreSetting::DEFAULT_TAX_CLASSES)
            ->groupBy(fn ($class) => (string) (float) $class['rate'])
            ->map(fn ($classes) => $classes->pluck('label')->join(', '));

        $rows = collect($this->byRate($items))->map(fn ($row) => [
            ...$row,
            'label' => $labels->get((string) (float) $row['rate']),
        ])->values();

        return [
            'tax_inclusive' => (bool) $settings->tax_inclusive,
            'rows' => $rows,
            'total_taxable' => round((float) $rows->sum('taxable'), 2),
            'total_tax' => round((float) $rows->sum('tax'), 2),
            'total_gross' => round((float) $rows->sum('gross'), 2),
        ];
    }

    /** @return array<int, array{rate: float, taxable: float, tax: float, gross: float, lines: int}> */
    private function byRate(Collection $items): array
    {
        return $items->groupBy(fn ($item) => (string) (float) $item->tax_rate)
            ->map(function (Collection $lines, string $rate) {
                $taxable = (float) $lines->sum('line_total');
                $tax = (float) $lines->sum('tax');

                return [
                    'rate' => (float) $rate,
                    'taxable' => round($taxable, 2),
                    'tax' => round($tax, 2),
                    'gross' => round($taxable + $tax, 2),
                    'lines' => $lines->count(),
                ];
            })
            ->sortByDesc('rate')
            ->values()
            ->all();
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
