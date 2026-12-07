<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\LoyaltyLedgerEntry;
use App\Models\Sale;
use App\Services\SaleService;
use App\Services\ShiftService;
use App\Support\Activity;
use App\Support\StoreRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CustomerController extends Controller
{
    public function index(Request $request): Response
    {
        $search = $request->string('search')->trim()->toString();

        $query = Customer::with(['group', 'sales', 'ledgerEntries' => fn ($q) => $q->orderByDesc('created_at')]);

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $customers = $query->orderBy('name')->get()->map(fn (Customer $customer) => $this->transform($customer));

        $groups = CustomerGroup::withCount('customers')->orderBy('discount_percent')->get()->map(fn (CustomerGroup $g) => [
            'id' => $g->id,
            'name' => $g->name,
            'discount_percent' => (float) $g->discount_percent,
            'description' => $g->description,
            'customers_count' => $g->customers_count,
        ]);

        return Inertia::render('Admin/Customers/Index', [
            'search' => $search,
            'customers' => $customers,
            'groups' => $groups,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validateCustomer($request);

        Customer::create($validated);

        return back()->with('status', 'customer-created');
    }

    public function update(Request $request, Customer $customer): RedirectResponse
    {
        $validated = $this->validateCustomer($request);

        $customer->update($validated);

        return back()->with('status', 'customer-updated');
    }

    public function adjustPoints(Request $request, Customer $customer): RedirectResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'in:earned,redeemed,adjusted'],
            'points' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $delta = $validated['type'] === 'redeemed' ? -$validated['points'] : $validated['points'];

        // Balance and ledger change together, and a balance never goes below
        // zero, so the ledger always adds up to the balance (B35).
        DB::transaction(function () use ($customer, $delta, $validated, $request) {
            $locked = Customer::whereKey($customer->id)->lockForUpdate()->firstOrFail();
            if ($locked->loyalty_points + $delta < 0) {
                throw ValidationException::withMessages(['points' => "{$locked->name} has only {$locked->loyalty_points} points."]);
            }

            LoyaltyLedgerEntry::create([
                'customer_id' => $locked->id,
                'type' => $validated['type'],
                'points' => $delta,
                'reason' => $validated['reason'],
                'created_by' => $request->user()?->id,
            ]);
            $locked->update(['loyalty_points' => $locked->loyalty_points + $delta]);
        });

        Activity::log('customer.points', "Changed {$customer->name}'s points by {$delta}: {$validated['reason']}");

        return back()->with('status', 'points-adjusted');
    }

    /** Record a customer paying off what they owe (baki). */
    public function collectDue(Request $request, Customer $customer): RedirectResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'method' => ['required', Rule::in(SaleService::MONEY_METHODS)],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        SaleService::collectDue($customer, (float) $validated['amount'], $validated['method'], $request->user(),
            ShiftService::current($request->user()), $validated['notes'] ?? null);
        Activity::log('customer.due', "Collected {$validated['amount']} from {$customer->name} ({$validated['method']})");

        return back()->with('status', 'Payment recorded.');
    }

    private function validateCustomer(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:150'],
            'address' => ['nullable', 'string', 'max:500'],
            'customer_group_id' => ['nullable', StoreRule::exists('customer_groups')],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
    }

    private function transform(Customer $customer): array
    {
        $lastSale = $customer->sales->sortByDesc('sold_at')->first();

        return [
            'id' => $customer->id,
            'name' => $customer->name,
            'phone' => $customer->phone,
            'email' => $customer->email,
            'address' => $customer->address,
            'notes' => $customer->notes,
            'group' => $customer->group ? ['id' => $customer->group->id, 'name' => $customer->group->name, 'discount_percent' => (float) $customer->group->discount_percent] : null,
            'total_orders' => $customer->sales->where('status', 'completed')->count(),
            // What they actually spent: refunds come off and voids never count (B34).
            'total_spend' => round($customer->sales->where('status', 'completed')->sum(fn (Sale $s) => $s->netTotal()), 2),
            'loyalty_points' => $customer->loyalty_points,
            'due_balance' => (float) $customer->due_balance,
            'last_purchase_at' => $lastSale?->sold_at?->format('d M Y'),
            'purchase_history' => $customer->sales->sortByDesc('sold_at')->values()->map(fn (Sale $sale) => [
                'id' => $sale->id,
                'sale_number' => $sale->sale_number,
                'sold_at' => $sale->sold_at->format('d M Y'),
                'total' => (float) $sale->total,
                'status' => $sale->status,
            ]),
            'ledger' => $customer->ledgerEntries->map(fn (LoyaltyLedgerEntry $entry) => [
                'id' => $entry->id,
                'type' => $entry->type,
                'points' => $entry->points,
                'reason' => $entry->reason,
                'created_at' => $entry->created_at->format('d M Y, g:i A'),
            ]),
        ];
    }
}
