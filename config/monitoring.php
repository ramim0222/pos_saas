<?php

/*
 * Knowing when something breaks (App\Ops\ErrorAlerts, App\Ops\Health).
 */

return [

    // Server errors (500s, failed jobs, failed backups) are emailed here, one
    // email per distinct error per window. Empty: errors are only logged.
    'alert_email' => env('OPS_ALERT_EMAIL'),

    'alert_every_minutes' => (int) env('OPS_ALERT_EVERY_MINUTES', 15),

    // GET /health for an uptime monitor. With a token set, the monitor must
    // call /health?token=…; without one the endpoint is open (it shows only
    // ok/fail and ages, no data).
    'health_token' => env('HEALTH_TOKEN'),

    // /health fails when the scheduler hasn't run for this long (cron missing).
    'scheduler_max_minutes' => 5,

    // ... or when a queued job (emails) has waited this long.
    'queue_max_minutes' => 15,
];
