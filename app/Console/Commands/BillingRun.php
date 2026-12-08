<?php

namespace App\Console\Commands;

use App\Billing\BillingService;
use App\Models\BillingPayment;
use App\Models\Scopes\StoreScope;
use App\Models\Store;
use App\Models\Subscription;
use App\Notifications\SubscriptionNotice;
use App\Support\CurrentStore;
use Illuminate\Console\Command;
use Throwable;

/**
 * The billing heartbeat (scheduled hourly):
 * - moves subscriptions on: trial/active → grace → read-only;
 * - emails the owner before renewal and when the status changes;
 * - asks bKash about checkouts the owner never came back from.
 */
class BillingRun extends Command
{
    protected $signature = 'billing:run';

    protected $description = 'Advance subscriptions, send billing reminders and settle unfinished bKash checkouts';

    public function handle(BillingService $billing): int
    {
        $counts = ['advanced' => 0, 'emails' => 0, 'settled' => 0];

        Subscription::withoutGlobalScope(StoreScope::class)->orderBy('id')->each(function (Subscription $row) use (&$counts) {
            try {
                CurrentStore::run($row->store_id, function () use ($row, &$counts) {
                    $subscription = Subscription::query()->findOrFail($row->id);
                    $owner = Store::find($subscription->store_id)?->owner;

                    if ($subscription->advance()) {
                        $counts['advanced']++;
                    }

                    $counts['emails'] += $this->notify($subscription, $owner);
                });
            } catch (Throwable $e) {
                report($e);
                $this->error("Store {$row->store_id}: {$e->getMessage()}");
            }
        });

        BillingPayment::withoutGlobalScope(StoreScope::class)
            ->where('status', 'pending')
            ->where('created_at', '<=', now()->subMinutes(15))
            ->orderBy('id')
            ->each(function (BillingPayment $row) use ($billing, &$counts) {
                try {
                    CurrentStore::run($row->store_id, function () use ($row, $billing, &$counts) {
                        $payment = $billing->reconcile(BillingPayment::query()->findOrFail($row->id));
                        if ($payment->status !== 'pending') {
                            $counts['settled']++;
                        }
                    });
                } catch (Throwable $e) {
                    report($e);
                    $this->error("Payment {$row->id}: {$e->getMessage()}");
                }
            });

        $this->info("Subscriptions moved on: {$counts['advanced']}. Emails sent: {$counts['emails']}. Checkouts settled: {$counts['settled']}.");

        return self::SUCCESS;
    }

    private function notify(Subscription $subscription, $owner): int
    {
        if (! $owner) {
            return 0;
        }

        $status = $subscription->status;

        // A status change (grace, read-only) is always worth an email, once.
        if (in_array($status, ['grace', 'suspended'], true)) {
            if ($subscription->notified_status === $status) {
                return 0;
            }

            $owner->notify(new SubscriptionNotice($status, $subscription));
            $subscription->update(['notified_status' => $status]);

            return 1;
        }

        // The reminder before renewal follows the owner's settings.
        $daysLeft = $subscription->daysLeft();
        $periodEnd = $subscription->current_period_end;

        if ($subscription->reminder_email
            && $daysLeft !== null
            && $daysLeft <= $subscription->reminder_days_before
            && ! $subscription->reminded_for?->isSameDay($periodEnd)) {
            $owner->notify(new SubscriptionNotice('due', $subscription));
            $subscription->update(['reminded_for' => $periodEnd]);

            return 1;
        }

        return 0;
    }
}
