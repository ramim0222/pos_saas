<?php

namespace App\Console\Commands;

use App\Models\Store;
use App\Models\StoreSetting;
use App\Notifications\StoreAlert;
use App\Support\CurrentStore;
use App\Support\DailySummary;
use App\Support\Local;
use Illuminate\Console\Command;

/**
 * Emails each owner who asked for it a summary of yesterday's sales, once
 * their own morning has come (7 am in the store's timezone). Runs hourly;
 * a store is sent each day at most once, and a missed run catches up.
 */
class DailySalesSummary extends Command
{
    public const SEND_FROM_HOUR = 7;

    protected $signature = 'reports:daily {--store= : Only this store} {--force : Ignore the hour and what was already sent}';

    protected $description = "Send owners yesterday's sales summary";

    public function handle(): int
    {
        $sent = 0;

        Store::query()
            ->when($this->option('store'), fn ($q, $id) => $q->whereKey($id))
            ->whereNotNull('owner_id')
            ->with('owner')
            ->each(function (Store $store) use (&$sent) {
                CurrentStore::run($store, function () use ($store, &$sent) {
                    if ($this->sendFor($store)) {
                        $sent++;
                    }
                });
            });

        $this->info("Sent {$sent} daily ".($sent === 1 ? 'summary' : 'summaries').'.');

        return self::SUCCESS;
    }

    private function sendFor(Store $store): bool
    {
        $settings = StoreSetting::query()->first();
        $owner = $store->owner;

        if (! $settings?->notify_daily_sales_email || ! $owner || $owner->staff_status !== 'active') {
            return false;
        }

        $force = (bool) $this->option('force');
        $yesterday = Local::today()->subDay();

        if (! $force) {
            if (Local::at(now())->hour < self::SEND_FROM_HOUR) {
                return false;
            }
            if ($settings->daily_summary_sent_for && $settings->daily_summary_sent_for->gte($yesterday)) {
                return false;
            }
        }

        $s = DailySummary::for($yesterday);

        $lines = [
            ['Transactions: :count, average :average.', ['count' => $s['transactions'], 'average' => Local::money($s['average'])]],
            $s['uncosted_revenue'] > 0
                ? ['Gross profit: :profit (:uncosted of sales have no cost price, so this is overstated).', ['profit' => Local::money($s['gross_profit']), 'uncosted' => Local::money($s['uncosted_revenue'])]]
                : ['Gross profit: :profit.', ['profit' => Local::money($s['gross_profit'])]],
            ['VAT collected: :tax. Refunds: :refunds.', ['tax' => Local::money($s['tax']), 'refunds' => Local::money($s['refunds'])]],
        ];
        if ($s['top_products']) {
            $lines[] = ['Best sellers: :list.', ['list' => collect($s['top_products'])
                ->map(fn ($p) => "{$p['name']} ({$p['quantity']}, ".Local::money($p['revenue']).')')
                ->join('; ')]];
        }
        if ($s['low_stock'] > 0) {
            $lines[] = [$s['low_stock'] === 1 ? ':count product is at or below the reorder point.' : ':count products are at or below the reorder point.', ['count' => $s['low_stock']]];
        }
        if ($s['expiring'] > 0) {
            $lines[] = [$s['expiring'] === 1 ? ':count batch expires within a week.' : ':count batches expire within a week.', ['count' => $s['expiring']]];
        }

        $owner->notify(new StoreAlert(
            kind: 'daily_summary',
            title: [':store: :revenue in sales on :date', ['store' => $store->name, 'revenue' => Local::money($s['revenue']), 'date' => $s['date']]],
            body: $s['transactions'] > 0
                ? ['Sales on :date came to :revenue, after refunds.', ['date' => $s['date'], 'revenue' => Local::money($s['revenue'])]]
                : ['There were no sales on :date.', ['date' => $s['date']]],
            url: route('admin.reports.index', ['from' => $yesterday->toDateString(), 'to' => $yesterday->toDateString()]),
            email: true,
            lines: $s['transactions'] > 0 ? $lines : [],
        ));

        $settings->forceFill(['daily_summary_sent_for' => $yesterday])->save();

        return true;
    }
}
