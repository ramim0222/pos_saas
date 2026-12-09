<?php

namespace App\Console\Commands;

use App\Ops\Backups;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class BackupVerify extends Command
{
    protected $signature = 'backup:verify';

    protected $description = 'Restore the latest backup into the scratch database and check it matches';

    public function handle(Backups $backups): int
    {
        try {
            $result = $backups->verify();
        } catch (Throwable $e) {
            report($e);
            $this->error('Verifying the backup failed: '.$e->getMessage());

            return self::FAILURE;
        }

        if (! $result['ok']) {
            report(new RuntimeException('Backup '.$result['backup'].' did not restore cleanly: '.implode('; ', $result['problems'])));
            $this->error("{$result['backup']} restored with differences:");
            foreach ($result['problems'] as $problem) {
                $this->line("  - {$problem}");
            }

            return self::FAILURE;
        }

        Log::info('Backup verified', $result);
        $this->info("{$result['backup']} restores cleanly: {$result['tables']} tables, ".number_format($result['rows']).' rows.');

        return self::SUCCESS;
    }
}
