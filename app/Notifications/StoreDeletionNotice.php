<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * Warns the owner of a read-only store that it will be deleted
 * (StorePruning), with a link to export their data and one to renew.
 */
class StoreDeletionNotice extends Notification
{
    use Queueable;

    public function __construct(
        private readonly string $storeName,
        private readonly Carbon $deletesOn,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'kind' => 'billing',
            'title' => 'Your store will be deleted on '.$this->deletesOn->format('d M Y'),
            'body' => 'It has been read-only since payment stopped. Renew to keep it, or export your data first.',
            'url' => route('admin.billing.index'),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $date = $this->deletesOn->format('d M Y');

        return (new MailMessage)
            ->subject("{$this->storeName} will be deleted on {$date}")
            ->greeting("Hi {$notifiable->name},")
            ->line("{$this->storeName} has been read-only since its Dokan subscription ended unpaid. On {$date} the store and everything in it (products, sales, customers, staff accounts) will be deleted, and it can't be recovered after that.")
            ->line('To keep it, renew with bKash before then and everything opens again as it was.')
            ->action('Renew now', route('admin.billing.index'))
            ->line('If you are leaving, download a copy of your data first: Settings → Export data, or '.route('admin.settings.export').'.')
            ->line('If you think this is a mistake, contact us through the Dokan website before that date.');
    }
}
