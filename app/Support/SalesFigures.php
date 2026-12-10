<?php

namespace App\Support;

use App\Models\Sale;
use App\Models\StockLevel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The reports' numbers, added up by the database instead of in PHP, so a
 * report costs the same whether the range holds a hundred sales or a
 * hundred thousand. Same rules as SaleLines and ItemCosts:
 *
 * - Sales are completed sales in the range (local days); refunded sales count only as refunds.
 * - A line counts for the units kept: a partly returned line is scaled down, rounded to the poisha.
 * - Revenue excludes tax. Cost is the one recorded at sale time, else the variant's or
 *   product's current cost, else unknown (counted as "uncosted", never guessed).
 * - Days are the store's own: sums come back in 15-minute UTC slots (every timezone offset
 *   is a multiple of 15 minutes) and are put into local days here.
 */
class SalesFigures
{
    private const KEPT = '(si.quantity - si.refunded_quantity)';

    private const REVENUE = 'CASE WHEN si.refunded_quantity = 0 THEN si.line_total ELSE ROUND(si.line_total * (si.quantity - si.refunded_quantity) / si.quantity, 2) END';

    private const TAX = 'CASE WHEN si.refunded_quantity = 0 THEN si.tax ELSE ROUND(si.tax * (si.quantity - si.refunded_quantity) / si.quantity, 2) END';

    private const COST = 'COALESCE(si.unit_cost, pv.cost_price, p.cost_price)';

    /** Kept-line sums per product and VAT rate, read once and shared by several figures. */
    private ?Collection $perProductRate = null;

    public function __construct(private readonly DateRange $range, private readonly string $branchId = 'all') {}

    /* ---------- Queries ---------- */

    /** Sales in the range the signed-in person may see, any status. */
    public function sales(): Builder
    {
        return BranchAccess::apply(Sale::query())
            ->whereBetween('sales.sold_at', $this->range->bounds())
            ->when($this->branchId !== 'all', fn ($q) => $q->where('sales.branch_id', $this->branchId));
    }

    /**
     * Kept lines of completed sales, with product and variant joined for cost.
     * $keepEmptySales keeps sales whose every line went back (one row with no line).
     */
    public function lines(bool $keepEmptySales = false): Builder
    {
        $join = function ($join) {
            $join->on('si.sale_id', '=', 'sales.id')->whereColumn('si.refunded_quantity', '<', 'si.quantity');
        };

        return $this->sales()
            ->where('sales.status', 'completed')
            ->{$keepEmptySales ? 'leftJoin' : 'join'}('sale_items as si', $join)
            ->leftJoin('products as p', 'p.id', '=', 'si.product_id')
            ->leftJoin('product_variants as pv', 'pv.id', '=', 'si.variant_id');
    }

    /** select expressions for revenue, cost of goods, uncosted revenue, units and tax. */
    public static function lineSums(): array
    {
        $revenue = self::REVENUE;
        $cost = self::COST;
        $kept = self::KEPT;

        return [
            DB::raw("COALESCE(SUM({$revenue}), 0) as revenue"),
            DB::raw("COALESCE(SUM(COALESCE({$cost}, 0) * {$kept}), 0) as cogs"),
            DB::raw("COALESCE(SUM(CASE WHEN si.id IS NOT NULL AND {$cost} IS NULL THEN {$revenue} ELSE 0 END), 0) as uncosted"),
            DB::raw("COALESCE(SUM({$kept}), 0) as units"),
            DB::raw('COALESCE(SUM('.self::TAX.'), 0) as tax'),
            DB::raw('COUNT(si.id) as line_count'),
        ];
    }

