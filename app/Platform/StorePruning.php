<?php

namespace App\Platform;

use App\Models\Store;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\StoreDeletionNotice;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Deletes stores that have been read-only (unpaid) for config
 * retention.delete_after_days, after warning the owner by email at each of
 * retention.warn_at_days. The last warning always comes at least
 * retention.min_notice_days before the deletion, even for stores that were
 * already past the limit when pruning was switched on.
 *
 * A warning only counts if it was sent during the current suspension: a store
 * that pays and lapses again starts over.
 */
class StorePruning
{
    public function __construct(private readonly StoreDeletion $deletion) {}

    /**
     * Where a store stands, for the platform page and the prune run.
     *
     * @return array{since: Carbon, days: int, warned_days: int, warned_at: ?Carbon, deletes_on: ?Carbon}|null null when the store isn't read-only
     */
    public function status(Store $store, ?Subscription $subscription): ?array
    {
        if (! $subscription || $subscription->status !== 'suspended' || ! $subscription->suspended_at) {
            return null;
        }

        $since = $subscription->suspended_at;
        $warned = $store->deletion_warned_at && $store->deletion_warned_at->gte($since);
        $warnedDays = $warned ? (int) $store->deletion_warned_days : 0;
        $warnedAt = $warned ? $store->deletion_warned_at : null;
        $finalWarning = max(config('retention.warn_at_days'));

        $deletesOn = null;
        if (config('retention.prune_enabled')) {
            $finalAt = $warnedDays >= $finalWarning ? $warnedAt : max(now(), $since->copy()->addDays($finalWarning));
            $deletesOn = max(
                $since->copy()->addDays(config('retention.delete_after_days')),
                $finalAt->copy()->addDays(config('retention.min_notice_days')),
            )->startOfDay();
        }

        return [
            'since' => $since,
            'days' => (int) floor($since->diffInDays(now())),
            'warned_days' => $warnedDays,
            'warned_at' => $warnedAt,
            'deletes_on' => $deletesOn,
        ];
    }

    /**
     * One pass over every read-only store. With $dryRun nothing is sent or deleted.
     *
     * @return array<int, array{store: string, action: string, detail: string}>
     */
    public function run(bool $dryRun = false): array
    {
        Subscriptions::catchUp();

        $report = [];
        $subscriptions = Subscription::acrossStores()->where('status', 'suspended')->whereNotNull('suspended_at')->get();
        $stores = Store::whereIn('id', $subscriptions->pluck('store_id'))->get()->keyBy('id');

        foreach ($subscriptions as $subscription) {
            $store = $stores->get($subscription->store_id);
            $status = $store ? $this->status($store, $subscription) : null;
            if (! $status) {
                continue;
            }

            $label = "#{$store->id} {$store->name}";

            if ($status['deletes_on'] && now()->gte($status['deletes_on'])) {
                if ($dryRun) {
                    $report[] = ['store' => $label, 'action' => 'would delete', 'detail' => "read-only {$status['days']} days"];

                    continue;
                }
                try {
                    $result = $this->deletion->delete($store, "Unpaid and read-only for {$status['days']} days.", 'automatic (stores:prune)');
                    $report[] = ['store' => $label, 'action' => 'deleted', 'detail' => array_sum($result['deleted']).' rows, '.$result['files'].' files'];
                } catch (Throwable $e) {
                    report($e);
                    $report[] = ['store' => $label, 'action' => 'failed', 'detail' => $e->getMessage()];
                }

                continue;
            }

            // The highest warning due that hasn't been sent in this suspension.
            $due = collect(config('retention.warn_at_days'))
                ->filter(fn (int $day) => $status['days'] >= $day && $day > $status['warned_days'])
                ->max();
            if (! $due) {
                continue;
            }

            // The date the email promises: as if this warning had just been sent.
            $deletesOn = $this->status($store->replicate()->forceFill([
                'deletion_warned_days' => $due,
                'deletion_warned_at' => now(),
            ]), $subscription)['deletes_on'] ?? $status['since']->copy()->addDays(config('retention.delete_after_days'));

            if ($dryRun) {
                $report[] = ['store' => $label, 'action' => 'would warn', 'detail' => "{$due}-day warning, deletion {$deletesOn->toDateString()}"];

                continue;
            }

            $owner = $store->owner_id ? User::withoutGlobalScopes()->find($store->owner_id) : null;
            $owner?->notify(new StoreDeletionNotice($store->name, $deletesOn));
            $store->forceFill(['deletion_warned_days' => $due, 'deletion_warned_at' => now()])->save();
            $report[] = ['store' => $label, 'action' => 'warned', 'detail' => ($owner ? $owner->email : 'no owner to email').", deletion {$deletesOn->toDateString()}"];
        }

        return $report;
    }
}
