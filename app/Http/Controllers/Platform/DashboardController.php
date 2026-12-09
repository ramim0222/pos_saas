<?php

namespace App\Http\Controllers\Platform;

use App\Support\Local;
use App\Http\Controllers\Controller;
use App\Models\BillingPayment;
use App\Models\ContactMessage;
use App\Models\ManualPaymentSubmission;
use App\Models\Sale;
use App\Models\Scopes\StoreScope;
use App\Models\Store;
use App\Models\Subscription;
use App\Platform\Subscriptions;
use App\Support\Plans;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Platform overview, from real data (B20): stores, subscription money,
 * what needs attention, and recent payments.
 */
class DashboardController extends Controller
{
    public function index(): Response
    {
        Subscriptions::catchUp();

        $today = Carbon::instance(Local::businessToday());
        $subscriptions = Subscription::acrossStores()->with('store:id,name')->get();
        $byStatus = $subscriptions->countBy('status');
        $paying = $subscriptions->whereIn('status', ['active', 'grace']);
        $mrr = $paying->sum(fn (Subscription $s) => $s->monthlyValue());

        $monthStart = $today->copy()->startOfMonth();
        $revenueThisMonth = $this->paidBetween($monthStart, now());
        $revenueLastMonth = $this->paidBetween($monthStart->copy()->subMonthNoOverflow(), now()->subMonthNoOverflow());

        $storesTotal = Store::count();
        $newStores = Store::where('created_at', '>=', $monthStart)->count();

        return Inertia::render('Platform/Dashboard', [
            'stats' => [
                ['id' => 'stores', 'label' => 'Stores', 'value' => $storesTotal, 'change' => $newStores, 'changeLabel' => 'new this month', 'format' => 'number'],
                ['id' => 'paying', 'label' => 'Paying stores', 'value' => $paying->count(), 'changeLabel' => null, 'format' => 'number'],
                ['id' => 'mrr', 'label' => 'Monthly recurring revenue', 'value' => round($mrr), 'changeLabel' => null, 'format' => 'currency'],
                [
                    'id' => 'revenue',
                    'label' => 'Collected this month',
                    'value' => $revenueThisMonth,
                    'change' => $this->percentChange($revenueThisMonth, $revenueLastMonth),
                    'changeLabel' => 'vs same days last month',
                    'format' => 'currency',
                ],
            ],
            'counts' => [
                'trial' => $byStatus->get('trial', 0),
                'active' => $byStatus->get('active', 0),
                'grace' => $byStatus->get('grace', 0),
                'suspended' => $byStatus->get('suspended', 0),
                'pendingPayments' => ManualPaymentSubmission::acrossStores()->where('status', 'pending')->count(),
                'unreadMessages' => ContactMessage::whereNull('read_at')->whereNull('archived_at')->count(),
            ],
            'revenueTrend' => [
                '7d' => $this->revenueSeries(7, $today),
                '30d' => $this->revenueSeries(30, $today),
            ],
            'pipeline' => [
                'dueThisWeek' => $subscriptions->whereIn('status', ['trial', 'active'])
                    ->filter(fn (Subscription $s) => $s->current_period_end->lt($today->copy()->addDays(7)))->count(),
                'inGracePeriod' => $byStatus->get('grace', 0),
                'overdue' => $byStatus->get('suspended', 0),
                'failedPayments' => BillingPayment::acrossStores()->where('status', 'failed')->where('created_at', '>=', now()->subDays(30))->count(),
            ],
            'plans' => $this->planDistribution($subscriptions, $mrr),
            'attention' => $subscriptions->whereIn('status', ['grace', 'suspended'])
                ->sortBy(fn (Subscription $s) => [$s->status === 'suspended' ? 0 : 1, $s->grace_ends_at?->timestamp ?? 0])
                ->take(8)
                ->map(fn (Subscription $s) => [
                    'id' => $s->store_id,
                    'name' => $s->store?->name ?? "Store #{$s->store_id}",
                    'plan' => $s->renewalPlan(),
                    'dueAmount' => $s->renewalPrice() ?? 0,
                    'status' => $s->status === 'suspended' ? 'overdue' : 'grace',
                    'daysLeft' => $s->daysLeft($today),
                    'href' => route('platform.stores.show', $s->store_id),
                ])->values(),
            'recentPayments' => BillingPayment::acrossStores()->with('store:id,name')
                ->whereIn('status', ['paid', 'failed'])
                ->latest('updated_at')->limit(8)->get()
                ->map(fn (BillingPayment $p) => [
                    'id' => $p->id,
                    'store' => $p->store?->name ?? "Store #{$p->store_id}",
                    'plan' => $p->plan,
                    'method' => $p->methodLabel(),
                    'time' => ($p->paid_at ?? $p->updated_at)->diffForHumans(),
                    'amount' => (float) $p->amount,
                    'status' => $p->status,
                ]),
            'topStores' => $this->topStoresBySales($subscriptions),
        ]);
    }

