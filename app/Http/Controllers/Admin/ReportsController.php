<?php

namespace App\Http\Controllers\Admin;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use App\Support\SalesFigures;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockLevel;
use App\Models\StoreSetting;
use App\Support\BranchAccess;
use App\Support\CsvSafe;
use App\Support\DateRange;
use App\Support\Local;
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
        $figures = new SalesFigures($range, $branchId);

        return Inertia::render('Admin/Reports/Index', [
            'filters' => ['from' => $range->fromString(), 'to' => $range->toString(), 'branch' => $branchId],
            'branches' => $branches,
            'overview' => $figures->overview(),
            'profitLoss' => $figures->profitLoss(),
            'productPerformance' => $this->buildProductPerformance($figures),
            'cashierPerformance' => $figures->cashiers(),
            'vat' => $this->buildVat($figures),
            'stockValuation' => SalesFigures::stockValuation($branchId),
        ]);
    }

    /** Profit per sale, or with ?report=vat the tax collected per sale and rate. Streamed row by row. */
    public function export(Request $request): StreamedResponse
    {
        [$range, $branchId] = $this->filters($request);
        $figures = new SalesFigures($range, $branchId);
        $vat = $request->string('report')->toString() === 'vat';

        $query = $figures->lines(keepEmptySales: ! $vat)->toBase()
            ->leftJoin('branches as b', 'b.id', '=', 'sales.branch_id')
            ->leftJoin('users as u', 'u.id', '=', 'sales.cashier_id')
            ->select([
                'sales.id', DB::raw('MAX(sales.sale_number) as sale_number'), DB::raw('MAX(sales.sold_at) as sold_at'),
                DB::raw('MAX(b.name) as branch'), DB::raw('MAX(u.name) as cashier'),
                ...($vat ? ['si.tax_rate'] : []),
                ...SalesFigures::lineSums(),
            ])
            ->groupBy(['sales.id', ...($vat ? ['si.tax_rate'] : [])])
            ->orderByRaw('MAX(sales.sold_at)')->orderBy('sales.id')
            ->when($vat, fn ($q) => $q->orderByDesc('si.tax_rate'));

        $when = fn ($row) => Local::at(Carbon::parse($row->sold_at, 'UTC'))->format('Y-m-d H:i');

        if ($vat) {
            return response()->streamDownload(function () use ($query, $when) {
                $handle = fopen('php://output', 'w');
                fputcsv($handle, ['Sale #', 'Date', 'Branch', 'VAT rate %', 'Taxable amount', 'VAT', 'Total with VAT']);
                foreach ($query->cursor() as $row) {
                    $taxable = round((float) $row->revenue, 2);
                    $tax = round((float) $row->tax, 2);
                    fputcsv($handle, CsvSafe::row([$row->sale_number, $when($row), $row->branch, (float) $row->tax_rate, $taxable, $tax, round($taxable + $tax, 2)]));
                }
                fclose($handle);
            }, "vat-{$range->fromString()}-to-{$range->toString()}.csv");
        }

        return response()->streamDownload(function () use ($query, $when) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['Sale #', 'Date', 'Branch', 'Cashier', 'Revenue (excl. tax)', 'COGS', 'Gross profit', 'Cost missing']);
            foreach ($query->cursor() as $row) {
                $revenue = round((float) $row->revenue, 2);
                $cogs = round((float) $row->cogs, 2);
                fputcsv($handle, CsvSafe::row([
                    $row->sale_number, $when($row), $row->branch, $row->cashier,
                    $revenue, $cogs, round($revenue - $cogs, 2), (float) $row->uncosted > 0 ? 'yes' : '',
                ]));
            }
            fclose($handle);
        }, "profit-{$range->fromString()}-to-{$range->toString()}.csv");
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

    private function buildProductPerformance(SalesFigures $figures): array
    {
        $stats = $figures->byProduct();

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

    /**
     * Output VAT collected, by rate, net of refunds. The rate is the one
     * stored on each sale line, so later changes to tax classes don't
     * rewrite what was charged.
     */
    private function buildVat(SalesFigures $figures): array
    {
        $settings = StoreSetting::current();
        $labels = collect($settings->tax_classes ?: StoreSetting::DEFAULT_TAX_CLASSES)
            ->groupBy(fn ($class) => (string) (float) $class['rate'])
            ->map(fn ($classes) => $classes->pluck('label')->join(', '));

        $rows = collect($figures->byRate())->map(fn ($row) => [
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
}
