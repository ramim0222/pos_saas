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
            "Transactions: {$s['transactions']}, average ".Local::money($s['average']).'.',
            'Gross profit: '.Local::money($s['gross_profit']).($s['uncosted_revenue'] > 0
                ? ' ('.Local::money($s['uncosted_revenue']).' of sales have no cost price, so this is overstated).'
                : '.'),
            'VAT collected: '.Local::money($s['tax']).'. Refunds: '.Local::money($s['refunds']).'.',
        ];
        if ($s['top_products']) {
            $lines[] = 'Best sellers: '.collect($s['top_products'])
                ->map(fn ($p) => "{$p['name']} ({$p['quantity']}, ".Local::money($p['revenue']).')')
                ->join('; ').'.';
        }
        if ($s['low_stock'] > 0) {
            $lines[] = "{$s['low_stock']} ".($s['low_stock'] === 1 ? 'product is' : 'products are').' at or below the reorder point.';
        }
        if ($s['expiring'] > 0) {
            $lines[] = "{$s['expiring']} ".($s['expiring'] === 1 ? 'batch expires' : 'batches expire').' within a week.';
        }

        $owner->notify(new StoreAlert(
            kind: 'daily_summary',
            title: "{$store->name}: ".Local::money($s['revenue'])." in sales on {$s['date']}",
            body: $s['transactions'] > 0
                ? "Sales on {$s['date']} came to ".Local::money($s['revenue']).', after refunds.'
                : "There were no sales on {$s['date']}.",
            url: route('admin.reports.index', ['from' => $yesterday->toDateString(), 'to' => $yesterday->toDateString()]),
            email: true,
            lines: $s['transactions'] > 0 ? $lines : [],
        ));

        $settings->forceFill(['daily_summary_sent_for' => $yesterday])->save();

        return true;
    }
}
