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

        $copy = $result['copy'];
        if ($copy === null) {
            $this->warn('Not copied off the server: set BACKUP_COPY_DISK (DEPLOY.md section 8).');
        } elseif (! $copy['ok']) {
            // The local backup is fine; the failure is reported and shows on /health.
            $this->error('Copying it off the server failed: '.$copy['error']);

            return self::FAILURE;
        } else {
            $this->info('Copied to '.config('backup.copy_disk').'.'.($copy['pruned'] ? " Deleted {$copy['pruned']} copies older than ".config('backup.copy_keep_days').' days.' : ''));
        }

        return self::SUCCESS;
    }
}
