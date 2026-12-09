<?php

use Illuminate\Foundation\Inspiring;
use App\Ops\Health;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Needs `php artisan schedule:run` every minute from cron (or `schedule:work`).
// Access checks also advance subscriptions on each request, so a missed run
// delays emails, never the read-only switch.
Schedule::command('billing:run')->hourly()->withoutOverlapping();

// Yesterday's sales for owners who asked; each store's own 7 am.
Schedule::command('reports:daily')->hourly()->withoutOverlapping();

// Emails wait in the database queue so a slow mail server never holds up a
// sale. With a supervised `queue:work` this is a harmless no-op; without one,
// it sends what's waiting once a minute.
Schedule::command('queue:work --stop-when-empty --max-time=50 --tries=3')->everyMinute()->withoutOverlapping();

// Proof the scheduler runs, for /health.
Schedule::call(fn () => Cache::forever(Health::HEARTBEAT, now()->timestamp))->everyMinute()->name('ops:heartbeat');

// A full backup every night, and a test restore of the latest every week
// (config/backup.php). Times are the server's (UTC): 21:30 is 3:30 am in Dhaka.
if (config('backup.enabled')) {
    Schedule::command('backup:run')->dailyAt('21:30')->withoutOverlapping()->onOneServer();
    Schedule::command('backup:verify')->weeklyOn(0, '22:30')->withoutOverlapping()->onOneServer();
}
