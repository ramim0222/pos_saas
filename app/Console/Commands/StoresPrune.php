<?php

namespace App\Console\Commands;

use App\Platform\StorePruning;
use Illuminate\Console\Command;

/**
 * Warns, then deletes, stores that have been read-only (unpaid) too long.
 * See StorePruning and config/retention.php.
 */
class StoresPrune extends Command
{
    protected $signature = 'stores:prune {--dry-run : Show what would happen without emailing or deleting}';

    protected $description = 'Warn owners of long-unpaid stores, then delete stores read-only for 90 days (STORE_PRUNE_ENABLED)';

    public function handle(StorePruning $pruning): int
    {
        if (! config('retention.prune_enabled')) {
            $this->warn('Store pruning is off. Set STORE_PRUNE_ENABLED=true to turn it on; showing what it would do.');
            config(['retention.prune_enabled' => true]);
            $dryRun = true;
        } else {
            $dryRun = (bool) $this->option('dry-run');
        }

        $report = $pruning->run($dryRun);

        if (! $report) {
            $this->info('Nothing to do: no read-only store is due a warning or deletion.');

            return self::SUCCESS;
        }

        $this->table(['Store', 'Action', 'Detail'], $report);

        return collect($report)->contains('action', 'failed') ? self::FAILURE : self::SUCCESS;
    }
}
