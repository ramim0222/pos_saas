<?php

namespace App\Listeners;

use App\Models\User;
use App\Platform\Impersonation;
use App\Support\Activity;
use Illuminate\Auth\Events\Login;

class RecordLogin
{
    public function handle(Login $event): void
    {
        $user = $event->user;

        // Platform sign-ins have their own audit log; support sessions log themselves.
        if ($event->guard !== 'web' || ! $user instanceof User || Impersonation::current()) {
            return;
        }

        // Blocked accounts are signed straight back out by LoginRequest; don't log them in.
        if (in_array($user->staff_status ?? null, ['invited', 'suspended'], true)) {
            return;
        }

        Activity::log('login', 'Signed in', $user);
    }
}