    /** A 15-minute UTC slot number for sold_at, the same on MySQL, MariaDB and SQLite. */
    public static function slot(string $column = 'sales.sold_at'): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "(CAST(strftime('%s', {$column}) AS INTEGER) / 900)"
            : "FLOOR(TIMESTAMPDIFF(MINUTE, '1970-01-01 00:00:00', {$column}) / 15)";
    }

    /* ---------- Figures ---------- */

    public function overview(): array
    {
        $completed = $this->sales()->where('sales.status', 'completed')->toBase()
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(sales.total - sales.refunded_total), 0) as revenue')
            ->first();
        $refunds = (float) $this->sales()->whereIn('sales.status', ['completed', 'refunded'])->sum('sales.refunded_total');

        $days = $this->revenueByDay();

        $count = (int) $completed->n;
        $revenue = (float) $completed->revenue;

        return [
            'total_revenue' => round($revenue, 2),
            'total_transactions' => $count,
            'average_order_value' => $count > 0 ? round($revenue / $count, 2) : 0,
            'total_refunds' => round($refunds, 2),
            'trend' => $this->eachDay(function (string $day) use ($days) {
                $n = (int) ($days[$day]['n'] ?? 0);
                $total = (float) ($days[$day]['revenue'] ?? 0);

                return ['revenue' => round($total, 2), 'transactions' => $n, 'aov' => $n > 0 ? round($total / $n, 2) : 0];
            }),
        ];
    }

    /** @return array{revenue: float, cogs: float, profit: float, uncosted_revenue: float} The same shape as SaleLines::profit. */
    public function profitTotals(): array
    {
        $lines = $this->perProductRate();
        $revenue = round($lines->sum('revenue'), 2);
        $cogs = round($lines->sum('cogs'), 2);

        return ['revenue' => $revenue, 'cogs' => $cogs, 'profit' => round($revenue - $cogs, 2), 'uncosted_revenue' => round($lines->sum('uncosted'), 2)];
    }

    /** Net revenue of completed sales on each local day of the range (days with none are left out). */
    public function revenueByDay(): array
    {
        $slots = $this->sales()->where('sales.status', 'completed')->toBase()
            ->selectRaw(self::slot().' as slot, COUNT(*) as n, SUM(sales.total - sales.refunded_total) as revenue')
            ->groupByRaw(self::slot())
            ->get();

        return $this->byDay($slots, ['n', 'revenue']);
    }

    public function profitLoss(): array
    {
        $lines = $this->perProductRate();
        $total = (object) ['revenue' => $lines->sum('revenue'), 'cogs' => $lines->sum('cogs'), 'uncosted' => $lines->sum('uncosted')];

        $breakdown = $lines->groupBy('category')
            ->map(function (Collection $rows, string $category) {
                [$revenue, $cogs] = [round($rows->sum('revenue'), 2), round($rows->sum('cogs'), 2)];
                $profit = round($revenue - $cogs, 2);

                return [
                    'category' => $category,
                    'revenue' => $revenue,
                    'cogs' => $cogs,
                    'profit' => $profit,
                    'margin' => $revenue > 0 ? round($profit / $revenue * 100, 1) : 0,
                ];
            })->sortByDesc('revenue')->values();

        $slots = $this->lines()->toBase()
            ->select([DB::raw(self::slot().' as slot'), ...self::lineSums()])
            ->groupByRaw(self::slot())
            ->get();
        $days = $this->byDay($slots, ['revenue', 'cogs']);

        $revenue = round((float) $total->revenue, 2);
        $cogs = round((float) $total->cogs, 2);
        $profit = round($revenue - $cogs, 2);

        return [
            'total_revenue' => $revenue,
            'total_cogs' => $cogs,
            'gross_profit' => $profit,
            'margin' => $revenue > 0 ? round($profit / $revenue * 100, 1) : 0,
            'uncosted_revenue' => round((float) $total->uncosted, 2),
            'breakdown' => $breakdown,
            'trend' => $this->eachDay(function (string $day) use ($days) {
                $r = round((float) ($days[$day]['revenue'] ?? 0), 2);
                $c = round((float) ($days[$day]['cogs'] ?? 0), 2);

                return ['revenue' => $r, 'cogs' => $c, 'profit' => round($r - $c, 2)];
            }),
        ];
    }

    /** @return Collection<int, array{quantity: int, revenue: float}> keyed by product id */
    public function byProduct(): Collection
    {
        return $this->perProductRate()->groupBy('product_id')
            ->map(fn (Collection $rows) => ['quantity' => (int) $rows->sum('units'), 'revenue' => (float) $rows->sum('revenue')]);
    }

    public function cashiers(): array
    {
        $sales = $this->sales()->where('sales.status', 'completed')->toBase()
            ->leftJoin('users as u', 'u.id', '=', 'sales.cashier_id')
            ->selectRaw('sales.cashier_id, MAX(u.name) as name, COUNT(*) as n, SUM(sales.total - sales.refunded_total) as net,
                SUM(sales.discount_total) as discounts, SUM(CASE WHEN sales.refunded_total > 0 THEN 1 ELSE 0 END) as partly')
            ->groupBy('sales.cashier_id')
            ->get();

        $units = $this->lines()->toBase()->selectRaw('sales.cashier_id, COALESCE(SUM('.self::KEPT.'), 0) as units')
            ->groupBy('sales.cashier_id')->pluck('units', 'cashier_id');
        $refunded = $this->sales()->where('sales.status', 'refunded')->toBase()
            ->selectRaw('sales.cashier_id, COUNT(*) as n')->groupBy('sales.cashier_id')->pluck('n', 'cashier_id');

        $rows = $sales->map(function ($row) use ($units, $refunded) {
            $count = (int) $row->n;
            $total = (float) $row->net;

            return [
                'cashier_id' => $row->cashier_id ?: null,
                'name' => $row->name ?? 'Unassigned',
                'transactions' => $count,
                'total_sales' => round($total, 2),
                'average_order_value' => $count > 0 ? round($total / $count, 2) : 0,
                'items_per_sale' => $count > 0 ? round((int) ($units[$row->cashier_id ?? ''] ?? 0) / $count, 1) : 0,
                'discounts' => round((float) $row->discounts, 2),
                'refunds' => (int) ($refunded[$row->cashier_id ?? ''] ?? 0) + (int) $row->partly,
            ];
        })->sortByDesc('total_sales')->values();

        return ['rows' => $rows];
    }

    /** @return array<int, array{rate: float, taxable: float, tax: float, gross: float, lines: int}> */
    public function byRate(): array
    {
        return $this->perProductRate()
            ->groupBy(fn ($row) => (string) (float) $row->tax_rate)
            ->map(function (Collection $rows, string $rate) {
                $taxable = (float) $rows->sum('revenue');
                $tax = (float) $rows->sum('tax');

                return [
                    'rate' => (float) $rate,
                    'taxable' => round($taxable, 2),
                    'tax' => round($tax, 2),
                    'gross' => round($taxable + $tax, 2),
                    'lines' => (int) $rows->sum('line_count'),
                ];
            })
            ->sortByDesc('rate')
            ->values()
            ->all();
    }

    /** Stock on hand valued at cost (variant's, else product's), by category and by branch. */
    public static function stockValuation(string $branchId): array
    {
        $base = fn () => BranchAccess::apply(StockLevel::query())
            ->where('stock_levels.quantity', '>', 0)
            ->when($branchId !== 'all', fn ($q) => $q->where('stock_levels.branch_id', $branchId))
            ->join('products as p', fn ($j) => $j->on('p.id', '=', 'stock_levels.product_id')->whereNull('p.deleted_at'))
            ->leftJoin('product_variants as pv', 'pv.id', '=', 'stock_levels.variant_id')
            ->toBase();
        $cost = 'COALESCE(pv.cost_price, p.cost_price)';
        $sums = "SUM(stock_levels.quantity) as quantity, COALESCE(SUM(stock_levels.quantity * COALESCE({$cost}, 0)), 0) as value,
            COALESCE(SUM(CASE WHEN {$cost} IS NULL THEN stock_levels.quantity ELSE 0 END), 0) as uncosted";

        $byCategory = $base()->leftJoin('product_categories as c', 'c.id', '=', 'p.category_id')
            ->selectRaw("COALESCE(c.name, 'Uncategorized') as category, {$sums}")
            ->groupByRaw("COALESCE(c.name, 'Uncategorized')")
            ->get();
        $byBranch = $base()->leftJoin('branches as b', 'b.id', '=', 'stock_levels.branch_id')
            ->selectRaw("COALESCE(b.name, 'Unknown') as branch, {$sums}")
            ->groupByRaw("COALESCE(b.name, 'Unknown')")
            ->get();

        $categories = $byCategory->map(fn ($r) => ['category' => $r->category, 'quantity' => (int) $r->quantity, 'value' => round((float) $r->value, 2)])
            ->sortByDesc('value')->values();

        return [
            'total_value' => round((float) $categories->sum('value'), 2),
            'total_units' => (int) $categories->sum('quantity'),
            'uncosted_units' => (int) $byCategory->sum('uncosted'),
            'by_category' => $categories,
            'by_branch' => $byBranch->map(fn ($r) => ['branch' => $r->branch, 'quantity' => (int) $r->quantity, 'value' => round((float) $r->value, 2)])
                ->sortByDesc('value')->values(),
        ];
    }

    /**
     * One pass over the kept lines: sums per product and VAT rate, with the
     * product's category. Totals, categories, products and VAT add these up.
     */
    private function perProductRate(): Collection
    {
        return $this->perProductRate ??= $this->lines()->toBase()
            ->leftJoin('product_categories as c', 'c.id', '=', 'p.category_id')
            ->select(['si.product_id', 'si.tax_rate', DB::raw("MAX(COALESCE(c.name, 'Uncategorized')) as category"), ...self::lineSums()])
            ->groupBy('si.product_id', 'si.tax_rate')
            ->get()
            ->map(function ($row) {
                foreach (['revenue', 'cogs', 'uncosted', 'tax'] as $field) {
                    $row->{$field} = (float) $row->{$field};
                }
                $row->units = (int) $row->units;
                $row->line_count = (int) $row->line_count;

                return $row;
            });
    }

    /* ---------- Days ---------- */

    /**
     * Adds 15-minute slots up into the store's local days.
     *
     * @return array<string, array<string, float>> keyed by Y-m-d
     */
    private function byDay(Collection $slots, array $fields): array
    {
        // One plain DateTime in the store's zone: a Carbon per slot cost about
        // 0.3 s on a 90-day range (8,640 slots). Same local date, DST included.
        $clock = new \DateTime('@0');
        $clock->setTimezone(new \DateTimeZone(Local::timezone()));
        $days = [];
        foreach ($slots as $row) {
            $day = $clock->setTimestamp((int) $row->slot * 900)->format('Y-m-d');
            foreach ($fields as $field) {
                $days[$day][$field] = ($days[$day][$field] ?? 0) + (float) $row->{$field};
            }
        }

        return $days;
    }

    /** One row per local day in the range. */
    private function eachDay(callable $value): array
    {
        $rows = [];
        for ($day = CarbonImmutable::parse($this->range->fromString()); $day->lte($this->range->to); $day = $day->addDay()) {
            $rows[] = ['date' => $day->format('M j'), ...$value($day->toDateString())];
        }

        return $rows;
    }
}
