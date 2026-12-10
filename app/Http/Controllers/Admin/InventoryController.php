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
use App\Support\CurrentStore;
use App\Support\Local;
use App\Support\Paging;
use App\Support\StoreRule;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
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

        // Stock per product at the branches in view, summed in the database.
        $stockByProduct = $this->stockInView($branchId)
            ->selectRaw('sl.product_id, SUM(sl.quantity) as stock')
            ->groupBy('sl.product_id');
        $stock = 'COALESCE(st.stock, 0)';
        $status = "CASE WHEN {$stock} <= 0 THEN 'out' WHEN {$stock} <= products.reorder_point THEN 'low' ELSE 'in_stock' END";
        $withStock = fn () => Product::query()->leftJoinSub($stockByProduct, 'st', 'st.product_id', '=', 'products.id');

        $search = $request->string('search')->trim()->toString();
        $statusFilter = in_array($request->query('status'), ['in_stock', 'low', 'out'], true) ? $request->query('status') : null;

        $columns = ['products.id', 'products.name', 'products.sku', 'products.category_id', 'products.reorder_point', 'products.cost_price', 'products.updated_at'];
        $matching = fn ($q) => $q->when($search, fn ($q) => $q->where(fn ($q) => $q->where('products.name', 'like', "%{$search}%")
            ->orWhere('products.sku', 'like', "%{$search}%")
            ->orWhere('products.barcode', 'like', "%{$search}%")));

        if ($statusFilter) {
            // Filtering by stock status needs every product's stock.
            $page = $withStock()
                ->select($columns)
                ->selectRaw("{$stock} as stock, {$status} as stock_status")
                ->with('category:id,name')
                ->withExists('variants')
                ->tap($matching)
                ->whereRaw("{$status} = ?", [$statusFilter])
                ->orderBy('products.name')->orderBy('products.id')
                ->paginate(Paging::PER_PAGE)->withQueryString();
        } else {
            // Otherwise the page comes from products alone, and stock is summed
            // for the products on it: at 30,000 products this saves two passes
            // over every stock level.
            $page = Product::query()
                ->select($columns)
                ->with('category:id,name')
                ->withExists('variants')
                ->tap($matching)
                ->orderBy('products.name')->orderBy('products.id')
                ->paginate(Paging::PER_PAGE)->withQueryString();

            $onPage = $this->stockInView($branchId)
                ->whereIn('sl.product_id', $page->getCollection()->pluck('id'))
                ->groupBy('sl.product_id')
                ->selectRaw('sl.product_id, SUM(sl.quantity) as stock')
                ->pluck('stock', 'product_id');

            $page->getCollection()->each(function (Product $product) use ($onPage) {
                $product->stock = (int) ($onPage[$product->id] ?? 0);
                $product->stock_status = match (true) {
                    $product->stock <= 0 => 'out',
                    $product->stock <= $product->reorder_point => 'low',
                    default => 'in_stock',
                };
            });
        }

        // When each product on this page last moved (B50).
        $lastMoved = BranchAccess::apply(StockMovement::query())
            ->when($branchId !== 'all', fn ($q) => $q->where('branch_id', $branchId))
            ->whereIn('product_id', $page->getCollection()->pluck('id'))
            ->groupBy('product_id')
            ->selectRaw('product_id, max(created_at) as last_at')
            ->pluck('last_at', 'product_id');

        $branchLabel = $branchId === 'all' ? 'All branches' : $branches->firstWhere('id', (int) $branchId)?->name;
        $rows = $page->getCollection()->map(function (Product $product) use ($lastMoved, $branchLabel) {
            $lastAt = $lastMoved->get($product->id);

            return [
                'id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'category' => $product->category?->name,
                'has_variants' => (bool) $product->variants_exists,
                'reorder_point' => $product->reorder_point,
                'stock' => (int) $product->stock,
                'status' => $product->stock_status,
                'updated_at' => ($lastAt ? Carbon::parse($lastAt) : $product->updated_at)->diffForHumans(),
                'cost_price' => $product->cost_price !== null ? (float) $product->cost_price : null,
                'branch_label' => $branchLabel,
            ];
        });

        // Two passes over the stock levels. (One combined query was tried: it was slower.)
        $counts = $withStock()->toBase()
            ->selectRaw('COUNT(*) as skus')
            ->selectRaw("SUM(CASE WHEN {$stock} <= 0 THEN 1 ELSE 0 END) as out_of_stock")
            ->selectRaw("SUM(CASE WHEN {$stock} > 0 AND {$stock} <= products.reorder_point THEN 1 ELSE 0 END) as low_stock")
            ->selectRaw("SUM(CASE WHEN {$stock} > 0 AND products.cost_price IS NULL AND NOT EXISTS (SELECT 1 FROM product_variants pv WHERE pv.product_id = products.id AND pv.cost_price IS NOT NULL) THEN 1 ELSE 0 END) as uncosted")
            ->first();

        $summary = [
            'total_skus' => (int) $counts->skus,
            // Valued at average cost, not selling price (B28): the variant's cost, else the product's.
            // Items with no known cost are counted separately.
            'total_stock_value' => (int) round((float) $this->stockInView($branchId)
                ->join('products as p', fn ($j) => $j->on('p.id', '=', 'sl.product_id')->whereNull('p.deleted_at'))
                ->leftJoin('product_variants as pv', 'pv.id', '=', 'sl.variant_id')
                ->sum(DB::raw('CASE WHEN sl.quantity > 0 THEN sl.quantity ELSE 0 END * COALESCE(pv.cost_price, p.cost_price, 0)'))),
            'uncosted_items' => (int) $counts->uncosted,
            'low_stock' => (int) $counts->low_stock,
            'out_of_stock' => (int) $counts->out_of_stock,
        ];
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
            'pagination' => Paging::meta($page),
            'filters' => ['search' => $search, 'status' => $statusFilter],
            'history' => $history,
            'batches' => $batches,
        ]);
    }

    /** Stock rows at the branches the user may see (all, or the one picked). */
    private function stockInView(string|int $branchId): Builder
    {
        return DB::table('stock_levels as sl')
            ->where('sl.store_id', CurrentStore::id())
            ->when(BranchAccess::ids() !== null, fn ($q) => $q->whereIn('sl.branch_id', BranchAccess::ids()))
            ->when($branchId !== 'all', fn ($q) => $q->where('sl.branch_id', (int) $branchId));
    }

    /**
     * Products for the adjust, transfer, request and count dialogs, found as
     * the user types (or by id), with their stock at each branch they can see.
     */
    public function products(Request $request): JsonResponse
    {
        $search = $request->string('search')->trim()->toString();
        $ids = array_filter(array_map('intval', (array) $request->query('ids', [])));

        $products = Product::query()
            ->with(['variants:id,product_id,name,sku'])
            ->when($ids, fn ($q) => $q->whereIn('id', array_slice($ids, 0, 50)))
            ->when(! $ids && $search, function ($q) use ($search) {
                $q->where(fn ($q) => $q->where('name', 'like', "%{$search}%")
                    ->orWhere('sku', 'like', "%{$search}%")
                    ->orWhere('barcode', $search)
                    ->orWhereHas('variants', fn ($v) => $v->where('sku', $search)));
            })
            // Exact codes first, so a scanned barcode is the top match.
            ->when(! $ids && $search, fn ($q) => $q->orderByRaw('CASE WHEN barcode = ? OR sku = ? THEN 0 ELSE 1 END', [$search, $search]))
            ->orderBy('name')
            ->limit($ids ? 50 : max(1, min(50, (int) $request->query('limit', 20))))
            ->get(['id', 'name', 'sku', 'barcode']);

        $levels = BranchAccess::apply(StockLevel::query())
            ->whereIn('product_id', $products->pluck('id'))
            ->get(['product_id', 'variant_id', 'branch_id', 'quantity'])
            ->groupBy('product_id');

        return response()->json($products->map(fn (Product $p) => [
            'id' => $p->id,
            'name' => $p->name,
            'sku' => $p->sku,
            'variants' => $p->variants->map(fn ($v) => ['id' => $v->id, 'name' => $v->name, 'sku' => $v->sku])->values(),
            'stock' => ($levels[$p->id] ?? collect())->map(fn (StockLevel $l) => [
                'variant_id' => $l->variant_id,
                'branch_id' => $l->branch_id,
                'quantity' => (int) $l->quantity,
            ])->values(),
        ]));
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

        return back()->with('status', __('Transfer request sent.'));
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
            throw ValidationException::withMessages(['lines' => __('Each product can only be counted once per count.')]);
        }

        $count = StockService::count((int) $validated['branch_id'], $validated['lines'], $validated['notes'] ?? null);

        $changed = $count->items()->where('difference', '!=', 0)->count();
        $branch = Branch::find($validated['branch_id']);
        Activity::log('inventory.count', "Recorded stock count #{$count->id} at {$branch?->name}: {$lines->count()} line(s), {$changed} changed");

        return back()->with('status', __('Stock count saved. :changed of :total line(s) changed.', ['changed' => $changed, 'total' => $lines->count()]));
    }
}
