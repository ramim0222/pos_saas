<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

/**
 * Email with a signed link where an invited staff member sets their password.
 */
class StaffInvitation extends Notification
{
    use Queueable;

    public const LINK_DAYS = 7;

    public function __construct(private readonly User $invitedBy) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $store = $notifiable->store?->name ?? __('a store');

        return (new MailMessage)
            ->subject(__('You\'re invited to join :store on Dokan', ['store' => $store]))
            ->greeting(__('Hi :name,', ['name' => $notifiable->name]))
            ->line(__(':name has invited you to join :store on Dokan.', ['name' => $this->invitedBy->name, 'store' => $store]))
            ->action(__('Accept invitation'), self::url($notifiable))
            ->line(__('The link works for :days days. If you weren\'t expecting this, you can ignore this email.', ['days' => self::LINK_DAYS]));
    }

    public static function url(User $user): string
    {
        return URL::temporarySignedRoute('invitation.show', now()->addDays(self::LINK_DAYS), ['user' => $user->id]);
    }
}
