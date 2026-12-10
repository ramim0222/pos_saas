<?php

namespace App\Notifications;

use App\Models\Subscription;
use App\Support\Local;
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
                'due' => $s->status === 'trial' ? __('Your free trial ends soon') : __('Your plan renews soon'),
                'grace' => __('Your subscription has ended'),
                default => __('Your store is read-only'),
            },
            'body' => match ($this->kind) {
                'due' => __('Paid until :date. Renew with bKash to keep everything running.', ['date' => Local::date($s->current_period_end, true)]),
                'grace' => __('Everything keeps working until :date. Renew before then.', ['date' => Local::date($s->grace_ends_at, true)]),
                default => __('You can still view and export everything. Renew to open sales and changes again.'),
            },
            'url' => route('admin.billing.index'),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $s = $this->subscription;
        $store = $notifiable->store?->name ?? __('your store');
        $price = $s->renewalPrice();
        $amount = $price ? '৳'.number_format($price) : __('your plan price');
        $end = $s->current_period_end;
        $mail = (new MailMessage)->greeting(__('Hi :name,', ['name' => $notifiable->name]));

        return match ($this->kind) {
            'due' => $mail
                ->subject($s->status === 'trial'
                    ? __('Your Dokan trial ends on :date', ['date' => $end->format('d M')])
                    : __('Your Dokan plan renews on :date', ['date' => $end->format('d M')]))
                ->line($s->status === 'trial'
                    ? __('The free trial for :store ends on :date.', ['store' => $store, 'date' => $end->format('d M Y')])
                    : __('The :plan plan for :store is paid until :date.', ['plan' => $s->plan, 'store' => $store, 'date' => $end->format('d M Y')]))
                ->line(__('Renew with bKash (:amount, :plan, billed :cycle) to keep everything running. Paying early keeps your remaining days.', ['amount' => $amount, 'plan' => $s->renewalPlan(), 'cycle' => __($s->renewalCycle())]))
                ->action(__('Renew now'), route('admin.billing.index')),
            'grace' => $mail
                ->subject(__('Your Dokan subscription has ended'))
                ->line(__('The subscription for :store ended on :date.', ['store' => $store, 'date' => $end->format('d M Y')]))
                ->line(__('Everything keeps working for :days more days, until :date. After that the store becomes read-only until you renew.', ['days' => Plans::GRACE_DAYS, 'date' => $s->grace_ends_at?->format('d M Y')]))
                ->action(__('Renew now'), route('admin.billing.index')),
            default => $mail
                ->subject(__('Your Dokan store is now read-only'))
                ->line(__('The grace period for :store has ended, so the store is read-only: you can still view and export everything, but sales and changes are paused.', ['store' => $store]))
                ->line(__('Renew with bKash (:amount) and everything opens again straight away.', ['amount' => $amount]))
                ->action(__('Renew now'), route('admin.billing.index')),
        };
    }
}
