<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use App\Support\Plans;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Subscription extends Model
{
    use BelongsToStore;

    protected $fillable = [
        'plan',
        'billing_cycle',
        'amount',
        'status',
        'current_period_start',
        'current_period_end',
        'trial_ends_at',
        'grace_ends_at',
        'reminder_email',
        'reminder_sms',
        'reminder_days_before',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'current_period_start' => 'date',
            'current_period_end' => 'date',
            'trial_ends_at' => 'date',
            'grace_ends_at' => 'date',
            'reminder_email' => 'boolean',
            'reminder_sms' => 'boolean',
        ];
    }

    /**
     * The current store's subscription, starting a trial if it has none yet.
     */
    public static function current(): self
    {
        return static::firstOrCreate([], [
            'plan' => Plans::TRIAL_PLAN,
            'billing_cycle' => 'monthly',
            'amount' => Plans::price(Plans::TRIAL_PLAN, 'monthly'),
            'status' => 'trial',
            'current_period_start' => now(),
            'current_period_end' => now()->addDays(Plans::TRIAL_DAYS),
            'trial_ends_at' => now()->addDays(Plans::TRIAL_DAYS),
        ]);
    }
}