    private function paidBetween(Carbon $from, Carbon $to): float
    {
        return (float) BillingPayment::acrossStores()->where('status', 'paid')->whereBetween('paid_at', [$from, $to])->sum('amount');
    }

    private function percentChange(float $current, float $previous): float
    {
        if ($previous <= 0) {
            return $current > 0 ? 100 : 0;
        }

        return round(($current - $previous) / $previous * 100, 1);
    }

    private function revenueSeries(int $days, Carbon $today): array
    {
        $from = $today->copy()->subDays($days - 1);
        $byDay = BillingPayment::acrossStores()->where('status', 'paid')->where('paid_at', '>=', $from)
            ->get(['amount', 'paid_at'])
            ->groupBy(fn (BillingPayment $p) => $p->paid_at->toDateString())
            ->map(fn (Collection $rows) => $rows->sum(fn ($p) => (float) $p->amount));

        $series = [];
        for ($date = $from->copy(); $date->lte($today); $date->addDay()) {
            $series[] = ['date' => $date->format('M j'), 'revenue' => round($byDay->get($date->toDateString(), 0), 2)];
        }

        return $series;
    }

    /** Stores by plan (read-only ones left out), with each plan's share of MRR. */
    private function planDistribution(Collection $subscriptions, float $mrr): array
    {
        $live = $subscriptions->where('status', '!=', 'suspended');

        return collect(Plans::names())
            ->map(fn (string $plan) => [
                'plan' => $plan,
                'stores' => $live->where('plan', $plan)->count(),
                'revenueShare' => $mrr > 0
                    ? round($live->where('plan', $plan)->whereIn('status', ['active', 'grace'])->sum(fn (Subscription $s) => $s->monthlyValue()) / $mrr, 3)
                    : 0,
            ])->all();
    }

    /** Busiest stores by POS sales over the last 30 days, with the change on the 30 before. */
    private function topStoresBySales(Collection $subscriptions): array
    {
        $now = now();
        $sum = fn (Carbon $from, Carbon $to) => Sale::acrossStores()
            ->where('status', '!=', 'voided')
            ->whereBetween('sold_at', [$from, $to])
            ->groupBy('store_id')
            ->selectRaw('store_id, SUM(total - refunded_total) as revenue')
            ->pluck('revenue', 'store_id');

        $current = $sum($now->copy()->subDays(30), $now);
        $previous = $sum($now->copy()->subDays(60), $now->copy()->subDays(30));
        $plans = $subscriptions->pluck('plan', 'store_id');
        $stores = Store::whereIn('id', $current->sortDesc()->keys()->take(5))->withCount(['branches' => fn ($q) => $q->withoutGlobalScope(StoreScope::class)])->get()->keyBy('id');

        return $current->sortDesc()->take(5)->map(fn ($revenue, $storeId) => [
            'id' => $storeId,
            'name' => $stores[$storeId]->name ?? "Store #{$storeId}",
            'plan' => $plans[$storeId] ?? '—',
            'branches' => $stores[$storeId]->branches_count ?? 0,
            'monthlyValue' => round((float) $revenue),
            'trend' => (int) round($this->percentChange((float) $revenue, (float) ($previous[$storeId] ?? 0))),
            'href' => route('platform.stores.show', $storeId),
        ])->values()->all();
    }
}
