<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Needs `php artisan schedule:run` every minute from cron (or `schedule:work`).
// Access checks also advance subscriptions on each request, so a missed run
// delays emails, never the read-only switch.
Schedule::command('billing:run')->hourly()->withoutOverlapping();
