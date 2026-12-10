<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StoreSetting;
use App\Models\User;
use App\Services\SaleService;
use App\Services\ShiftService;
use App\Support\Activity;
use App\Support\BranchAccess;
use App\Support\CsvSafe;
use App\Support\DateRange;
use App\Support\Local;
use App\Support\Paging;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SalesController extends Controller
{
    public function index(Request $request): Response
    {
        [$query, $filters] = $this->filteredQuery($request);

        // The totals cover the whole range, counted in the database; only one
        // page of rows is loaded (B50).
        $totals = (clone $query)->toBase()->selectRaw("
            sum(case when status = 'completed' then total - refunded_total else 0 end) as net,
            sum(case when status = 'completed' then 1 else 0 end) as completed,
            sum(case when status <> 'voided' then refunded_total else 0 end) as refunds
        ")->first();
        $completed = (int) $totals->completed;

        $summary = [
            // Completed sales less anything refunded from them since.
            'total_sales' => round((float) $totals->net, 2),
            // Completed sales only: voided and fully refunded ones aren't transactions (B31).
            'total_transactions' => $completed,
            'average_order_value' => $completed > 0 ? round((float) $totals->net / $completed, 2) : 0,
            'total_refunds' => round((float) $totals->refunds, 2),
        ];

        $page = $query
            ->with(['branch:id,name', 'cashier:id,name', 'customer', 'payments', 'items.product', 'items.variant'])
            ->orderByDesc('sold_at')
            ->orderByDesc('id')
            ->paginate(Paging::PER_PAGE)
            ->withQueryString();

        $rows = $page->getCollection()->map(fn (Sale $sale) => $this->transform($sale));

        return Inertia::render('Admin/Sales/Index', [
            'filters' => $filters,
            'branches' => BranchAccess::branches(),
            'cashiers' => User::inCurrentStore()->orderBy('name')->get(['id', 'name']),
            'summary' => $summary,
            'sales' => $rows,
            'pagination' => Paging::meta($page),
        ]);
    }

    /**
     * Refund some or all of a sale. Without lines, everything not yet refunded
     * goes back. Money returns the way it came in (see SaleService::refund).
     */
    public function refund(Request $request, Sale $sale): RedirectResponse
    {
        BranchAccess::authorize($sale->branch_id);
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
            'method' => ['nullable', Rule::in(SaleService::MONEY_METHODS)],
            'restock' => ['nullable', 'boolean'],
            'lines' => ['nullable', 'array'],
            'lines.*.sale_item_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'integer', 'min:0'],
        ]);

        $lines = collect($validated['lines'] ?? $sale->items->map(fn (SaleItem $item) => [
            'sale_item_id' => $item->id,
            'quantity' => $item->refundableQuantity(),
        ]))->filter(fn ($line) => $line['quantity'] > 0)->values()->all();

        $refund = SaleService::refund($sale, $lines, $validated['method'] ?? 'cash', $validated['reason'], $request->user(),
            ShiftService::current($request->user()), $validated['restock'] ?? true);
        Activity::log('sale.refund', "Refunded {$refund->amount} on {$sale->sale_number}: {$validated['reason']}");

        return back()->with('status', $sale->fresh()->status === 'refunded' ? 'sale-refunded' : 'Part of the sale was refunded.');
    }

    public function void(Request $request, Sale $sale): RedirectResponse
    {
        BranchAccess::authorize($sale->branch_id);
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        SaleService::void($sale, $validated['reason'], $request->user(), ShiftService::current($request->user()));
        Activity::log('sale.void', "Voided {$sale->sale_number}: {$validated['reason']}");

        return back()->with('status', 'sale-voided');
    }

    /** A printable 58 or 80 mm receipt; reprints come here too. */
    public function receipt(Request $request, Sale $sale): Response
    {
        BranchAccess::authorize($sale->branch_id);
        $sale->load(['branch', 'cashier:id,name', 'customer', 'items.product:id,name,sku', 'items.variant:id,name', 'payments', 'refunds']);
        $settings = StoreSetting::current();

        return Inertia::render('Admin/Sales/Receipt', [
            'sale' => [
                'sale_number' => $sale->sale_number,
                'sold_at' => Local::dateTime($sale->sold_at),
                'status' => $sale->status,
                'branch' => ['name' => $sale->branch?->name, 'address' => $sale->branch?->address, 'phone' => $sale->branch?->phone],
                'cashier' => $sale->cashier?->name,
                'customer' => $sale->customer ? [
                    'name' => $sale->customer->name,
                    'phone' => $sale->customer->phone,
                    'points' => $sale->customer->loyalty_points,
                    'due' => (float) $sale->customer->due_balance,
                ] : null,
                'items' => $sale->items->map(fn (SaleItem $item) => [
                    'name' => $item->product?->name.($item->variant ? " — {$item->variant->name}" : ''),
                    'quantity' => $item->quantity,
                    'unit_price' => (float) $item->unit_price,
                    'gross' => round((float) $item->unit_price * $item->quantity, 2),
                    'discount' => (float) $item->discount,
                    'tax' => (float) $item->tax,
                    'tax_rate' => (float) $item->tax_rate,
                    'refunded_quantity' => $item->refunded_quantity,
                ]),
                'discount_total' => (float) $sale->discount_total,
                'tax_total' => (float) $sale->tax_total,
                'total' => (float) $sale->total,
                'payments' => $sale->payments->map(fn ($p) => ['method' => $p->method, 'amount' => (float) $p->amount]),
                'amount_tendered' => $sale->amount_tendered !== null ? (float) $sale->amount_tendered : null,
                'change_due' => (float) $sale->change_due,
                'points_redeemed' => $sale->points_redeemed,
                'points_earned' => $sale->points_earned,
                'refunded_total' => (float) $sale->refunded_total,
            ],
            'store' => [
                'name' => $settings->store_name,
                'phone' => $settings->phone,
                'address' => $settings->address,
                'logo_url' => $settings->receipt_logo_enabled && $settings->logo_path ? Storage::disk('public')->url($settings->logo_path) : null,
                'header' => $settings->receipt_header,
                'footer' => $settings->receipt_footer,
                'currency' => $settings->currency_symbol ?: '৳',
                'tax_inclusive' => (bool) $settings->tax_inclusive,
                'paper' => $settings->receipt_paper ?: '80',
                'locale' => $settings->receipt_locale ?: 'en',
                // Bangla digits only on a Bangla receipt.
                'bangla_digits' => ($settings->receipt_locale === 'bn') && $settings->receipt_bangla_digits,
            ],
            'autoPrint' => $request->boolean('print'),
        ]);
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
                    Local::at($sale->sold_at)->format('Y-m-d H:i'),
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
        $range = DateRange::fromRequest($request, Local::today()->subDays(29));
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
            'sold_at' => Local::dateTime($sale->sold_at),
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
            'partly_refunded' => $sale->isPartlyRefunded(),
            'refunded_total' => (float) $sale->refunded_total,
            'due_amount' => (float) $sale->due_amount,
            'points_redeemed' => $sale->points_redeemed,
            'points_earned' => $sale->points_earned,
            'change_due' => (float) $sale->change_due,
            'receipt_url' => route('admin.sales.receipt', $sale),
            // Rung up without a connection and sent later; issues are what differed from the catalogue.
            'offline' => (bool) $sale->offline,
            'synced_at' => Local::dateTime($sale->synced_at),
            'sync_issues' => $sale->sync_issues ?? [],
            'void_reason' => $sale->void_reason,
            'refund_reason' => $sale->refund_reason,
            'voided_at' => Local::dateTime($sale->voided_at),
            'refunded_at' => Local::dateTime($sale->refunded_at),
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
                'amount' => $item->gross(),
                'refunded_quantity' => $item->refunded_quantity,
                'returnable' => $item->refundableQuantity(),
            ]),
            'payments' => $sale->payments->map(fn ($p) => [
                'method' => $p->method,
                'amount' => (float) $p->amount,
            ]),
        ];
    }
}
