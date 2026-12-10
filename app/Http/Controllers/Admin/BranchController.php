<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Sale;
use App\Models\StockLevel;
use App\Models\Subscription;
use App\Models\TransferRequest;
use App\Models\User;
use App\Services\StockService;
use App\Support\Activity;
use App\Support\BranchAccess;
use App\Support\Local;
use App\Support\Plans;
use App\Support\StoreRule;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class BranchController extends Controller
{
    public function index(Request $request): Response
    {
        $branches = BranchAccess::apply(Branch::query(), 'id')->with([
            'manager',
            'staff',
            // Each branch's five biggest stock lines, in one query for all branches.
            'stockLevels' => fn ($q) => $q->where('quantity', '>', 0)->whereHas('product')
                ->with('product:id,name,sku')->orderByDesc('quantity')->orderBy('id')->limit(5),
        ])
            ->withCount('staff')
            ->orderBy('name')
            ->get();
        // Figures for every branch in a few grouped queries, not ten per branch (B50).
        $figures = $this->figures($branches->pluck('id')->all());
        $branches = $branches->map(fn (Branch $b) => $this->transform($b, $figures));

        $plan = Subscription::first()?->plan ?? Plans::TRIAL_PLAN;
        $limit = Plans::limit($plan, 'branches');

        $managers = User::inCurrentStore()->whereIn('role', ['owner', 'manager'])
            ->where('staff_status', 'active')
            ->orderBy('name')
            ->get(['id', 'name']);

        $transferRequests = BranchAccess::apply(TransferRequest::query(), 'from_branch_id')->with(['product:id,name,sku', 'fromBranch:id,name', 'toBranch:id,name', 'requester:id,name'])
            ->where('status', 'pending')
            ->latest()
            ->get()
            ->map(fn (TransferRequest $t) => [
                'id' => $t->id,
                'product' => $t->product?->name,
                'sku' => $t->product?->sku,
                'quantity' => $t->quantity,
                'from_branch' => $t->fromBranch?->name,
                'to_branch' => $t->toBranch?->name,
                'requested_by' => $t->requester?->name ?? 'System',
                'notes' => $t->notes,
                'created_at' => $t->created_at->diffForHumans(),
            ]);

        return Inertia::render('Admin/Branches/Index', [
            'branches' => $branches,
            'usage' => ['used' => Branch::count(), 'limit' => $limit, 'plan' => $plan],
            'managers' => $managers,
            'transferRequests' => $transferRequests,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validateBranch($request);

        $plan = Subscription::first()?->plan ?? Plans::TRIAL_PLAN;
        $limit = Plans::limit($plan, 'branches');
        $used = Branch::count();

        if ($limit !== null && $used >= $limit) {
            throw ValidationException::withMessages(['name' => __('You\'ve reached your :plan plan\'s branch limit (:limit). Upgrade to add more branches.', ['plan' => $plan, 'limit' => $limit])]);
        }

        Branch::create($validated + ['is_active' => true]);
        Activity::log('branch.create', "Added branch {$validated['name']}");

        return back()->with('status', 'branch-created');
    }

    public function update(Request $request, Branch $branch): RedirectResponse
    {
        $branch->update($this->validateBranch($request));
        Activity::log('branch.update', "Updated branch {$branch->name}");

        return back()->with('status', 'branch-updated');
    }

    public function deactivate(Branch $branch): RedirectResponse
    {
        $branch->update(['is_active' => false]);
        Activity::log('branch.deactivate', "Deactivated branch {$branch->name}");

        return back()->with('status', 'branch-deactivated');
    }

    public function reactivate(Branch $branch): RedirectResponse
    {
        $branch->update(['is_active' => true]);
        Activity::log('branch.reactivate', "Reactivated branch {$branch->name}");

        return back()->with('status', 'branch-reactivated');
    }

    public function approveTransfer(Request $request, TransferRequest $transferRequest): RedirectResponse
    {
        BranchAccess::authorize($transferRequest->from_branch_id);

        DB::transaction(function () use ($request, $transferRequest) {
            // Lock the request so two clicks can't approve it twice (B22).
            $locked = TransferRequest::whereKey($transferRequest->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'pending') {
                throw ValidationException::withMessages(['status' => __('This request has already been decided.')]);
            }

            // Moves the full quantity or fails with "Only N in stock": never a silent partial (B21).
            StockService::transfer($locked->product_id, $locked->variant_id, $locked->from_branch_id, $locked->to_branch_id, $locked->quantity, [
                'reason' => 'transfer_request',
                'notes' => "Approved transfer request #{$locked->id}",
                'error_key' => 'status',
            ]);

            $locked->update([
                'status' => 'approved',
                'decided_by' => $request->user()?->id,
                'decided_at' => now(),
            ]);
        });

        Activity::log('transfer.approve', "Approved transfer request #{$transferRequest->id}");

        return back()->with('status', 'transfer-approved');
    }

    public function rejectTransfer(Request $request, TransferRequest $transferRequest): RedirectResponse
    {
        BranchAccess::authorize($transferRequest->from_branch_id);

        DB::transaction(function () use ($request, $transferRequest) {
            $locked = TransferRequest::whereKey($transferRequest->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'pending') {
                throw ValidationException::withMessages(['status' => __('This request has already been decided.')]);
            }

            $locked->update([
                'status' => 'rejected',
                'decided_by' => $request->user()?->id,
                'decided_at' => now(),
            ]);
        });

        Activity::log('transfer.reject', "Rejected transfer request #{$transferRequest->id}");

        return back()->with('status', 'transfer-rejected');
    }

    private function validateBranch(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'address' => ['nullable', 'string', 'max:500'],
            'phone' => ['nullable', 'string', 'max:40'],
            'manager_id' => ['nullable', StoreRule::exists('users')->whereIn('role', ['owner', 'manager'])],
            'business_hours' => ['nullable', 'array'],
        ]);
    }

    /**
     * Last 7 local days of sales (net of refunds) and stock value at cost,
     * for all the given branches at once.
     *
     * @return array{days: array<int, CarbonImmutable>, sales: array<int, array<string, float>>, stock: Collection}
     */
    private function figures(array $branchIds): array
    {
        $today = Local::today();
        $days = collect(range(6, 0))->map(fn (int $i) => $today->subDays($i))->all();

        $sales = [];
        Sale::whereIn('branch_id', $branchIds)
            ->where('status', 'completed')
            ->whereBetween('sold_at', Local::between($days[0], $today))
            ->get(['branch_id', 'sold_at', 'total', 'refunded_total'])
            ->each(function (Sale $sale) use (&$sales) {
                $day = Local::dateOf($sale->sold_at);
                $sales[$sale->branch_id][$day] = ($sales[$sale->branch_id][$day] ?? 0) + $sale->netTotal();
            });

        $stock = StockLevel::whereIn('stock_levels.branch_id', $branchIds)
            ->join('products', 'products.id', '=', 'stock_levels.product_id')
            ->leftJoin('product_variants', 'product_variants.id', '=', 'stock_levels.variant_id')
            ->whereNull('products.deleted_at')
            ->where('stock_levels.quantity', '>', 0)
            ->groupBy('stock_levels.branch_id')
            // Valued at average cost, not selling price (B28).
            ->selectRaw('stock_levels.branch_id as branch_id, sum(stock_levels.quantity * coalesce(product_variants.cost_price, products.cost_price, 0)) as value')
            ->pluck('value', 'branch_id');

        return ['days' => $days, 'sales' => $sales, 'stock' => $stock];
    }

    private function transform(Branch $b, array $figures): array
    {
        $byDay = $figures['sales'][$b->id] ?? [];
        $trend = collect($figures['days'])->map(fn ($day) => [
            'date' => $day->format('M j'),
            'revenue' => round((float) ($byDay[$day->toDateString()] ?? 0), 2),
        ])->all();
        $todaySales = end($trend)['revenue'];
        $stockValue = round((float) ($figures['stock'][$b->id] ?? 0), 2);

        $staffList = $b->staff->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'role' => $u->role])->values();

        $topStock = $b->stockLevels->map(fn (StockLevel $l) => ['product' => $l->product?->name, 'sku' => $l->product?->sku, 'quantity' => $l->quantity]);

        return [
            'id' => $b->id,
            'name' => $b->name,
            'address' => $b->address,
            'phone' => $b->phone,
            'manager' => $b->manager ? ['id' => $b->manager->id, 'name' => $b->manager->name] : null,
            'business_hours' => $b->business_hours,
            'is_active' => $b->is_active,
            'staff_count' => $b->staff_count,
            'today_sales' => (float) $todaySales,
            'stock_value' => (float) $stockValue,
            'sales_trend' => $trend,
            'staff_list' => $staffList,
            'top_stock' => $topStock,
        ];
    }
}
