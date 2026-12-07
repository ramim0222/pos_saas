<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use App\Services\StockService;
use App\Support\Activity;
use App\Support\BranchAccess;
use App\Support\CsvSafe;
use App\Support\DateRange;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SalesController extends Controller
{
    public function index(Request $request): Response
    {
        [$query, $filters] = $this->filteredQuery($request);

        $sales = $query
            ->with(['branch:id,name', 'cashier:id,name', 'customer', 'payments', 'items.product', 'items.variant'])
            ->orderByDesc('sold_at')
            ->get();

        $summary = [
            'total_sales' => (float) $sales->whereIn('status', ['completed'])->sum('total'),
            'total_transactions' => $sales->count(),
            'average_order_value' => $sales->where('status', 'completed')->count() > 0
                ? round($sales->where('status', 'completed')->avg('total'), 2)
                : 0,
            'total_refunds' => (float) $sales->where('status', 'refunded')->sum('total'),
        ];

        $rows = $sales->map(fn (Sale $sale) => $this->transform($sale));

        return Inertia::render('Admin/Sales/Index', [
            'filters' => $filters,
            'branches' => BranchAccess::branches(),
            'cashiers' => User::inCurrentStore()->orderBy('name')->get(['id', 'name']),
            'summary' => $summary,
            'sales' => $rows,
        ]);
    }

    public function refund(Request $request, Sale $sale): RedirectResponse
    {
        return $this->reverse($request, $sale, 'refund');
    }

    public function void(Request $request, Sale $sale): RedirectResponse
    {
        return $this->reverse($request, $sale, 'void');
    }

    /** Refund or void a completed sale and put its items back on the shelf. */
    private function reverse(Request $request, Sale $sale, string $action): RedirectResponse
    {
        BranchAccess::authorize($sale->branch_id);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        DB::transaction(function () use ($sale, $validated, $action) {
            // Lock the sale so a double click can't return the stock twice (B22).
            $locked = Sale::whereKey($sale->id)->lockForUpdate()->with('items')->firstOrFail();

            if ($locked->status !== 'completed') {
                throw ValidationException::withMessages(['status' => $action === 'refund' ? 'Only completed sales can be refunded.' : 'Only completed sales can be voided.']);
            }

            foreach ($locked->items as $item) {
                StockService::change($item->product_id, $item->variant_id, $locked->branch_id, (int) $item->quantity, "sale_{$action}", [
                    'reason' => $validated['reason'],
                    'notes' => ($action === 'void' ? 'Void' : 'Refund')." for {$locked->sale_number}",
                ]);
            }

            $locked->update($action === 'refund'
                ? ['status' => 'refunded', 'refund_reason' => $validated['reason'], 'refunded_at' => now()]
                : ['status' => 'voided', 'void_reason' => $validated['reason'], 'voided_at' => now()]);
        });

        $verb = $action === 'refund' ? 'Refunded' : 'Voided';
        Activity::log("sale.{$action}", "{$verb} {$sale->sale_number}: {$validated['reason']}");

        return back()->with('status', $action === 'refund' ? 'sale-refunded' : 'sale-voided');
    }

    public function export(Request $request): StreamedResponse
    {
        [$query] = $this->filteredQuery($request);

        $sales = $query->with(['branch', 'cashier', 'customer'])->orderByDesc('sold_at')->get();

        return response()->streamDownload(function () use ($sales) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['Sale #', 'Date', 'Branch', 'Cashier', 'Customer', 'Total', 'Status']);

            foreach ($sales as $sale) {
                fputcsv($handle, CsvSafe::row([
                    $sale->sale_number,
                    $sale->sold_at->format('Y-m-d H:i'),
                    $sale->branch?->name,
                    $sale->cashier?->name,
                    $sale->customer?->name,
                    $sale->total,
                    $sale->status,
                ]));
            }

            fclose($handle);
        }, 'sales-export.csv');
    }

    /**
     * One filter definition shared by the list and the CSV export, so the
     * export always contains exactly the rows on screen.
     */
    private function filteredQuery(Request $request): array
    {
        $range = DateRange::fromRequest($request, CarbonImmutable::today()->subDays(29));
        $branchId = $request->string('branch')->toString() ?: 'all';
        $cashierId = $request->string('cashier')->toString() ?: 'all';
        $method = $request->string('method')->toString() ?: 'all';
        $search = $request->string('search')->trim()->toString();

        $query = BranchAccess::apply(Sale::query())
            ->whereBetween('sold_at', $range->bounds())
            ->when($branchId !== 'all', fn (Builder $q) => $q->where('branch_id', $branchId))
            ->when($cashierId !== 'all', fn (Builder $q) => $q->where('cashier_id', $cashierId))
            ->when($method !== 'all', fn (Builder $q) => $q->whereHas('payments', fn ($p) => $p->where('method', $method)))
            ->when($search, fn (Builder $q) => $q->where(function ($q) use ($search) {
                $q->where('sale_number', 'like', "%{$search}%")
                    ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$search}%"));
            }));

        return [$query, [
            'from' => $range->fromString(),
            'to' => $range->toString(),
            'branch' => $branchId,
            'cashier' => $cashierId,
            'method' => $method,
            'search' => $search,
        ]];
    }

    private function transform(Sale $sale): array
    {
        return [
            'id' => $sale->id,
            'sale_number' => $sale->sale_number,
            'sold_at' => $sale->sold_at->format('d M Y, g:i A'),
            'branch' => $sale->branch?->name,
            'cashier' => $sale->cashier?->name,
            'customer' => $sale->customer ? [
                'name' => $sale->customer->name,
                'phone' => $sale->customer->phone,
                'email' => $sale->customer->email,
            ] : null,
            'items_count' => (int) $sale->items->sum('quantity'),
            'subtotal' => (float) $sale->subtotal,
            'discount_total' => (float) $sale->discount_total,
            'tax_total' => (float) $sale->tax_total,
            'total' => (float) $sale->total,
            'status' => $sale->status,
            'void_reason' => $sale->void_reason,
            'refund_reason' => $sale->refund_reason,
            'voided_at' => $sale->voided_at?->format('d M Y, g:i A'),
            'refunded_at' => $sale->refunded_at?->format('d M Y, g:i A'),
            'payment_methods' => $sale->payments->pluck('method')->unique()->values(),
            'items' => $sale->items->map(fn (SaleItem $item) => [
                'id' => $item->id,
                'product' => $item->product?->name,
                'variant' => $item->variant?->name,
                'quantity' => $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'discount' => (float) $item->discount,
                'tax' => (float) $item->tax,
                'line_total' => (float) $item->line_total,
            ]),
            'payments' => $sale->payments->map(fn ($p) => [
                'method' => $p->method,
                'amount' => (float) $p->amount,
            ]),
        ];
    }
}
