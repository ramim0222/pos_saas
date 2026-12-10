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
 * Title, body and lines may be plain text or [key, replacements]; keys are
 * translated as each person's notice is written, in their own language.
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
     * @param  string|array{0: string, 1?: array<string, mixed>}  $title
     * @param  string|array{0: string, 1?: array<string, mixed>}|list<array{0: string, 1?: array<string, mixed>}>  $body  a list is joined with spaces
     * @param  array<int, string|array{0: string, 1?: array<string, mixed>}>  $lines  extra lines for the email
     */
    public function __construct(
        public readonly string $kind,
        public readonly string|array $title,
        public readonly string|array $body,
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
            'title' => self::say($this->title),
            'body' => self::say($this->body),
            'url' => $this->url,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject(self::say($this->title))
            ->greeting(__('Hi :name,', ['name' => $notifiable->name]))
            ->line(self::say($this->body));

        foreach ($this->lines as $line) {
            $mail->line(self::say($line));
        }

        return $this->url ? $mail->action(__('Open Dokan'), $this->url) : $mail;
    }

    /** Plain text as is; [key, replacements] (or a list of them) in the current language. */
    public static function say(string|array $text): string
    {
        if (is_string($text)) {
            return $text;
        }
        if (isset($text[0]) && is_array($text[0])) {
            return implode(' ', array_map(fn ($part) => self::say($part), $text));
        }

        return __($text[0], $text[1] ?? []);
    }
}
