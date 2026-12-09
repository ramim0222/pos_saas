<?php

namespace App\Http\Controllers\Platform;

use App\Billing\BillingService;
use App\Http\Controllers\Controller;
use App\Models\BillingPayment;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\ManualPaymentSubmission;
use App\Models\PlatformAuditLog;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Scopes\StoreScope;
use App\Models\Store;
use App\Models\Subscription;
use App\Models\User;
use App\Platform\Impersonation;
use App\Platform\StoreDeletion;
use App\Platform\StorePruning;
use App\Platform\Subscriptions;
use App\Support\CurrentStore;
use App\Support\Plans;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Every store on Dokan: list, detail, setting the subscription by hand, and
 * signing in as the owner for support.
 */
class StoreController extends Controller
{
    public const STATUSES = ['trial', 'active', 'grace', 'suspended'];

    public function index(Request $request): Response
    {
        Subscriptions::catchUp();

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(self::STATUSES)],
            'plan' => ['nullable', 'string', 'max:50'],
        ]);
        $search = trim($filters['search'] ?? '');

        $stores = Store::query()
            ->leftJoin('subscriptions', 'subscriptions.store_id', '=', 'stores.id')
            ->select('stores.*', 'subscriptions.plan as sub_plan', 'subscriptions.status as sub_status', 'subscriptions.current_period_end as sub_end', 'subscriptions.grace_ends_at as sub_grace', 'subscriptions.amount as sub_amount', 'subscriptions.billing_cycle as sub_cycle')
            ->with('owner:id,name,email,last_login_at')
            ->withCount(['branches' => fn ($q) => $q->withoutGlobalScope(StoreScope::class), 'users'])
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('stores.name', 'like', "%{$search}%")
                ->orWhere('stores.phone', 'like', "%{$search}%")
                ->orWhereIn('stores.owner_id', User::where('email', 'like', "%{$search}%")->orWhere('name', 'like', "%{$search}%")->select('id'))
                ->when(ctype_digit($search), fn ($q) => $q->orWhere('stores.id', (int) $search))))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('subscriptions.status', $status))
            ->when($filters['plan'] ?? null, fn ($q, $plan) => $q->where('subscriptions.plan', $plan))
            ->orderByDesc('stores.id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (Store $store) => [
                'id' => $store->id,
                'name' => $store->name,
                'phone' => $store->phone,
                'owner' => $store->owner?->only(['name', 'email']),
                'last_login' => $store->owner?->last_login_at?->diffForHumans(),
                'plan' => $store->sub_plan,
                'status' => $store->sub_status,
                'status_label' => Subscriptions::statusLabel($store->sub_status),
                'renews' => $store->sub_end ? Carbon::parse($store->sub_end)->format('d M Y') : null,
                'monthly' => $store->sub_amount !== null ? round($store->sub_cycle === 'yearly' ? $store->sub_amount / 12 : (float) $store->sub_amount) : null,
                'branches' => $store->branches_count,
                'users' => $store->users_count,
                'created' => $store->created_at?->format('d M Y'),
            ]);

        return Inertia::render('Platform/Stores/Index', [
            'stores' => $stores,
            'filters' => ['search' => $search, 'status' => $filters['status'] ?? '', 'plan' => $filters['plan'] ?? ''],
            'plans' => Plans::names(),
        ]);
    }

    public function show(Store $store, StorePruning $pruning, StoreDeletion $deletion): Response
    {
        Subscriptions::catchUp();

        $subscription = Subscription::acrossStores()->where('store_id', $store->id)->first();
        $scoped = fn (string $model) => $model::acrossStores()->where('store_id', $store->id);
        $owner = $store->owner;

        return Inertia::render('Platform/Stores/Show', [
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'phone' => $store->phone,
                'created' => $store->created_at?->format('d M Y'),
                'owner' => $owner ? [
                    'name' => $owner->name,
                    'email' => $owner->email,
                    'phone' => $owner->phone,
                    'verified' => $owner->email_verified_at !== null,
                    'last_login' => $owner->last_login_at?->format('d M Y H:i'),
                    'can_impersonate' => $owner->store_id === $store->id && $owner->staff_status === 'active',
                ] : null,
            ],
            'subscription' => $subscription ? [
                'plan' => $subscription->plan,
                'billing_cycle' => $subscription->billing_cycle,
                'amount' => (float) $subscription->amount,
                'status' => $subscription->status,
                'status_label' => Subscriptions::statusLabel($subscription->status),
                'period_start' => $subscription->current_period_start?->format('d M Y'),
                'period_end' => $subscription->current_period_end?->format('d M Y'),
                'period_end_iso' => $subscription->current_period_end?->toDateString(),
                'grace_ends' => $subscription->grace_ends_at?->format('d M Y'),
                'days_left' => $subscription->daysLeft(),
                'pending_plan' => $subscription->pending_plan,
                'pending_billing_cycle' => $subscription->pending_billing_cycle,
                'renewal_price' => $subscription->renewalPrice(),
            ] : null,
            'counts' => [
                'branches' => $scoped(Branch::class)->count(),
                'users' => $store->users()->count(),
                'products' => $scoped(Product::class)->count(),
                'customers' => $scoped(Customer::class)->count(),
                'sales30' => $scoped(Sale::class)->where('status', '!=', 'voided')->where('sold_at', '>=', now()->subDays(30))->count(),
                'revenue30' => round((float) $scoped(Sale::class)->where('status', '!=', 'voided')->where('sold_at', '>=', now()->subDays(30))->sum(DB::raw('total - refunded_total'))),
            ],
            'users' => $store->users()->orderByRaw("role = 'owner' desc")->orderBy('name')->get()
                ->map(fn (User $u) => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'email' => $u->email,
                    'role' => $u->role,
                    'status' => $u->staff_status,
                    'last_login' => $u->last_login_at?->diffForHumans(),
                ]),
            'payments' => $scoped(BillingPayment::class)->latest('id')->limit(20)->get()
                ->map(fn (BillingPayment $p) => [
                    'id' => $p->id,
                    'invoice' => $p->invoice_number,
                    'date' => ($p->paid_at ?? $p->created_at)->format('d M Y'),
                    'plan' => $p->plan,
                    'cycle' => $p->billing_cycle,
                    'purpose' => $p->purpose,
                    'method' => $p->methodLabel(),
                    'amount' => (float) $p->amount,
                    'status' => $p->status,
                    'transaction_id' => $p->transaction_id,
                    'failure_reason' => $p->failure_reason,
                ]),
            'manualSubmissions' => $scoped(ManualPaymentSubmission::class)->latest('id')->limit(10)->get()
                ->map(fn (ManualPaymentSubmission $m) => PaymentController::submissionRow($m)),
            'audit' => PlatformAuditLog::with('admin:id,name')->where('store_id', $store->id)->latest('id')->limit(20)->get()
                ->map(fn (PlatformAuditLog $log) => ActivityController::row($log)),
            'planOptions' => Plans::all()->map(fn ($plan) => [
                'name' => $plan->name,
                'self_serve' => (bool) $plan->self_serve,
                'monthly' => $plan->monthly_price,
                'yearly' => $plan->yearly_price,
            ])->values(),
            'canManage' => Auth::guard('platform')->user()->isAdmin(),
            'supportMinutes' => Impersonation::MINUTES,
            'deletion' => self::deletionProps($store, $subscription, $pruning),
            // Loaded only when the delete dialog opens.
            'contents' => Inertia::optional(fn () => $deletion->counts($store)),
        ]);
    }

    private static function deletionProps(Store $store, ?Subscription $subscription, StorePruning $pruning): array
    {
        $status = $pruning->status($store, $subscription);

        return [
            'prune_enabled' => (bool) config('retention.prune_enabled'),
            'delete_after_days' => (int) config('retention.delete_after_days'),
            'read_only_since' => $status ? $status['since']->format('d M Y') : null,
            'read_only_days' => $status['days'] ?? null,
            'warned' => $status && $status['warned_days'] ? $status['warned_days'].'-day warning sent '.$status['warned_at']->format('d M Y') : null,
            'deletes_on' => $status && $status['deletes_on'] ? $status['deletes_on']->format('d M Y') : null,
        ];
    }

    /**
     * Deletes the store and everything in it. Admins only, with a reason and
     * the store's name typed out; the platform audit log keeps the record.
     */
    public function destroy(Request $request, Store $store, StoreDeletion $deletion): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'confirm_name' => ['required', 'string', function (string $attribute, mixed $value, \Closure $fail) use ($store) {
                if (trim((string) $value) !== trim($store->name)) {
                    $fail('Type the store name exactly as shown to confirm.');
                }
            }],
        ]);

        $admin = Auth::guard('platform')->user();
        $result = $deletion->delete($store, $data['reason'], $admin->name, $admin);

        return redirect()->route('platform.stores.index')->with('status', "Deleted {$store->name}: ".number_format(array_sum($result['deleted'])).' records and '.$result['files'].' files.');
    }

    public function updateSubscription(Request $request, Store $store, BillingService $billing): RedirectResponse
    {
        $data = $request->validate([
            'plan' => ['required', Rule::in(Plans::names())],
            'billing_cycle' => ['required', Rule::in(['monthly', 'yearly'])],
            'status' => ['required', Rule::in(['trial', 'active', 'suspended'])],
            'current_period_end' => ['exclude_if:status,suspended', 'required', 'date', 'after:today', 'before:'.today()->addYears(5)->toDateString()],
            'amount' => [Rule::requiredIf(fn () => ! Plans::isSelfServe($request->input('plan'))), 'nullable', 'numeric', 'min:1', 'max:10000000'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'amount.required' => 'Enter the agreed price for this plan.',
            'current_period_end.after' => 'The renewal date must be after today.',
        ]);

        $subscription = Subscription::acrossStores()->where('store_id', $store->id)->first()
            ?? CurrentStore::run($store, fn () => Subscription::current());

        [$before, $after] = $billing->override($subscription, $data);

        $summary = "{$after['plan']} ({$after['billing_cycle']}), ".Subscriptions::statusLabel($after['status'])
            .($after['status'] === 'suspended' ? '' : " until {$after['current_period_end']}")
            .', ৳'.number_format((float) $after['amount']);

        PlatformAuditLog::record('subscription.updated', "Set subscription to {$summary}. Reason: {$data['reason']}", $store, [
            'before' => $before,
            'after' => $after,
            'reason' => $data['reason'],
        ]);

        return back()->with('status', 'Subscription updated');
    }

    public function impersonate(Request $request, Store $store): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']]);

        try {
            Impersonation::start($request, Auth::guard('platform')->user(), $store, $data['reason']);
        } catch (RuntimeException $e) {
            return back()->withErrors(['status' => $e->getMessage()]);
        }

        return redirect()->route('admin.dashboard');
    }
}
