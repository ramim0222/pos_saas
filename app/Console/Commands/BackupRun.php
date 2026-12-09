<?php

namespace App\Console\Commands;

use App\Ops\Backups;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class BackupRun extends Command
{
    protected $signature = 'backup:run';

    protected $description = 'Back up the database and uploaded files to the backup disk, then delete old backups';

    public function handle(Backups $backups): int
    {
        try {
            $result = $backups->run();
        } catch (Throwable $e) {
            // Reported like any other error, so the ops address hears about it.
            report($e);
            $this->error('Backup failed: '.$e->getMessage());

            return self::FAILURE;
        }

        Log::info('Backup made', $result);
        $this->info("Backed up to {$result['name']} (".max(1, (int) round($result['size'] / 1024))." KB): {$result['tables']} tables, {$result['files']} files.");
        if ($result['pruned']) {
            $this->line("Deleted {$result['pruned']} backups older than ".config('backup.keep_days').' days.');
        }

        return self::SUCCESS;
    }
}
