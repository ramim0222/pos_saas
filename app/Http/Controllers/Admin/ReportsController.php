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
use App\Support\Local;
use App\Support\Paging;
use App\Support\SalesFigures;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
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

        // Closures, so paging the products table (a partial reload) runs only its own queries.
        return Inertia::render('Admin/Reports/Index', [
            'filters' => ['from' => $range->fromString(), 'to' => $range->toString(), 'branch' => $branchId],
            'branches' => $branches,
            'overview' => fn () => $figures->overview(),
            'profitLoss' => fn () => $figures->profitLoss(),
            'productPerformance' => fn () => $this->buildProductPerformance($figures, $request),
            'cashierPerformance' => fn () => $figures->cashiers(),
            'vat' => fn () => $this->buildVat($figures),
            'stockValuation' => fn () => SalesFigures::stockValuation($branchId),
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

    /**
     * Best and worst five, and every product by revenue a page at a time.
     * Products that sold come first (from the sales figures); the rest follow
     * in the order they were added. Only the rows shown are loaded, so a big
     * catalogue costs one page, not the whole list.
     */
    private function buildProductPerformance(SalesFigures $figures, Request $request): array
    {
        // Products deleted since they sold aren't listed, as before.
        $stats = $figures->byProduct();
        $stats = $stats->only(Product::whereIn('id', $stats->keys())->pluck('id')->all());
        $sold = $stats->sortByDesc('revenue')->keys()->all();
        $byUnits = $stats->sortByDesc('quantity')->keys()->all();
        $soldCount = count($sold);
        $total = Product::count();

        // Products that sold nothing, in the order they were added.
        $unsold = fn (int $offset, int $limit) => $limit <= 0 ? [] : Product::query()
            ->when($sold, fn ($q) => $q->whereNotIn('id', $sold))
            ->orderBy('id')->offset($offset)->limit($limit)->pluck('id')->all();

        $perPage = Paging::PER_PAGE;
        $page = max(1, min((int) $request->integer('products_page', 1), max(1, (int) ceil($total / $perPage))));
        $offset = ($page - 1) * $perPage;
        $pageIds = array_slice($sold, $offset, $perPage);
        $pageIds = [...$pageIds, ...$unsold(max(0, $offset - $soldCount), $perPage - count($pageIds))];

        // Fewer than five products sold: the rest of each list are products that sold nothing.
        $firstUnsold = $unsold(0, 5);
        $bestIds = array_slice([...array_slice($byUnits, 0, 5), ...$firstUnsold], 0, 5);
        $worstIds = array_slice([...$firstUnsold, ...array_reverse($byUnits)], 0, 5);

        $ids = array_values(array_unique([...$pageIds, ...$bestIds, ...$worstIds]));
        $products = Product::with('category:id,name')->whereIn('id', $ids)->get(['id', 'name', 'sku', 'category_id'])->keyBy('id');
        $stock = BranchAccess::apply(StockLevel::query())
            ->whereIn('product_id', $ids)
            ->selectRaw('product_id, sum(quantity) as stock')
            ->groupBy('product_id')
            ->pluck('stock', 'product_id');

        $row = function (int $id) use ($products, $stats, $stock) {
            $product = $products[$id];
            $s = $stats[$id] ?? ['quantity' => 0, 'revenue' => 0.0];
            $currentStock = (int) ($stock[$id] ?? 0);

            return [
                'id' => $id,
                'name' => $product->name,
                'sku' => $product->sku,
                'category' => $product->category?->name,
                'quantity_sold' => $s['quantity'],
                'revenue' => round($s['revenue'], 2),
                'current_stock' => $currentStock,
                'turnover_rate' => $currentStock > 0 ? round($s['quantity'] / $currentStock, 2) : ($s['quantity'] > 0 ? 99 : 0),
            ];
        };
        $rows = fn (array $list) => collect($list)->map($row)->values();

        $paginator = new LengthAwarePaginator($pageIds, $total, $perPage, $page, [
            'path' => $request->url(),
            'pageName' => 'products_page',
        ]);
        $paginator->appends($request->except('products_page'));

        return [
            'best_sellers' => $rows($bestIds),
            'worst_sellers' => $rows($worstIds),
            'all' => $rows($pageIds),
            'pagination' => Paging::meta($paginator),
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
