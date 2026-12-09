<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\StockCount;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Models\TransferRequest;
use App\Services\StockService;
use App\Support\Activity;
use App\Support\BranchAccess;
use App\Support\StoreRule;
use App\Support\Local;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class InventoryController extends Controller
{
    public function index(Request $request): Response
    {
        $branches = BranchAccess::branches();
        $branchId = $request->input('branch', 'all');
        if ($branchId !== 'all' && ! $branches->contains('id', (int) $branchId)) {
            $branchId = 'all';
        }

        $products = Product::query()
            ->select(['id', 'name', 'sku', 'category_id', 'reorder_point', 'cost_price', 'updated_at'])
            ->with(['category:id,name', 'variants:id,product_id,name,sku,cost_price', 'stockLevels' => function ($query) use ($branchId) {
                $query->select(['id', 'product_id', 'variant_id', 'branch_id', 'quantity']);
                if (($ids = BranchAccess::ids()) !== null) {
                    $query->whereIn('branch_id', $ids);
                }
                if ($branchId !== 'all') {
                    $query->where('branch_id', $branchId);
                }
            }])
            ->orderBy('name')
            ->get();

        // One grouped query instead of one per product (B50).
        $lastMoved = BranchAccess::apply(StockMovement::query())
            ->when($branchId !== 'all', fn ($q) => $q->where('branch_id', $branchId))
            ->groupBy('product_id')
            ->selectRaw('product_id, max(created_at) as last_at')
            ->pluck('last_at', 'product_id');

        $rows = $products->map(function (Product $product) use ($branchId, $branches, $lastMoved) {
            $stock = (int) $product->stockLevels->sum('quantity');
            $lastAt = $lastMoved->get($product->id);

            return [
                'id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'category' => $product->category?->name,
                'has_variants' => $product->variants->isNotEmpty(),
                'reorder_point' => $product->reorder_point,
                'stock' => $stock,
                'status' => $stock <= 0 ? 'out' : ($stock <= $product->reorder_point ? 'low' : 'in_stock'),
                'updated_at' => ($lastAt ? \Illuminate\Support\Carbon::parse($lastAt) : $product->updated_at)->diffForHumans(),
                'cost_price' => $product->cost_price !== null ? (float) $product->cost_price : null,
                'branch_label' => $branchId === 'all' ? 'All branches' : $branches->firstWhere('id', (int) $branchId)?->name,
            ];
        });

        $summary = [
            'total_skus' => $products->count(),
            // Valued at average cost, not selling price (B28). Items with no known cost are counted separately.
            'total_stock_value' => (int) round($products->sum(fn (Product $p) => $p->stockLevels->sum(
                fn (StockLevel $l) => max(0, $l->quantity) * (float) ($p->variants->firstWhere('id', $l->variant_id)?->cost_price ?? $p->cost_price ?? 0)
            ))),
            'uncosted_items' => $products->filter(fn (Product $p) => $p->total_stock > 0 && $p->cost_price === null
                && $p->variants->every(fn ($v) => $v->cost_price === null))->count(),
            'low_stock' => $rows->where('status', 'low')->count(),
            'out_of_stock' => $rows->where('status', 'out')->count(),
        ];

        // The same products (already loaded with their variants) for the adjust and transfer pickers.
        $pickerProducts = $products->map(fn (Product $p) => [
            'id' => $p->id,
            'name' => $p->name,
            'sku' => $p->sku,
            'variants' => $p->variants->map(fn ($v) => ['id' => $v->id, 'name' => $v->name, 'sku' => $v->sku]),
        ]);

        $history = BranchAccess::apply(StockMovement::query())->with(['product:id,name', 'variant:id,name', 'branch:id,name', 'relatedBranch:id,name', 'user:id,name'])
            ->when($branchId !== 'all', fn ($q) => $q->where('branch_id', $branchId))
            ->latest()
            ->limit(50)
            ->get()
            ->map(fn (StockMovement $m) => [
                'id' => $m->id,
                'product' => $m->product?->name,
                'variant' => $m->variant?->name,
                'branch' => $m->branch?->name,
                'related_branch' => $m->relatedBranch?->name,
                'type' => $m->type,
                'quantity_delta' => $m->quantity_delta,
                'reason' => $m->reason,
                'notes' => $m->notes,
                'user' => $m->user?->name ?? 'System',
                'created_at' => Local::at($m->created_at)->format('d M, g:i A'),
            ]);

        $stockLevels = BranchAccess::apply(StockLevel::query())
            ->select('product_id', 'variant_id', 'branch_id', 'quantity')
            ->get()
            ->map(fn (StockLevel $level) => [
                'product_id' => $level->product_id,
                'variant_id' => $level->variant_id,
                'branch_id' => $level->branch_id,
                'quantity' => $level->quantity,
            ]);

        $batches = BranchAccess::apply(ProductBatch::query())->with(['product:id,name', 'branch:id,name'])
            ->when($branchId !== 'all', fn ($q) => $q->where('branch_id', $branchId))
            ->orderBy('expiry_date')
            ->get()
            ->map(fn (ProductBatch $b) => [
                'id' => $b->id,
                'product' => $b->product?->name,
                'branch' => $b->branch?->name,
                'batch_number' => $b->batch_number,
                'quantity' => $b->quantity,
                'expiry_date' => Local::date($b->expiry_date, true),
                'days_until_expiry' => $b->days_until_expiry,
            ]);

        $transferRequests = TransferRequest::query()
            ->with(['product:id,name', 'variant:id,name', 'fromBranch:id,name', 'toBranch:id,name', 'requester:id,name'])
            ->when(BranchAccess::ids() !== null, fn ($q) => $q->where(fn ($q) => $q->whereIn('from_branch_id', BranchAccess::ids())->orWhereIn('to_branch_id', BranchAccess::ids())))
            ->latest()
            ->limit(20)
            ->get()
            ->map(fn (TransferRequest $r) => [
                'id' => $r->id,
                'product' => $r->product?->name.($r->variant ? " ({$r->variant->name})" : ''),
                'quantity' => $r->quantity,
                'from' => $r->fromBranch?->name,
                'to' => $r->toBranch?->name,
                'status' => $r->status,
                'requested_by' => $r->requester?->name,
                'created_at' => Local::at($r->created_at)->format('d M, g:i A'),
            ]);

        return Inertia::render('Admin/Inventory/Index', [
            'branches' => $branches->map(fn ($b) => ['id' => $b->id, 'name' => $b->name]),
            // Stock can be requested from any branch of the store.
            'allBranches' => Branch::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'transferRequests' => $transferRequests,
            'recentCounts' => StockCount::query()
                ->when(BranchAccess::ids() !== null, fn ($q) => $q->whereIn('branch_id', BranchAccess::ids()))
                ->with(['branch:id,name', 'user:id,name'])->withCount(['items', 'items as changed_count' => fn ($q) => $q->where('difference', '!=', 0)])
                ->latest()->limit(10)->get()
                ->map(fn (StockCount $c) => [
                    'id' => $c->id,
                    'branch' => $c->branch?->name,
                    'user' => $c->user?->name ?? 'System',
                    'lines' => $c->items_count,
                    'changed' => $c->changed_count,
                    'created_at' => Local::at($c->created_at)->format('d M, g:i A'),
                ]),
            'selectedBranch' => $branchId,
            'summary' => $summary,
            'rows' => $rows,
            'products' => $pickerProducts,
            'history' => $history,
            'batches' => $batches,
            'stockLevels' => $stockLevels,
        ]);
    }

    public function adjust(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'product_id' => ['required', StoreRule::exists('products')],
            'variant_id' => ['nullable', StoreRule::exists('product_variants')->where('product_id', $request->input('product_id'))],
            'branch_id' => ['required', StoreRule::exists('branches')],
            'type' => ['required', 'in:add,remove'],
            'quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'reason' => ['required', 'in:damage,return,correction,other'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        BranchAccess::authorize($validated['branch_id']);
        StockService::requireMatchingVariant((int) $validated['product_id'], $validated['variant_id'] ?? null, 'variant_id');

        $delta = $validated['type'] === 'add' ? $validated['quantity'] : -$validated['quantity'];

        // Removing more than is on the shelf is refused, not quietly clamped to zero.
        StockService::change((int) $validated['product_id'], $validated['variant_id'] ?? null, (int) $validated['branch_id'], $delta, 'adjustment', [
            'reason' => $validated['reason'],
            'notes' => $validated['notes'] ?? null,
            'error_key' => 'quantity',
        ]);

        $product = Product::find($validated['product_id']);
        $sign = $delta > 0 ? '+' : '-';
        Activity::log('inventory.adjust', "Adjusted stock of {$product?->name} by {$sign}{$validated['quantity']} ({$validated['reason']})");

        return back()->with('status', 'stock-adjusted');
    }

    public function transfer(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'from_branch_id' => ['required', StoreRule::exists('branches'), 'different:to_branch_id'],
            'to_branch_id' => ['required', StoreRule::exists('branches')->where('is_active', true)],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', StoreRule::exists('products')],
            'items.*.variant_id' => ['nullable', StoreRule::exists('product_variants')],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
        ]);

        // Stock can leave only a branch the user works in; it may go to any branch of the store.
        BranchAccess::authorize($validated['from_branch_id']);

        // All lines move, or none do: a short line fails the whole transfer (B21).
        DB::transaction(function () use ($validated) {
            foreach ($validated['items'] as $i => $item) {
                StockService::requireMatchingVariant((int) $item['product_id'], $item['variant_id'] ?? null, "items.{$i}.variant_id");
                StockService::transfer((int) $item['product_id'], $item['variant_id'] ?? null, (int) $validated['from_branch_id'], (int) $validated['to_branch_id'], (int) $item['quantity'], [
                    'reason' => 'transfer',
                    'notes' => $validated['notes'] ?? null,
                    'error_key' => "items.{$i}.quantity",
                ]);
            }
        });

        $names = Branch::whereIn('id', [$validated['from_branch_id'], $validated['to_branch_id']])->pluck('name', 'id');
        Activity::log('inventory.transfer', 'Transferred '.count($validated['items'])." item(s) from {$names[$validated['from_branch_id']]} to {$names[$validated['to_branch_id']]}");

        return back()->with('status', 'stock-transferred');
    }

    /** Ask another branch for stock; a manager of that branch approves it (B25). */
    public function requestTransfer(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'product_id' => ['required', StoreRule::exists('products')],
            'variant_id' => ['nullable', StoreRule::exists('product_variants')->where('product_id', $request->input('product_id'))],
            'from_branch_id' => ['required', StoreRule::exists('branches')->where('is_active', true), 'different:to_branch_id'],
            'to_branch_id' => ['required', StoreRule::exists('branches')->where('is_active', true)],
            'quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        // You request stock into a branch you work in.
        BranchAccess::authorize($validated['to_branch_id']);
        StockService::requireMatchingVariant((int) $validated['product_id'], $validated['variant_id'] ?? null, 'variant_id');

        $transfer = TransferRequest::create($validated + ['requested_by' => $request->user()->id, 'status' => 'pending']);

        $product = Product::find($validated['product_id']);
        Activity::log('transfer.request', "Requested {$validated['quantity']} × {$product?->name} (request #{$transfer->id})");

        return back()->with('status', 'Transfer request sent.');
    }

    /** Record a stock count: counted quantities replace the books, differences are logged. */
    public function count(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', StoreRule::exists('branches')],
            'notes' => ['nullable', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'min:1', 'max:2000'],
            'lines.*.product_id' => ['required', StoreRule::exists('products')],
            'lines.*.variant_id' => ['nullable', StoreRule::exists('product_variants')],
            'lines.*.counted' => ['required', 'integer', 'min:0', 'max:1000000'],
        ]);

        BranchAccess::authorize($validated['branch_id']);

        $lines = collect($validated['lines']);
        foreach ($lines as $i => $line) {
            StockService::requireMatchingVariant((int) $line['product_id'], $line['variant_id'] ?? null, "lines.{$i}.variant_id");
        }
        if ($lines->map(fn ($l) => $l['product_id'].':'.($l['variant_id'] ?? 0))->duplicates()->isNotEmpty()) {
            throw ValidationException::withMessages(['lines' => 'Each product can only be counted once per count.']);
        }

        $count = StockService::count((int) $validated['branch_id'], $validated['lines'], $validated['notes'] ?? null);

        $changed = $count->items()->where('difference', '!=', 0)->count();
        $branch = Branch::find($validated['branch_id']);
        Activity::log('inventory.count', "Recorded stock count #{$count->id} at {$branch?->name}: {$lines->count()} line(s), {$changed} changed");

        return back()->with('status', "Stock count saved. {$changed} of {$lines->count()} line(s) changed.");
    }
}
