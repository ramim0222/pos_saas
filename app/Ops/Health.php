<?php

namespace App\Ops;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * What an uptime monitor needs to know beyond "the site answers": the
 * database works, cron runs the scheduler, emails aren't stuck, and there is
 * a recent backup that was proven to restore.
 */
class Health
{
    public const HEARTBEAT = 'ops.scheduler.heartbeat';

    /** @return array{ok: bool, checks: array<string, array{ok: bool, detail: string}>} */
    public function check(): array
    {
        $checks = [
            'database' => $this->guard(fn () => $this->database()),
            'scheduler' => $this->guard(fn () => $this->scheduler()),
            'queue' => $this->guard(fn () => $this->queue()),
        ];

        if (config('backup.enabled')) {
            $checks['backup'] = $this->guard(fn () => $this->backup());
            if (config('backup.copy_disk')) {
                $checks['backup_copy'] = $this->guard(fn () => $this->backupCopy());
            }
            if (config('backup.verify_database')) {
                $checks['backup_restore'] = $this->guard(fn () => $this->restoreTest());
            }
        }

        return ['ok' => collect($checks)->every(fn ($c) => $c['ok']), 'checks' => $checks];
    }

    private function database(): array
    {
        DB::select('select 1');

        return ['ok' => true, 'detail' => 'connected'];
    }

    private function scheduler(): array
    {
        $last = Cache::get(self::HEARTBEAT);
        if (! $last) {
            return ['ok' => false, 'detail' => 'has never run: add `php artisan schedule:run` to cron every minute'];
        }
        $minutes = (int) floor((now()->timestamp - $last) / 60);

        return [
            'ok' => $minutes <= config('monitoring.scheduler_max_minutes'),
            'detail' => "last ran {$minutes} min ago",
        ];
    }

    private function queue(): array
    {
        if (config('queue.default') !== 'database' || ! Schema::hasTable('jobs')) {
            return ['ok' => true, 'detail' => 'not using the database queue'];
        }

        $oldest = DB::table('jobs')->whereNull('reserved_at')->min('available_at');
        $waiting = $oldest ? (int) floor((now()->timestamp - $oldest) / 60) : 0;
        $failed = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count() : 0;

        return [
            'ok' => $waiting <= config('monitoring.queue_max_minutes'),
            'detail' => ($oldest ? "oldest job waiting {$waiting} min" : 'nothing waiting').", {$failed} failed in 24 h",
        ];
    }

    private function backup(): array
    {
        $at = app(Backups::class)->latestAt();
        if (! $at) {
            return ['ok' => false, 'detail' => 'no backup yet'];
        }
        $hours = (int) floor($at->diffInMinutes(now()) / 60);

        return ['ok' => $hours <= config('backup.max_age_hours'), 'detail' => "latest is {$hours} h old"];
    }

    /** The off-site copy, from the last run's record (no call to the cloud on every health check). */
    private function backupCopy(): array
    {
        $last = Cache::get(Backups::LAST_COPY);
        if (! $last) {
            return ['ok' => false, 'detail' => 'nothing copied off the server yet'];
        }
        if (! $last['ok']) {
            return ['ok' => false, 'detail' => 'last copy failed: '.$last['error']];
        }
        $hours = (int) floor(Carbon::parse($last['at'])->diffInMinutes(now()) / 60);

        return ['ok' => $hours <= config('backup.max_age_hours'), 'detail' => "latest copy is {$hours} h old"];
    }

    private function restoreTest(): array
    {
        $last = Cache::get(Backups::LAST_VERIFY);
        if (! $last) {
            return ['ok' => false, 'detail' => 'never tested: run `php artisan backup:verify`'];
        }
        $days = (int) floor(Carbon::parse($last['at'])->diffInHours(now()) / 24);

        return [
            'ok' => $last['ok'] && $days <= 8,
            'detail' => ($last['ok'] ? 'restored cleanly' : 'restored with differences')." {$days} d ago",
        ];
    }

    private function guard(callable $check): array
    {
        try {
            return $check();
        } catch (Throwable $e) {
            return ['ok' => false, 'detail' => class_basename($e).': '.str($e->getMessage())->limit(120)];
        }
    }
}
