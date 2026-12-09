<?php

namespace App\Console\Commands;

use App\Ops\Backups;
use Illuminate\Console\Command;
use Throwable;

class BackupRestore extends Command
{
    protected $signature = 'backup:restore
        {backup? : Backup name as listed by --list (default: the latest)}
        {--database= : Load into this database instead of the live one}
        {--with-files : Also put the uploaded files back}
        {--list : Show the backups and stop}
        {--force : Allow overwriting the live database}';

    protected $description = 'Restore a backup, into the live database (with --force) or another one';

    public function handle(Backups $backups): int
    {
        if ($this->option('list')) {
            $list = $backups->list();
            $list ? $this->table(['Backup'], array_map(fn ($n) => [$n], array_reverse($list))) : $this->line('No backups yet.');

            return self::SUCCESS;
        }

        $name = $this->argument('backup') ?: $backups->latest();
        if (! $name) {
            $this->error('There are no backups to restore.');

            return self::FAILURE;
        }
        if (! str_contains($name, '/')) {
            $name = config('backup.path').'/'.$name;
        }

        $live = config('database.connections.'.config('database.default').'.database');
        $target = $this->option('database') ?: $live;

        if ($target === $live) {
            if (! $this->option('force')) {
                $this->error("This would replace the live database ({$live}) with {$name}. Everything since that backup would be lost.");
                $this->line('Add --force to do it, or --database=other_db to restore beside it.');

                return self::FAILURE;
            }
            if ($this->input->isInteractive() && ! $this->confirm("Replace the live database {$live} with {$name}?")) {
                return self::FAILURE;
            }
        }

        try {
            $manifest = $backups->restore($name, $target, (bool) $this->option('with-files'));
        } catch (Throwable $e) {
            $this->error('Restore failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info("Restored {$name} (taken {$manifest['created_at']}) into {$target}.");
        if ($this->option('with-files')) {
            $this->line("Put back {$manifest['files']} uploaded files.");
        }

        return self::SUCCESS;
    }
}
