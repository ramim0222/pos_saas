<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Link to set a platform password: sent when someone is added to the team
 * ($invite) and for "forgot password" on the platform sign-in page.
 */
class PlatformPasswordLink extends Notification
{
    public function __construct(public readonly string $token, public readonly bool $invite = false) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = route('platform.password.reset', ['token' => $this->token, 'email' => $notifiable->getEmailForPasswordReset()]);
        $minutes = config('auth.passwords.platform_admins.expire');

        if ($this->invite) {
            return (new MailMessage)
                ->subject('You have been added to the Dokan platform team')
                ->greeting("Hello {$notifiable->name},")
                ->line('An account has been created for you on the Dokan platform admin.')
                ->action('Set your password', $url)
                ->line("This link expires in {$minutes} minutes. If it has expired, use \"Forgot password\" on the platform sign-in page.")
                ->line('After setting a password you will be asked to connect an authenticator app.');
        }

        return (new MailMessage)
            ->subject('Reset your Dokan platform password')
            ->line('We received a request to reset the password for your Dokan platform account.')
            ->action('Reset password', $url)
            ->line("This link expires in {$minutes} minutes.")
            ->line('If you did not ask for this, you can ignore this email.');
    }
}
