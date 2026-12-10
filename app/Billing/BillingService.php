<?php

namespace App\Billing;

use App\Models\BillingPayment;
use App\Models\ManualPaymentSubmission;
use App\Models\Scopes\StoreScope;
use App\Models\Subscription;
use App\Support\CurrentStore;
use App\Support\Local;
use App\Support\Plans;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Plan changes, online checkout and applying payments to the subscription.
 *
 * Rules:
 * - During the trial any self-serve plan can be picked at no charge.
 * - On a paid, running subscription an upgrade is paid now for the days left
 *   (prorated) and applies at once; a downgrade or cycle change waits for the
 *   next renewal.
 * - In grace or read-only, a change sets what the next renewal pays for.
 * - Renewing early extends from the current renewal date, so no paid days are
 *   lost. Renewing in grace counts from the old renewal date (grace days were
 *   used); renewing once read-only counts from today.
 * - A checkout only counts once bKash confirms it server-to-server, for the
 *   exact amount, and each bKash payment applies at most once.
 */
class BillingService
{
    public const TERMINAL_FAILURES = ['Failed', 'Cancelled', 'Expired'];

    public static function onlineCheckoutEnabled(): bool
    {
        return match (config('services.bkash.driver')) {
            'tokenized' => filled(config('services.bkash.app_key')) && filled(config('services.bkash.app_secret')),
            'fake' => ! app()->isProduction(),
            default => false,
        };
    }

    public function gateway(): BkashGateway
    {
        return app(BkashGateway::class);
    }

    /* ---------------------------------------------------------------- quotes */

    /** @return array{plan: string, cycle: string, amount: ?int, period_start: string, period_end: string} */
    public function renewalQuote(Subscription $subscription, ?CarbonInterface $today = null): array
    {
        $today = Carbon::instance($today ?? Local::businessToday())->startOfDay();
        $cycle = $subscription->renewalCycle();
        $start = $this->renewalStart($subscription, $today);

        return [
            'plan' => $subscription->renewalPlan(),
            'cycle' => $cycle,
            'amount' => $subscription->renewalPrice(),
            'period_start' => $start->toDateString(),
            'period_end' => $this->addCycle($start, $cycle)->toDateString(),
        ];
    }

    /**
     * What an upgrade costs now: the price difference for the days left in
     * the paid period, rounded up to whole taka.
     *
     * @return array{plan: string, amount: int, days_left: int}|null null when this is not an upgrade that is paid now
     */
    public function upgradeQuote(Subscription $subscription, string $plan, ?CarbonInterface $today = null): ?array
    {
        $today = Carbon::instance($today ?? Local::businessToday())->startOfDay();

        if ($subscription->status !== 'active' || ! $this->isUpgrade($subscription, $plan)) {
            return null;
        }

        $newPrice = Plans::price($plan, $subscription->billing_cycle);
        $daysLeft = (int) $today->diffInDays($subscription->current_period_end, false);

        if ($newPrice === null || $daysLeft <= 0) {
            return null;
        }

        $cycleDays = (int) $today->diffInDays($this->addCycle($today, $subscription->billing_cycle));
        $difference = $newPrice - (float) $subscription->amount;
        $amount = (int) max(1, ceil($difference * $daysLeft / $cycleDays));

        return ['plan' => $plan, 'amount' => $amount, 'days_left' => $daysLeft];
    }

    public function isUpgrade(Subscription $subscription, string $plan): bool
    {
        return Plans::rank($plan) > Plans::rank($subscription->plan);
    }

    /* ----------------------------------------------------------- plan change */

    /**
     * @return string 'applied' | 'scheduled' | 'unscheduled' | 'unchanged' | 'needs_payment'
     */
    public function changePlan(Subscription $subscription, string $plan, string $cycle): string
    {
        if (! Plans::isSelfServe($plan)) {
            throw ValidationException::withMessages(['billing' => __(':plan is priced per store. Contact sales to switch.', ['plan' => $plan])]);
        }

        $subscription->advance();

        if ($subscription->status === 'trial') {
            if ($plan === $subscription->plan && $cycle === $subscription->billing_cycle) {
                return 'unchanged';
            }

            $subscription->update([
                'plan' => $plan,
                'billing_cycle' => $cycle,
                'amount' => Plans::price($plan, $cycle),
                'pending_plan' => null,
                'pending_billing_cycle' => null,
            ]);

            return 'applied';
        }

        if ($subscription->status === 'active' && $this->isUpgrade($subscription, $plan)) {
            // The new cycle, if different, starts at renewal; the plan is paid now.
            $subscription->update([
                'pending_billing_cycle' => $cycle !== $subscription->billing_cycle ? $cycle : null,
            ]);

            return 'needs_payment';
        }

        if ($plan === $subscription->plan && $cycle === $subscription->billing_cycle) {
            if (! $subscription->pending_plan && ! $subscription->pending_billing_cycle) {
                return 'unchanged';
            }

            $subscription->update(['pending_plan' => null, 'pending_billing_cycle' => null]);

            return 'unscheduled';
        }

        $subscription->update([
            'pending_plan' => $plan !== $subscription->plan ? $plan : null,
            'pending_billing_cycle' => $cycle !== $subscription->billing_cycle ? $cycle : null,
        ]);

        return 'scheduled';
    }

