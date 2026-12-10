<?php

namespace App\Console\Commands;

use App\Models\Store;
use App\Platform\StoreDeletion;
use Illuminate\Console\Command;
use Throwable;

/**
 * Deletes one store from the command line: the same as the platform screen,
 * but with no web time limit, so it suits very large stores. Cannot be undone.
 */
class StoresDelete extends Command
{
    protected $signature = 'stores:delete
        {store : The store\'s id (shown on the platform store page)}
        {--reason= : Why it is being deleted; kept in the platform audit log}
        {--force : Skip typing the store name to confirm (for scripts)}';

    protected $description = 'Delete one store and everything in it (cannot be undone)';

    public function handle(StoreDeletion $deletion): int
    {
        $store = Store::find($this->argument('store'));
        if (! $store) {
            $this->error("No store with id {$this->argument('store')}.");

            return self::FAILURE;
        }

        $this->line("Store #{$store->id}: <options=bold>{$store->name}</>");
        $counts = $deletion->counts($store);
        $this->table(['What', 'Rows'], collect($counts)->map(fn (int $n, string $table) => [$table, number_format($n)])->values()->all());

        $reason = trim((string) ($this->option('reason') ?? ''));
        while (mb_strlen($reason) < 5) {
            if (! $this->input->isInteractive()) {
                $this->error('Give a reason of at least 5 characters with --reason.');

                return self::FAILURE;
            }
            $reason = trim((string) $this->ask('Why is this store being deleted? (kept in the platform audit log)'));
        }

        if (! $this->option('force')) {
            if (! $this->input->isInteractive()) {
                $this->error('Run it interactively to confirm, or pass --force.');

                return self::FAILURE;
            }
            if (trim((string) $this->ask('This cannot be undone. Type the store name to confirm')) !== trim($store->name)) {
                $this->error('The name didn\'t match. Nothing was deleted.');

                return self::FAILURE;
            }
        }

        $started = microtime(true);

        try {
            $result = $deletion->delete($store, $reason, 'command line (stores:delete)');
        } catch (Throwable $e) {
            $this->error("Nothing was deleted: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Deleted %s: %s records and %d files in %.1f s.',
            $store->name,
            number_format(array_sum($result['deleted'])),
            $result['files'],
            microtime(true) - $started,
        ));

        return self::SUCCESS;
    }
}
