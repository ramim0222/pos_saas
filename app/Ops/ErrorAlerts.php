<?php

namespace App\Ops;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Emails server errors to the ops address (config/monitoring.php), at most
 * one email per distinct error per window. Never includes what the visitor
 * typed. Uses the file cache and sends straight away, so it still works when
 * the database or the queue is what broke.
 */
class ErrorAlerts
{
    public function notify(Throwable $e): void
    {
        $to = config('monitoring.alert_email');
        if (! $to) {
            return;
        }

        try {
            $key = 'ops.error.'.sha1(get_class($e).'|'.$e->getFile().'|'.$e->getLine());
            $first = Cache::store('file')->add($key, 1, now()->addMinutes(config('monitoring.alert_every_minutes')));
            if (! $first) {
                return;
            }

            $request = app()->runningInConsole() ? null : request();
            $user = Auth::user();
            $lines = [
                get_class($e).': '.$e->getMessage(),
                'At '.str_replace(base_path().DIRECTORY_SEPARATOR, '', $e->getFile()).':'.$e->getLine(),
                'When '.now()->toDateTimeString().' UTC on '.config('app.url').' ('.app()->environment().')',
                $request ? 'Request '.$request->method().' /'.ltrim($request->path(), '/') : 'Command: '.implode(' ', $_SERVER['argv'] ?? []),
                $user ? 'User #'.$user->getAuthIdentifier().($user->store_id ?? null ? ', store #'.$user->store_id : '') : 'No signed-in user',
                '',
                'Trace:',
                ...array_slice(explode("\n", $e->getTraceAsString()), 0, 15),
                '',
                'More errors like this in the next '.config('monitoring.alert_every_minutes').' minutes are only logged.',
            ];

            Mail::raw(implode("\n", $lines), fn ($message) => $message
                ->to($to)
                ->subject('[Dokan '.app()->environment().'] '.str(class_basename($e).': '.$e->getMessage())->limit(120)));
        } catch (Throwable $mailError) {
            Log::warning('Could not send the error alert', ['error' => $mailError->getMessage()]);
        }
    }
}