    /* -------------------------------------------------------------- checkout */

    /**
     * Records a pending payment, starts it at bKash and returns the URL to send
     * the owner to.
     */
    public function startCheckout(Subscription $subscription, string $purpose, ?string $plan = null): string
    {
        if (! self::onlineCheckoutEnabled()) {
            throw ValidationException::withMessages([
                'billing' => __('Online bKash checkout is not set up yet. Send the payment manually and submit the transaction ID below.'),
            ]);
        }

        $subscription->advance();

        if ($purpose === 'upgrade') {
            $quote = $this->upgradeQuote($subscription, (string) $plan)
                ?? throw ValidationException::withMessages(['billing' => __('That upgrade is not available. Reload the page and try again.')]);
            $attributes = ['plan' => $quote['plan'], 'billing_cycle' => $subscription->billing_cycle, 'amount' => $quote['amount']];
        } else {
            $quote = $this->renewalQuote($subscription);
            if (! $quote['amount']) {
                throw ValidationException::withMessages(['billing' => __('Your plan has no online price. Contact us to renew.')]);
            }
            $attributes = ['plan' => $quote['plan'], 'billing_cycle' => $quote['cycle'], 'amount' => $quote['amount']];
        }

        $payment = BillingPayment::create([
            ...$attributes,
            'purpose' => $purpose,
            'method' => 'bkash',
            'status' => 'pending',
        ]);

        try {
            $started = $this->gateway()->create(
                (int) $payment->amount,
                'DKP'.str_pad((string) $payment->id, 8, '0', STR_PAD_LEFT),
                route('billing.bkash.callback'),
                'store-'.$payment->store_id,
            );
        } catch (BkashException $e) {
            $payment->update(['status' => 'failed', 'failure_reason' => 'Could not start: '.$e->getMessage()]);
            Log::warning('bKash checkout could not start', ['payment' => $payment->id, 'error' => $e->getMessage()]);

            throw ValidationException::withMessages(['billing' => __('bKash is not answering right now. Try again in a few minutes.')]);
        }

        $payment->update(['gateway_payment_id' => $started['payment_id']]);

        return $started['redirect_url'];
    }

    /**
     * bKash sent the owner back. The status in the URL is only a hint: success
     * is confirmed with execute, and with a status query if execute fails.
     */
    public function completeCheckout(string $paymentId, string $callbackStatus): ?BillingPayment
    {
        $payment = BillingPayment::withoutGlobalScope(StoreScope::class)->where('gateway_payment_id', $paymentId)->first();

        if (! $payment) {
            return null;
        }

        return CurrentStore::run($payment->store_id, function () use ($payment, $paymentId, $callbackStatus) {
            if ($payment->status !== 'pending') {
                return $payment;
            }

            if ($callbackStatus !== 'success') {
                return $this->settle($payment, [
                    'status' => $callbackStatus === 'cancel' ? 'Cancelled' : 'Failed',
                    'trx_id' => null,
                    'amount' => null,
                    'payment_id' => $paymentId,
                    'message' => null,
                ]);
            }

            $result = $this->tryGateway(fn () => $this->gateway()->execute($paymentId));

            if (($result['status'] ?? null) !== 'Completed') {
                $result = $this->tryGateway(fn () => $this->gateway()->query($paymentId)) ?? $result;
            }

            return $this->settle($payment, $result);
        });
    }

    /**
     * For checkouts the owner never came back from: ask bKash what happened.
     * Unfinished ones are closed after an hour.
     */
    public function reconcile(BillingPayment $payment): BillingPayment
    {
        if ($payment->status !== 'pending' || ! $payment->gateway_payment_id) {
            if ($payment->status === 'pending' && $payment->created_at->lt(now()->subHour())) {
                $payment->update(['status' => 'failed', 'failure_reason' => 'Checkout was never started.']);
            }

            return $payment;
        }

        $result = $this->tryGateway(fn () => $this->gateway()->query($payment->gateway_payment_id));
        $payment = $this->settle($payment, $result);

        if ($payment->status === 'pending' && $payment->created_at->lt(now()->subHour())) {
            $payment->update(['status' => 'failed', 'failure_reason' => 'Checkout was not finished.']);
        }

        return $payment;
    }

