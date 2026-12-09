<?php

namespace App\Notifications;

use App\Support\Local;
use App\Models\Subscription;
use App\Support\Plans;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Emails the store owner about their subscription:
 * 'due' (renewal coming up), 'grace' (period ended unpaid) or
 * 'suspended' (grace over, the store is now read-only).
 */
class SubscriptionNotice extends Notification
{
    use Queueable;

    public function __construct(
        public readonly string $kind,
        private readonly Subscription $subscription,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    /** The bell entry in the store. */
    public function toArray(object $notifiable): array
    {
        $s = $this->subscription;

        return [
            'kind' => 'billing',
            'title' => match ($this->kind) {
                'due' => $s->status === 'trial' ? 'Your free trial ends soon' : 'Your plan renews soon',
                'grace' => 'Your subscription has ended',
                default => 'Your store is read-only',
            },
            'body' => match ($this->kind) {
                'due' => 'Paid until '.Local::date($s->current_period_end, true).'. Renew with bKash to keep everything running.',
                'grace' => 'Everything keeps working until '.Local::date($s->grace_ends_at, true).'. Renew before then.',
                default => 'You can still view and export everything. Renew to open sales and changes again.',
            },
            'url' => route('admin.billing.index'),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $s = $this->subscription;
        $store = $notifiable->store?->name ?? 'your store';
        $price = $s->renewalPrice();
        $amount = $price ? '৳'.number_format($price) : 'your plan price';
        $mail = (new MailMessage)->greeting("Hi {$notifiable->name},");

        return match ($this->kind) {
            'due' => $mail
                ->subject($s->status === 'trial' ? "Your Dokan trial ends on {$s->current_period_end->format('d M')}" : "Your Dokan plan renews on {$s->current_period_end->format('d M')}")
                ->line($s->status === 'trial'
                    ? "The free trial for {$store} ends on {$s->current_period_end->format('d M Y')}."
                    : "The {$s->plan} plan for {$store} is paid until {$s->current_period_end->format('d M Y')}.")
                ->line("Renew with bKash ({$amount}, {$s->renewalPlan()}, billed {$s->renewalCycle()}) to keep everything running. Paying early keeps your remaining days.")
                ->action('Renew now', route('admin.billing.index')),
            'grace' => $mail
                ->subject('Your Dokan subscription has ended')
                ->line("The subscription for {$store} ended on {$s->current_period_end->format('d M Y')}.")
                ->line('Everything keeps working for '.Plans::GRACE_DAYS." more days, until {$s->grace_ends_at?->format('d M Y')}. After that the store becomes read-only until you renew.")
                ->action('Renew now', route('admin.billing.index')),
            default => $mail
                ->subject('Your Dokan store is now read-only')
                ->line("The grace period for {$store} has ended, so the store is read-only: you can still view and export everything, but sales and changes are paused.")
                ->line("Renew with bKash ({$amount}) and everything opens again straight away.")
                ->action('Renew now', route('admin.billing.index')),
        };
    }
}
