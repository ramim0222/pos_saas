<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A notice for store staff: always in the bell, and emailed when $email is
 * set (the owner, when the store asked for that kind of email).
 *
 * The bell entry is written at once; the email waits in the queue, so a slow
 * mail server never holds up a sale. The scheduler works the queue every
 * minute (routes/console.php).
 */
class StoreAlert extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  string  $kind  low_stock | daily_summary | offline_sync | till_quiet
     * @param  array<int, string>  $lines  extra lines for the email
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $title,
        public readonly string $body,
        public readonly ?string $url = null,
        public readonly bool $email = false,
        public readonly array $lines = [],
    ) {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return $this->email && $notifiable->email ? ['database', 'mail'] : ['database'];
    }

    /** The bell entry is written straight away; only the email is queued. */
    public function viaConnections(): array
    {
        return ['database' => 'sync'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'kind' => $this->kind,
            'title' => $this->title,
            'body' => $this->body,
            'url' => $this->url,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject($this->title)
            ->greeting("Hi {$notifiable->name},")
            ->line($this->body);

        foreach ($this->lines as $line) {
            $mail->line($line);
        }

        return $this->url ? $mail->action('Open Dokan', $this->url) : $mail;
    }
}
