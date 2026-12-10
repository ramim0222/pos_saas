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
use App\Support\Local;
use App\Support\Paging;
use App\Support\StoreRule;
use Carbon\CarbonImmutable;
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

        // Totals are counted in the database; the panel shows the latest 20 sales
        // and 50 loyalty entries, so a long-time customer doesn't load everything (B50).
        $completed = fn ($q) => $q->where('status', 'completed');
        $query = Customer::with([
            'group',
            'sales' => fn ($q) => $q->orderByDesc('sold_at')->orderByDesc('id')->limit(20),
            'ledgerEntries' => fn ($q) => $q->orderByDesc('created_at')->limit(50),
        ])
            ->withCount(['sales as completed_orders' => $completed])
            ->withSum(['sales as net_spend' => $completed], DB::raw('total - refunded_total'))
            ->withMax('sales as last_sold_at', 'sold_at');

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $page = $query->orderBy('name')->orderBy('id')->paginate(Paging::PER_PAGE)->withQueryString();
        $customers = $page->getCollection()->map(fn (Customer $customer) => $this->transform($customer));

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
            'pagination' => Paging::meta($page),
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
                throw ValidationException::withMessages(['points' => __(':name has only :points points.', ['name' => $locked->name, 'points' => $locked->loyalty_points])]);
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

        return back()->with('status', __('Payment recorded.'));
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
        return [
            'id' => $customer->id,
            'name' => $customer->name,
            'phone' => $customer->phone,
            'email' => $customer->email,
            'address' => $customer->address,
            'notes' => $customer->notes,
            'group' => $customer->group ? ['id' => $customer->group->id, 'name' => $customer->group->name, 'discount_percent' => (float) $customer->group->discount_percent] : null,
            'total_orders' => (int) $customer->completed_orders,
            // What they actually spent: refunds come off and voids never count (B34).
            'total_spend' => round((float) $customer->net_spend, 2),
            'loyalty_points' => $customer->loyalty_points,
            'due_balance' => (float) $customer->due_balance,
            'last_purchase_at' => Local::date($customer->last_sold_at ? CarbonImmutable::parse($customer->last_sold_at, 'UTC') : null),
            'purchase_history' => $customer->sales->values()->map(fn (Sale $sale) => [
                'id' => $sale->id,
                'sale_number' => $sale->sale_number,
                'sold_at' => Local::date($sale->sold_at),
                'total' => (float) $sale->total,
                'status' => $sale->status,
            ]),
            'ledger' => $customer->ledgerEntries->map(fn (LoyaltyLedgerEntry $entry) => [
                'id' => $entry->id,
                'type' => $entry->type,
                'points' => $entry->points,
                'reason' => $entry->reason,
                'created_at' => Local::dateTime($entry->created_at),
            ]),
        ];
    }
}
