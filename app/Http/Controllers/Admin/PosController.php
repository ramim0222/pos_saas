<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\HeldCart;
use App\Models\ProductCategory;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Shift;
use App\Models\StoreSetting;
use App\Models\Subscription;
use App\Models\TillDevice;
use App\Models\User;
use App\Notifications\StoreAlert;
use App\Services\SaleService;
use App\Services\ShiftService;
use App\Support\Activity;
use App\Support\BranchAccess;
use App\Support\Local;
use App\Support\StoreRule;
use App\Support\TillCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The till. Its products come from catalog() and are kept on the device, so
 * the page itself stays small; pricing, checkout, customers, held carts and returns then go over JSON so
 * the cashier never waits on a page reload.
 */
class PosController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $shift = ShiftService::current($user)?->load('branch:id,name');
        $settings = StoreSetting::current();

        return Inertia::render('Admin/Pos/Index', [
            'branches' => BranchAccess::branches(activeOnly: true),
            'shift' => $shift ? $this->shiftData($shift) : null,
            // The products come from catalog() below and are kept on the device.
            'categories' => $shift ? ProductCategory::orderBy('name')->get(['id', 'name']) : [],
            'heldCarts' => $shift ? $this->heldCarts($shift) : [],
            'recentSales' => $shift ? $this->recentSales($shift) : [],
            'settings' => [
                'store_name' => $settings->store_name,
                'tax_inclusive' => (bool) $settings->tax_inclusive,
                'tax_classes' => $settings->tax_classes ?: StoreSetting::DEFAULT_TAX_CLASSES,
                'currency_symbol' => $settings->currency_symbol ?: '৳',
                'receipt_paper' => $settings->receipt_paper ?: '80',
                'receipt_locale' => $settings->receipt_locale ?: 'en',
                // Only used when the receipt is in Bangla.
                'receipt_bangla_digits' => ($settings->receipt_locale === 'bn') && $settings->receipt_bangla_digits,
                'loyalty_enabled' => (bool) $settings->loyalty_enabled,
                'loyalty_spend_per_point' => (float) $settings->loyalty_spend_per_point,
                'loyalty_point_value' => (float) $settings->loyalty_point_value,
            ],
        ]);
    }

    /* ---------- Shift ---------- */

    public function openShift(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', StoreRule::exists('branches')->where('is_active', true)],
            'opening_float' => ['required', 'numeric', 'min:0', 'max:10000000'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $shift = ShiftService::open($request->user(), (int) $validated['branch_id'], (float) $validated['opening_float'], $validated['notes'] ?? null);
        Activity::log('shift.open', "Opened a shift at {$shift->branch->name} with a float of {$shift->opening_float}");

        return back()->with('status', __('Shift opened. Ready to sell.'));
    }

    public function cash(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'in:in,out'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:10000000'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $shift = $this->requireShift($request);
        ShiftService::moveCash($shift, $validated['type'], (float) $validated['amount'], $validated['reason'], $request->user());
        Activity::log('shift.cash', ($validated['type'] === 'in' ? 'Put ' : 'Took ')."{$validated['amount']} ".($validated['type'] === 'in' ? 'into' : 'out of')." the drawer: {$validated['reason']}");

        return back()->with('status', $validated['type'] === 'in' ? 'Cash added to the drawer.' : 'Cash taken out of the drawer.');
    }

    public function closeShift(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'counted_cash' => ['required', 'numeric', 'min:0', 'max:100000000'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $shift = ShiftService::close($this->requireShift($request), (float) $validated['counted_cash'], $validated['notes'] ?? null, $request->user());
        Activity::log('shift.close', "Closed shift #{$shift->id}: counted {$shift->counted_cash}, expected {$shift->expected_cash}");

        return redirect()->route('admin.shifts.report', $shift)->with('status', __('Shift closed.'));
    }

    /* ---------- Selling ---------- */

    public function quote(Request $request): JsonResponse
    {
        $this->requireShift($request);
        $validated = $this->validateCart($request);
        $customer = ! empty($validated['customer_id']) ? Customer::with('group')->find($validated['customer_id']) : null;

        return response()->json(SaleService::quoteForTill(SaleService::price($validated, $customer)));
    }

    public function checkout(Request $request): JsonResponse
    {
        $shift = $this->requireShift($request);
        $validated = $this->validateCart($request) + $request->validate([
            'client_ref' => ['required', 'string', 'max:40'],
            'payments' => ['present', 'array', 'max:6'],
            'payments.*.method' => ['required', Rule::in(SaleService::TENDER_METHODS)],
            'payments.*.amount' => ['required', 'numeric', 'min:0.01', 'max:100000000'],
            'redeem_points' => ['nullable', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $sale = SaleService::checkout($validated, $request->user(), $shift);

        return response()->json(['sale' => $this->saleData($sale)]);
    }

    /**
     * A sale the till rang up while it had no connection, sent now that it has.
     * It goes into the shift it was sold in, by the cashier who sold it; sending
     * the same one twice returns the first. A sale that can't be recorded as it
     * was (points gone, totals that don't match) is refused with the reason and
     * stays on the till for the cashier to deal with.
     */
    public function sync(Request $request): JsonResponse
    {
        $validated = $this->validateCart($request) + $request->validate([
            'client_ref' => ['required', 'string', 'max:40'],
            'shift_id' => ['required', 'integer'],
            'sold_at' => ['required', 'date'],
            'total' => ['required', 'numeric', 'min:0', 'max:100000000'],
            'pins' => ['required', 'array'],
            'pins.group_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            // What a loyalty point was worth at the till, when points were used offline.
            'pins.point_value' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'pins.lines' => ['required', 'array', 'size:'.count((array) $request->input('items'))],
            'pins.lines.*.unit_price' => ['required', 'numeric', 'min:0', 'max:100000000'],
            'pins.lines.*.tax_rate' => ['required', 'numeric', 'min:0', 'max:100'],
            'payments' => ['present', 'array', 'max:6'],
            'payments.*.method' => ['required', Rule::in(SaleService::TENDER_METHODS)],
            'payments.*.amount' => ['required', 'numeric', 'min:0.01', 'max:100000000'],
            'redeem_points' => ['nullable', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        // Only the cashier's own shift: a sale can't be pushed into someone else's drawer.
        $shift = Shift::where('user_id', $request->user()->id)->find($validated['shift_id']);
        if (! $shift) {
            throw ValidationException::withMessages(['shift_id' => __('This sale belongs to a shift that isn\'t yours. Sign in as the cashier who made it to send it.')]);
        }

        $soldAt = Carbon::parse($validated['sold_at'])->utc();
        if ($soldAt->gt(now()->addMinutes(10)) || $soldAt->lt($shift->opened_at->copy()->subMinutes(5))) {
            throw ValidationException::withMessages(['sold_at' => __('The sale time is outside its shift. Check the till\'s clock.')]);
        }

        // A read-only store can still send what it sold before it became read-only.
        $subscription = Subscription::current();
        if ($subscription->isReadOnly() && $subscription->grace_ends_at && $soldAt->gt($subscription->grace_ends_at->copy()->endOfDay())) {
            throw ValidationException::withMessages(['sold_at' => __('The store was read-only when this was sold. Renew to record new sales.')]);
        }

        $alreadyHere = Sale::where('client_ref', $validated['client_ref'])->exists();
        $sale = SaleService::checkout($validated + ['offline' => [
            'sold_at' => $soldAt,
            'total' => $validated['total'],
            'pins' => $validated['pins'],
        ]], $request->user(), $shift);

        if (! $alreadyHere) {
            Activity::log('sale.offline', "Sent {$sale->sale_number}, sold offline at ".Local::dateTime($sale->sold_at).($sale->sync_issues ? ' (needs a look)' : ''));
            if ($sale->sync_issues) {
                $this->tellManagers($sale);
            }
        }

        return response()->json(['sale' => $this->saleData($sale), 'issues' => $sale->sync_issues ?? []]);
    }

    /**
     * A till reports the offline sales it is holding (all of them on this
     * device, whoever rang them up), so owners can see a device that has gone
     * quiet with sales on it.
     */
    public function device(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'device_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
            'label' => ['nullable', 'string', 'max:120'],
            'branch_id' => ['nullable', 'integer', StoreRule::exists('branches')],
            'waiting' => ['required', 'integer', 'min:0', 'max:100000'],
            'problems' => ['required', 'integer', 'min:0', 'max:100000'],
            'waiting_total' => ['required', 'numeric', 'min:0', 'max:1000000000'],
            'oldest_waiting_at' => ['nullable', 'date'],
        ]);

        TillDevice::updateOrCreate(['device_id' => $validated['device_id']], [
            'label' => $validated['label'] ?? null,
            'user_id' => $request->user()->id,
            'branch_id' => $validated['branch_id'] ?? null,
            'waiting' => $validated['waiting'],
            'problems' => $validated['problems'],
            'waiting_total' => $validated['waiting_total'],
            'oldest_waiting_at' => isset($validated['oldest_waiting_at']) ? Carbon::parse($validated['oldest_waiting_at'])->utc() : null,
            'reported_at' => now(),
            // Heard from again: a later silence is news again.
            'alerted_at' => null,
        ]);

        return response()->json(['ok' => true]);
    }

    /** Owners and managers hear about an offline sale that didn't match the catalogue. */
    private function tellManagers(Sale $sale): void
    {
        $users = User::inCurrentStore()->whereIn('role', ['owner', 'manager'])->where('staff_status', 'active')->get();
        foreach ($users as $user) {
            $user->notify(new StoreAlert(
                kind: 'offline_sync',
                title: ['Offline sale :number needs a look', ['number' => $sale->sale_number]],
                body: implode(' ', $sale->sync_issues),
                url: route('admin.sales.index', ['search' => $sale->sale_number, 'from' => Local::dateOf($sale->sold_at)]),
            ));
        }
    }

    /* ---------- Customers ---------- */

    public function customers(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('q', ''));

        $customers = Customer::with('group:id,name,discount_percent')
            ->when($term !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', "%{$term}%")->orWhere('phone', 'like', "%{$term}%")))
            ->orderBy('name')
            ->limit(12)
            ->get();

        return response()->json(['customers' => $customers->map(fn (Customer $c) => $this->customerData($c))]);
    }

    public function storeCustomer(Request $request): JsonResponse
    {
        abort_unless(Gate::allows('customers.manage'), 403);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:30', StoreRule::unique('customers', 'phone')],
        ]);

        $customer = Customer::create($validated);
        Activity::log('customer.create', "Added customer {$customer->name} at the till");

        return response()->json(['customer' => $this->customerData($customer->load('group'))]);
    }

    public function collectDue(Request $request, Customer $customer): JsonResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'method' => ['required', Rule::in(SaleService::MONEY_METHODS)],
        ]);

        $shift = $this->requireShift($request);
        SaleService::collectDue($customer, (float) $validated['amount'], $validated['method'], $request->user(), $shift);
        Activity::log('customer.due', "Collected {$validated['amount']} from {$customer->name} ({$validated['method']})");

        return response()->json(['customer' => $this->customerData($customer->fresh('group'))]);
    }

    /* ---------- Held carts ---------- */

    public function hold(Request $request): JsonResponse
    {
        $shift = $this->requireShift($request);
        $validated = $request->validate([
            'label' => ['nullable', 'string', 'max:60'],
            'customer_id' => ['nullable', StoreRule::exists('customers')],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.variant_id' => ['nullable', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.discount' => ['nullable', 'numeric', 'min:0'],
            'cart_discount' => ['nullable', 'numeric', 'min:0'],
        ]);

        HeldCart::create([
            'branch_id' => $shift->branch_id,
            'user_id' => $request->user()->id,
            'customer_id' => $validated['customer_id'] ?? null,
            'label' => $validated['label'] ?? null,
            'payload' => ['items' => $validated['items'], 'cart_discount' => $validated['cart_discount'] ?? 0],
        ]);

        return response()->json(['held' => $this->heldCarts($shift)]);
    }

    /** Take a held cart back: returns it and removes it from the list. */
    public function resume(Request $request, HeldCart $heldCart): JsonResponse
    {
        $shift = $this->requireShift($request);
        abort_unless($heldCart->branch_id === $shift->branch_id, 404);

        $customer = $heldCart->customer?->load('group');
        $payload = $heldCart->payload;
        $heldCart->delete();

        return response()->json([
            'cart' => $payload + ['customer' => $customer ? $this->customerData($customer) : null],
            'held' => $this->heldCarts($shift),
        ]);
    }

    public function discardHeld(Request $request, HeldCart $heldCart): JsonResponse
    {
        $shift = $this->requireShift($request);
        abort_unless($heldCart->branch_id === $shift->branch_id, 404);
        $heldCart->delete();

        return response()->json(['held' => $this->heldCarts($shift)]);
    }

    /* ---------- Returns and exchanges ---------- */

    /** Find a sale by its number, for a reprint or a return. */
    public function findSale(Request $request): JsonResponse
    {
        $number = trim((string) $request->query('number', ''));
        $sale = BranchAccess::apply(Sale::query())->with(['items.product:id,name', 'items.variant:id,name', 'customer.group'])
            ->whereIn('sale_number', [$number, 'INV-'.$number])
            ->first();

        if (! $sale) {
            throw ValidationException::withMessages(['number' => __('No sale :number found.', ['number' => $number])]);
        }

        $basis = SaleService::refundBasis($sale);

        return response()->json(['sale' => $this->saleData($sale) + [
            'status' => $sale->status,
            'customer' => $sale->customer ? $this->customerData($sale->customer) : null,
            // Lets the till work out, as the server will, how much of a return
            // comes back as points, off the customer's account, or as money.
            'refund_basis' => [
                'outstanding' => SaleService::taka($basis['outstanding']),
                'points_value_left' => SaleService::taka($basis['points_value_left']),
                'due_left' => SaleService::taka($basis['due_left']),
            ],
            'items' => $sale->items->map(fn (SaleItem $item) => [
                'id' => $item->id,
                'name' => $item->product?->name.($item->variant ? " — {$item->variant->name}" : ''),
                'quantity' => $item->quantity,
                'returnable' => $item->refundableQuantity(),
                'amount' => $item->gross(),
                'remaining' => round($item->gross() - (float) $item->refunded_amount, 2),
            ]),
        ]]);
    }

    public function returnItems(Request $request, Sale $sale): JsonResponse
    {
        BranchAccess::authorize($sale->branch_id);
        $validated = $this->validateReturn($request) + $request->validate([
            'method' => ['required', Rule::in(SaleService::MONEY_METHODS)],
        ]);

        $refund = SaleService::refund($sale, $validated['lines'], $validated['method'], $validated['reason'], $request->user(), ShiftService::current($request->user()), $validated['restock'] ?? true);
        Activity::log('sale.refund', "Refunded {$refund->amount} on {$sale->sale_number}: {$validated['reason']}");

        return response()->json(['refund' => ['amount' => (float) $refund->amount, 'payments' => $refund->payments]]);
    }

    public function exchange(Request $request, Sale $sale): JsonResponse
    {
        BranchAccess::authorize($sale->branch_id);
        $shift = $this->requireShift($request);
        $returned = $this->validateReturn($request);
        $cart = $this->validateCart($request) + $request->validate([
            'client_ref' => ['required', 'string', 'max:40'],
            'payments' => ['present', 'array', 'max:6'],
            'payments.*.method' => ['required', Rule::in(SaleService::TENDER_METHODS)],
            'payments.*.amount' => ['required', 'numeric', 'min:0.01'],
        ]);

        [$refund, $newSale] = SaleService::exchange($sale, $returned['lines'], $cart, $returned['reason'], $request->user(), $shift);
        Activity::log('sale.exchange', "Exchanged items from {$sale->sale_number} for {$newSale->sale_number}");

        return response()->json([
            'sale' => $this->saleData($newSale),
            'refund' => ['amount' => (float) $refund->amount, 'payments' => $refund->payments],
        ]);
    }

    /* ---------- Helpers ---------- */

    private function requireShift(Request $request): Shift
    {
        $shift = ShiftService::current($request->user());
        if (! $shift) {
            throw ValidationException::withMessages(['shift' => __('Open a shift first.')]);
        }

        return $shift;
    }

    private function validateCart(Request $request): array
    {
        return $request->validate([
            'customer_id' => ['nullable', StoreRule::exists('customers')],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_id' => ['required', StoreRule::exists('products')],
            'items.*.variant_id' => ['nullable', StoreRule::exists('product_variants')],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'items.*.discount' => ['nullable', 'numeric', 'min:0'],
            'cart_discount' => ['nullable', 'numeric', 'min:0'],
        ], [
            'items.required' => 'The cart is empty.',
        ]);
    }

    private function validateReturn(Request $request): array
    {
        return $request->validate([
            'reason' => ['required', 'string', 'max:255'],
            'restock' => ['nullable', 'boolean'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.sale_item_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'integer', 'min:1'],
        ], [
            'lines.required' => 'Pick at least one item to return.',
        ]);
    }

    /**
     * The till's products for its shift's branch: everything, or only what
     * changed since the device's copy (TillCatalog).
     */
    public function catalog(Request $request, TillCatalog $catalog): JsonResponse
    {
        $shift = ShiftService::current($request->user());
        abort_unless($shift, 409, 'Open a shift first.');

        $since = null;
        if ((int) $request->query('branch') === $shift->branch_id && $request->filled('since')) {
            try {
                $since = Carbon::parse((string) $request->query('since'));
            } catch (\Throwable) {
                $since = null;
            }
        }

        return response()->json($catalog->feed($shift->branch_id, $since))->header('Cache-Control', 'no-store');
    }

    private function shiftData(Shift $shift): array
    {
        return [
            'id' => $shift->id,
            'branch_id' => $shift->branch_id,
            'branch' => $shift->branch?->name,
            'opened_at' => Local::at($shift->opened_at)->format('d M, g:i A'),
            'summary' => ShiftService::summary($shift),
        ];
    }

    private function heldCarts(Shift $shift): array
    {
        return HeldCart::with(['customer:id,name', 'user:id,name'])
            ->where('branch_id', $shift->branch_id)
            ->latest()
            ->get()
            ->map(fn (HeldCart $h) => [
                'id' => $h->id,
                'label' => $h->label,
                'customer' => $h->customer?->name,
                'user' => $h->user?->name,
                'items' => count($h->payload['items'] ?? []),
                'created_at' => Local::time($h->created_at),
            ])
            ->all();
    }

    private function recentSales(Shift $shift): array
    {
        return Sale::where('shift_id', $shift->id)->latest('id')->limit(8)->get()
            ->map(fn (Sale $s) => $this->saleData($s) + ['status' => $s->status])
            ->all();
    }

    private function saleData(Sale $sale): array
    {
        return [
            'id' => $sale->id,
            'sale_number' => $sale->sale_number,
            'total' => (float) $sale->total,
            'change_due' => (float) $sale->change_due,
            'points_earned' => $sale->points_earned,
            'sold_at' => Local::time($sale->sold_at),
            'receipt_url' => route('admin.sales.receipt', $sale),
        ];
    }

    private function customerData(Customer $customer): array
    {
        return [
            'id' => $customer->id,
            'name' => $customer->name,
            'phone' => $customer->phone,
            'points' => $customer->loyalty_points,
            'due' => (float) $customer->due_balance,
            'group' => $customer->group?->name,
            'group_discount' => (float) ($customer->group?->discount_percent ?? 0),
        ];
    }
}