    private function tryGateway(callable $call): ?array
    {
        try {
            return $call();
        } catch (BkashException $e) {
            Log::warning('bKash call failed', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Applies a bKash result to a pending payment, once. The row lock makes a
     * replayed or concurrent callback a no-op.
     */
    private function settle(BillingPayment $payment, ?array $result): BillingPayment
    {
        return DB::transaction(function () use ($payment, $result) {
            $payment = BillingPayment::query()->lockForUpdate()->findOrFail($payment->id);

            if ($payment->status !== 'pending' || ! $result) {
                return $payment;
            }

            $status = $result['status'] ?? null;

            if (in_array($status, self::TERMINAL_FAILURES, true)) {
                $payment->update(['status' => 'failed', 'failure_reason' => $status === 'Cancelled' ? 'Cancelled at bKash.' : 'bKash: '.($result['message'] ?? $status)]);

                return $payment;
            }

            if ($status !== 'Completed') {
                return $payment;
            }

            $trxId = (string) ($result['trx_id'] ?? '');
            $paidCents = (int) round(((float) ($result['amount'] ?? 0)) * 100);
            $dueCents = (int) round((float) $payment->amount * 100);

            if ($trxId === '' || $paidCents !== $dueCents) {
                Log::critical('bKash payment does not match the checkout', ['payment' => $payment->id, 'result' => $result]);
                $payment->update(['status' => 'failed', 'failure_reason' => 'Paid amount did not match. Contact support.', 'transaction_id' => $trxId ?: null]);

                return $payment;
            }

            if (BillingPayment::withoutGlobalScope(StoreScope::class)->where('transaction_id', $trxId)->whereKeyNot($payment->id)->exists()) {
                Log::critical('bKash transaction reused', ['payment' => $payment->id, 'trx' => $trxId]);
                $payment->update(['status' => 'failed', 'failure_reason' => 'This bKash transaction was already used.']);

                return $payment;
            }

            $this->apply($payment, Subscription::query()->lockForUpdate()->firstOrFail(), $trxId);

            return $payment;
        });
    }

    /* ---------------------------------------------------------------- apply */

    /**
     * Marks the payment paid and moves the subscription on. Runs inside a
     * transaction with the payment and subscription rows locked.
     */
    public function apply(BillingPayment $payment, Subscription $subscription, string $transactionId, ?CarbonInterface $today = null): void
    {
        $today = Carbon::instance($today ?? Local::businessToday())->startOfDay();
        $subscription->advance($today);

        if ($payment->purpose === 'upgrade') {
            $start = $today;
            $end = $subscription->current_period_end->copy()->max($today);

            $subscription->update([
                'plan' => $payment->plan,
                'amount' => Plans::price($payment->plan, $subscription->billing_cycle) ?? $subscription->amount,
                // A scheduled downgrade is overtaken by the upgrade.
                'pending_plan' => null,
            ]);
        } else {
            $start = $this->renewalStart($subscription, $today);
            $end = $this->addCycle($start, $payment->billing_cycle ?: $subscription->billing_cycle);
            $listPrice = Plans::price($payment->plan, $payment->billing_cycle ?: $subscription->billing_cycle);

            $subscription->update([
                'plan' => $payment->plan,
                'billing_cycle' => $payment->billing_cycle ?: $subscription->billing_cycle,
                'amount' => $listPrice ?? $payment->amount,
                'status' => 'active',
                // While earlier paid days run, the period on show still starts then.
                'current_period_start' => $start->gt($today) ? $subscription->current_period_start : $start,
                'current_period_end' => $end,
                'grace_ends_at' => null,
                'pending_plan' => null,
                'pending_billing_cycle' => null,
                'reminded_for' => null,
                'notified_status' => null,
            ]);
        }

        $payment->update([
            'status' => 'paid',
            'paid_at' => now(),
            'transaction_id' => $transactionId,
            'period_start' => $start,
            'period_end' => $end,
            'invoice_number' => $payment->invoice_number ?: 'BILL-'.str_pad((string) $payment->id, 6, '0', STR_PAD_LEFT),
        ]);
    }

    /* ------------------------------------------------------- manual payments */

    /**
     * Platform team approves a manual bKash payment (until the platform admin
     * exists, through `php artisan billing:manual`). Renews the subscription.
     */
    public function approveManual(ManualPaymentSubmission $submission, bool $allowShort = false): BillingPayment
    {
        return CurrentStore::run($submission->store_id, fn () => DB::transaction(function () use ($submission, $allowShort) {
            $submission = ManualPaymentSubmission::query()->lockForUpdate()->findOrFail($submission->id);

            if ($submission->status !== 'pending') {
                throw new \RuntimeException("Submission #{$submission->id} is already {$submission->status}.");
            }

            $subscription = Subscription::query()->lockForUpdate()->firstOrFail();
            $plan = $submission->plan ?: $subscription->renewalPlan();
            $cycle = $submission->billing_cycle ?: $subscription->renewalCycle();
            $price = Plans::isSelfServe($plan) ? Plans::price($plan, $cycle) : $subscription->renewalPrice();

            if (! $allowShort && $price !== null && (float) $submission->amount < $price) {
                throw new \RuntimeException("৳{$submission->amount} is less than the ৳{$price} due for {$plan} ({$cycle}).");
            }

            if (BillingPayment::withoutGlobalScope(StoreScope::class)->where('transaction_id', $submission->transaction_id)->exists()) {
                throw new \RuntimeException("Transaction {$submission->transaction_id} was already used for a payment.");
            }

            $payment = BillingPayment::create([
                'plan' => $plan,
                'purpose' => 'renewal',
                'billing_cycle' => $cycle,
                'amount' => $submission->amount,
                'method' => 'bkash_manual',
                'status' => 'pending',
            ]);

            $this->apply($payment, $subscription, $submission->transaction_id);

            $submission->update([
                'status' => 'approved',
                'reviewed_at' => now(),
                'billing_payment_id' => $payment->id,
            ]);

            return $payment;
        }));
    }

    public function rejectManual(ManualPaymentSubmission $submission, string $reason): void
    {
        CurrentStore::run($submission->store_id, function () use ($submission, $reason) {
            $submission = ManualPaymentSubmission::query()->findOrFail($submission->id);

            if ($submission->status !== 'pending') {
                throw new \RuntimeException("Submission #{$submission->id} is already {$submission->status}.");
            }

            $submission->update(['status' => 'rejected', 'reviewed_at' => now(), 'review_note' => $reason]);
        });
    }

    /* --------------------------------------------------------------- helpers */

    /**
     * The platform team sets a subscription by hand: comp or extend a store,
     * agree a custom (Enterprise) price, or make it read-only. Clears any
     * scheduled change and resets reminders. Returns [before, after] for the
     * audit log.
     *
     * $data: plan, billing_cycle, status (trial|active|suspended),
     * current_period_end (for trial/active), amount (plans priced by sales).
     *
     * @return array{0: array, 1: array}
     */
    public function override(Subscription $subscription, array $data, ?CarbonInterface $today = null): array
    {
        $today = Carbon::instance($today ?? Local::businessToday())->startOfDay();
        $fields = ['plan', 'billing_cycle', 'amount', 'status', 'current_period_start', 'current_period_end', 'trial_ends_at', 'grace_ends_at', 'pending_plan', 'pending_billing_cycle'];
        $snapshot = fn () => collect($subscription->only($fields))
            ->map(fn ($value) => $value instanceof CarbonInterface ? $value->toDateString() : $value)
            ->all();

        return DB::transaction(function () use ($subscription, $data, $today, $snapshot) {
            $before = $snapshot();
            $plan = $data['plan'];
            $cycle = $data['billing_cycle'];
            $status = $data['status'];
            $changedTerms = $plan !== $subscription->plan || $cycle !== $subscription->billing_cycle || $status !== $subscription->status;

            $subscription->fill([
                'plan' => $plan,
                'billing_cycle' => $cycle,
                'amount' => Plans::isSelfServe($plan) ? (Plans::price($plan, $cycle) ?? 0) : $data['amount'],
                'status' => $status,
                'pending_plan' => null,
                'pending_billing_cycle' => null,
                'reminded_for' => null,
                'notified_status' => null,
            ]);

            if ($status === 'suspended') {
                $subscription->current_period_end = $subscription->current_period_end?->min($today) ?? $today;
                $subscription->grace_ends_at = $today;
            } else {
                $end = Carbon::parse($data['current_period_end'])->startOfDay();
                $subscription->current_period_end = $end;
                $subscription->grace_ends_at = null;
                $subscription->trial_ends_at = $status === 'trial' ? $end : $subscription->trial_ends_at;

                if ($changedTerms || ! $subscription->current_period_start) {
                    $subscription->current_period_start = $today;
                }
            }

            $subscription->save();

            return [$before, $snapshot()];
        });
    }

    private function renewalStart(Subscription $subscription, Carbon $today): Carbon
    {
        $subscription->advance($today);

        return $subscription->isReadOnly() ? $today->copy() : $subscription->current_period_end->copy();
    }

    private function addCycle(CarbonInterface $from, string $cycle): Carbon
    {
        $from = Carbon::instance($from)->copy();

        return $cycle === 'yearly' ? $from->addYearNoOverflow() : $from->addMonthNoOverflow();
    }
}
