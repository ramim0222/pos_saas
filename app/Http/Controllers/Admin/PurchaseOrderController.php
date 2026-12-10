<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Services\StockService;
use App\Support\Activity;
use App\Support\BranchAccess;
use App\Support\Local;
use App\Support\Paging;
use App\Support\StoreRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PurchaseOrderController extends Controller
{
    public function index(Request $request): Response
    {
        // With is_active, so the order form can grey out closed branches (B38).
        $branches = BranchAccess::apply(Branch::query(), 'id')->orderBy('name')->get(['id', 'name', 'is_active']);

        // Spend and payments summed in two queries, not two per supplier (B50).
        $spend = PurchaseOrder::whereIn('status', ['sent', 'partially_received', 'received'])
            ->selectRaw('supplier_id, sum(total_amount) as spend')->groupBy('supplier_id')->pluck('spend', 'supplier_id');
        $paid = SupplierPayment::selectRaw('supplier_id, sum(amount) as paid')->groupBy('supplier_id')->pluck('paid', 'supplier_id');

        $suppliers = Supplier::withCount('purchaseOrders')->orderBy('name')->get()->map(fn (Supplier $s) => [
            'id' => $s->id,
            'name' => $s->name,
            'contact_person' => $s->contact_person,
            'phone' => $s->phone,
            'email' => $s->email,
            'address' => $s->address,
            'payment_terms' => $s->payment_terms,
            'notes' => $s->notes,
            'is_active' => $s->is_active,
            'total_pos' => $s->purchase_orders_count,
            'total_spend' => round((float) ($spend[$s->id] ?? 0), 2),
            'outstanding_balance' => round(max(0, (float) ($spend[$s->id] ?? 0) - (float) ($paid[$s->id] ?? 0)), 2),
        ]);

        // One page of orders, filtered in the database. Products for the order form
        // are searched as the user types (InventoryController::products), and a
        // supplier's orders and payments load when its panel opens (history()).
        $filters = array_filter([
            'search' => $request->string('search')->trim()->toString(),
            'status' => in_array($request->query('status'), PurchaseOrder::STATUSES, true) ? $request->query('status') : '',
        ]);

        $page = BranchAccess::apply(PurchaseOrder::query())
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($filters['search'] ?? null, fn ($q, $search) => $q->where(fn ($q) => $q
                ->where('po_number', 'like', "%{$search}%")
                ->orWhereHas('supplier', fn ($s) => $s->where('name', 'like', "%{$search}%"))))
            ->with(['supplier:id,name', 'branch:id,name', 'items.product:id,name,sku', 'items.variant:id,name'])
            ->latest('order_date')
            ->latest('id')
            ->paginate(Paging::PER_PAGE)
            ->withQueryString();

        return Inertia::render('Admin/Purchases/Index', [
            'branches' => $branches,
            'suppliers' => $suppliers,
            'purchaseOrders' => $page->getCollection()->map(fn (PurchaseOrder $po) => $this->transform($po)),
            'pagination' => Paging::meta($page),
            'filters' => (object) $filters,
        ]);
    }

    /** A supplier's orders (at the branches this user can see) and payments, for its panel. */
    public function history(Supplier $supplier): JsonResponse
    {
        $orders = BranchAccess::apply($supplier->purchaseOrders()->getQuery())
            ->with(['supplier:id,name', 'branch:id,name', 'items.product:id,name,sku', 'items.variant:id,name'])
            ->latest('order_date')
            ->latest('id')
            ->get()
            ->map(fn (PurchaseOrder $po) => $this->transform($po));

        $payments = $supplier->payments()
            ->with('purchaseOrder:id,po_number')
            ->orderByDesc('paid_at')
            ->get()
            ->map(fn (SupplierPayment $payment) => [
                'id' => $payment->id,
                'supplier_id' => $payment->supplier_id,
                'purchase_order_id' => $payment->purchase_order_id,
                'po_number' => $payment->purchaseOrder?->po_number,
                'amount' => (float) $payment->amount,
                'method' => $payment->method,
                'notes' => $payment->notes,
                'paid_at' => Local::date($payment->paid_at, true),
            ]);

        return response()->json(['orders' => $orders, 'payments' => $payments]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validatePurchaseOrder($request);

        BranchAccess::authorize($validated['branch_id']);

        DB::transaction(function () use ($validated) {
            $po = PurchaseOrder::create([
                'po_number' => $this->nextPoNumber(),
                'supplier_id' => $validated['supplier_id'],
                'branch_id' => $validated['branch_id'],
                'created_by' => request()->user()?->id,
                'status' => $validated['status'],
                'order_date' => Local::today(),
                'expected_delivery' => $validated['expected_delivery'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'total_amount' => 0,
            ]);

            $this->syncItems($po, $validated['items']);
        });

        Activity::log('purchase.create', 'Created a purchase order');

        return back()->with('status', 'purchase-order-created');
    }

    public function update(Request $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        BranchAccess::authorize($purchaseOrder->branch_id);

        if ($purchaseOrder->status !== 'draft') {
            throw ValidationException::withMessages(['status' => __('Only draft purchase orders can be edited.')]);
        }

        $validated = $this->validatePurchaseOrder($request, $purchaseOrder);
        BranchAccess::authorize($validated['branch_id']);

        DB::transaction(function () use ($validated, $purchaseOrder) {
            $purchaseOrder->update([
                'supplier_id' => $validated['supplier_id'],
                'branch_id' => $validated['branch_id'],
                'status' => $validated['status'],
                'expected_delivery' => $validated['expected_delivery'] ?? null,
                'notes' => $validated['notes'] ?? null,
            ]);

            $purchaseOrder->items()->delete();
            $this->syncItems($purchaseOrder, $validated['items']);
        });

        return back()->with('status', 'purchase-order-updated');
    }

    public function destroy(PurchaseOrder $purchaseOrder): RedirectResponse
    {
        BranchAccess::authorize($purchaseOrder->branch_id);

        if ($purchaseOrder->status !== 'draft') {
            throw ValidationException::withMessages(['status' => __('Only draft purchase orders can be deleted.')]);
        }

        $purchaseOrder->delete();

        Activity::log('purchase.delete', "Deleted draft {$purchaseOrder->po_number}");

        return back()->with('status', 'purchase-order-deleted');
    }

    public function send(PurchaseOrder $purchaseOrder): RedirectResponse
    {
        BranchAccess::authorize($purchaseOrder->branch_id);

        if ($purchaseOrder->status !== 'draft') {
            throw ValidationException::withMessages(['status' => __('Only draft purchase orders can be sent.')]);
        }

        $purchaseOrder->update(['status' => 'sent']);

        Activity::log('purchase.send', "Sent {$purchaseOrder->po_number} to the supplier");

        return back()->with('status', 'purchase-order-sent');
    }

    public function cancel(PurchaseOrder $purchaseOrder): RedirectResponse
    {
        BranchAccess::authorize($purchaseOrder->branch_id);

        if (! in_array($purchaseOrder->status, ['draft', 'sent'], true)) {
            throw ValidationException::withMessages(['status' => __('This purchase order can no longer be cancelled.')]);
        }

        $purchaseOrder->update(['status' => 'cancelled']);

        Activity::log('purchase.cancel', "Cancelled {$purchaseOrder->po_number}");

        return back()->with('status', 'purchase-order-cancelled');
    }

    public function receive(Request $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        BranchAccess::authorize($purchaseOrder->branch_id);

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_id' => ['required', StoreRule::exists('purchase_order_items')->where('purchase_order_id', $purchaseOrder->id)],
            'items.*.quantity' => ['required', 'integer', 'min:0', 'max:1000000'],
            'items.*.batch_number' => ['nullable', 'string', 'max:60'],
            'items.*.expiry_date' => ['nullable', 'date', 'after:2000-01-01'],
        ]);

        DB::transaction(function () use ($validated, $purchaseOrder) {
            // Lock the order: two people receiving at once must not both add the stock (B22).
            $order = PurchaseOrder::whereKey($purchaseOrder->id)->lockForUpdate()->firstOrFail();

            if (! in_array($order->status, ['sent', 'partially_received'], true)) {
                throw ValidationException::withMessages(['status' => __('This purchase order is not awaiting receiving.')]);
            }

            foreach ($validated['items'] as $i => $entry) {
                $item = PurchaseOrderItem::where('purchase_order_id', $order->id)->lockForUpdate()->findOrFail($entry['item_id']);

                $remaining = $item->quantity - $item->received_quantity;
                if ($entry['quantity'] > $remaining) {
                    throw ValidationException::withMessages(["items.{$i}.quantity" => __('Only :count left to receive on this line.', ['count' => $remaining])]);
                }
                if ($entry['quantity'] <= 0) {
                    continue;
                }

                $item->increment('received_quantity', $entry['quantity']);

                // Updates the average cost, adds the stock and, if a batch number is given, the batch.
                StockService::receive($item->product_id, $item->variant_id, $order->branch_id, (int) $entry['quantity'], (float) $item->unit_cost, 'purchase_receipt', [
                    'reason' => 'purchase',
                    'notes' => "Received against {$order->po_number}",
                ], [
                    'batch_number' => $entry['batch_number'] ?? null,
                    'expiry_date' => $entry['expiry_date'] ?? null,
                    'purchase_order_item_id' => $item->id,
                ]);
            }

            $order->load('items');
            $ordered = $order->items->sum('quantity');
            $received = $order->items->sum('received_quantity');

            $order->update([
                'status' => $received >= $ordered ? 'received' : ($received > 0 ? 'partially_received' : $order->status),
            ]);
        });

        Activity::log('purchase.receive', "Received stock for {$purchaseOrder->po_number}");

        return back()->with('status', 'purchase-order-received');
    }

    /**
     * New orders need an active supplier and branch (B38). A draft being
     * edited may keep the ones it already has, even if they were deactivated since.
     */
    private function validatePurchaseOrder(Request $request, ?PurchaseOrder $current = null): array
    {
        $activeOr = fn (?int $keep) => fn ($q) => $q->where(fn ($q) => $q->where('is_active', true)->when($keep, fn ($q) => $q->orWhere('id', $keep)));

        return $request->validate([
            'supplier_id' => ['required', StoreRule::exists('suppliers')->where($activeOr($current?->supplier_id))],
            'branch_id' => ['required', StoreRule::exists('branches')->where($activeOr($current?->branch_id))],
            'status' => ['required', 'in:draft,sent'],
            'expected_delivery' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', StoreRule::exists('products')],
            'items.*.variant_id' => ['nullable', StoreRule::exists('product_variants')],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0'],
        ], [
            'supplier_id.exists' => __('This supplier is inactive. Reactivate it or choose another.'),
            'branch_id.exists' => __('This branch is closed. Choose an open branch.'),
        ]);
    }

    private function syncItems(PurchaseOrder $po, array $items): void
    {
        $total = 0;

        foreach ($items as $item) {
            PurchaseOrderItem::create([
                'purchase_order_id' => $po->id,
                'product_id' => $item['product_id'],
                'variant_id' => $item['variant_id'] ?? null,
                'quantity' => $item['quantity'],
                'unit_cost' => $item['unit_cost'],
                'received_quantity' => 0,
            ]);

            $total += $item['quantity'] * $item['unit_cost'];
        }

        $po->update(['total_amount' => round($total, 2)]);
    }

    private function nextPoNumber(): string
    {
        do {
            $candidate = 'PO-'.(1030 + PurchaseOrder::count() + random_int(1, 999));
        } while (PurchaseOrder::where('po_number', $candidate)->exists());

        return $candidate;
    }

    private function transform(PurchaseOrder $po): array
    {
        return [
            'id' => $po->id,
            'po_number' => $po->po_number,
            'supplier_id' => $po->supplier_id,
            'supplier' => $po->supplier?->name,
            'branch_id' => $po->branch_id,
            'branch' => $po->branch?->name,
            'status' => $po->status,
            'order_date' => Local::date($po->order_date, true),
            'expected_delivery' => Local::date($po->expected_delivery, true),
            'expected_delivery_raw' => $po->expected_delivery?->format('Y-m-d'),
            'total_amount' => (float) $po->total_amount,
            'notes' => $po->notes,
            'receiving_progress' => $po->receiving_progress,
            'items' => $po->items->map(fn (PurchaseOrderItem $item) => [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'product' => $item->product?->name,
                'sku' => $item->product?->sku,
                'variant_id' => $item->variant_id,
                'variant' => $item->variant?->name,
                'quantity' => $item->quantity,
                'unit_cost' => (float) $item->unit_cost,
                'received_quantity' => $item->received_quantity,
                'line_total' => round($item->quantity * (float) $item->unit_cost, 2),
            ]),
        ];
    }
}
