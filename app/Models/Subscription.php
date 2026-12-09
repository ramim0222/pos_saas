<?php

namespace App\Models;

use App\Support\Local;
use App\Models\Concerns\BelongsToStore;
use App\Support\Plans;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The store's subscription.
 *
 * Lifecycle: trial or active → grace (GRACE_DAYS of full access after the
 * period ends unpaid) → suspended (read-only). A payment makes it active.
 * current_period_end is the renewal date: access is paid up to, not
 * including, that day.
 */
class Subscription extends Model
{
    use BelongsToStore;

    protected $fillable = [
        'plan',
        'pending_plan',
        'billing_cycle',
        'pending_billing_cycle',
        'amount',
        'status',
        'current_period_start',
        'current_period_end',
        'trial_ends_at',
        'grace_ends_at',
        'suspended_at',
        'reminder_email',
        'reminder_sms',
        'reminder_days_before',
        'reminded_for',
        'notified_status',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'current_period_start' => 'date',
            'current_period_end' => 'date',
            'trial_ends_at' => 'date',
            'grace_ends_at' => 'date',
            'suspended_at' => 'datetime',
            'reminded_for' => 'date',
            'reminder_email' => 'boolean',
            'reminder_sms' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // When the store became read-only, however that happened (lapsed or set
        // by the platform team). Starts the 90-day clock in stores:prune.
        static::saving(function (Subscription $s) {
            if (! $s->isDirty('status')) {
                return;
            }
            if ($s->status !== 'suspended') {
                $s->suspended_at = null;
            } elseif (! $s->suspended_at) {
                // Lapsed while nobody looked: the grace end is the true moment.
                $s->suspended_at = $s->grace_ends_at && $s->grace_ends_at->isPast() ? $s->grace_ends_at : now();
            }
        });
    }

    /**
     * The current store's subscription, starting a trial if it has none yet.
     */
    public static function current(): self
    {
        return static::firstOrCreate([], [
            'plan' => Plans::TRIAL_PLAN,
            'billing_cycle' => 'monthly',
            'amount' => Plans::price(Plans::TRIAL_PLAN, 'monthly') ?? 0,
            'status' => 'trial',
            'current_period_start' => Local::businessToday(),
            'current_period_end' => Local::businessToday()->addDays(Plans::TRIAL_DAYS),
            'trial_ends_at' => Local::businessToday()->addDays(Plans::TRIAL_DAYS),
        ]);
    }

    /**
     * Moves the status on when dates have passed. Safe to call on every
     * request: it only writes when something changes. Access checks call it
     * too, so a store is never left open because the scheduler didn't run.
     */
    public function advance(?CarbonInterface $today = null): bool
    {
        [$status, $graceEndsAt] = $this->statusOn($today);

        if ($status === $this->status) {
            return false;
        }

        $this->status = $status;
        $this->grace_ends_at = $graceEndsAt;
        $this->save();

        return true;
    }

    /**
     * The status and grace end the subscription has on $today, without
     * saving. Lets reports across stores show the truth for stores nobody
     * has opened lately.
     *
     * @return array{0: string, 1: ?Carbon}
     */
    public function statusOn(?CarbonInterface $today = null): array
    {
        $today = Carbon::instance($today ?? Local::businessToday())->startOfDay();
        $status = $this->status;
        $graceEndsAt = $this->grace_ends_at;

        if (in_array($status, ['trial', 'active'], true) && $today->gte($this->current_period_end)) {
            $status = 'grace';
            $graceEndsAt = $this->current_period_end->copy()->addDays(Plans::GRACE_DAYS);
        }

        if ($status === 'grace' && $graceEndsAt && $today->gte($graceEndsAt)) {
            $status = 'suspended';
        }

        return [$status, $graceEndsAt];
    }

    /** What the store pays per month at its current price (yearly spread over 12). */
    public function monthlyValue(): float
    {
        $amount = (float) $this->amount;

        return $this->billing_cycle === 'yearly' ? $amount / 12 : $amount;
    }

    public function isReadOnly(): bool
    {
        return $this->status === 'suspended';
    }

    /** The plan the next renewal pays for: a scheduled change, or the current plan. */
    public function renewalPlan(): string
    {
        return $this->pending_plan ?: $this->plan;
    }

    public function renewalCycle(): string
    {
        return $this->pending_billing_cycle ?: $this->billing_cycle;
    }

    /**
     * Whole taka due for the next renewal. Plans priced by sales renew at the
     * agreed amount stored on the subscription.
     */
    public function renewalPrice(): ?int
    {
        $plan = $this->renewalPlan();

        if (! Plans::isSelfServe($plan)) {
            return $this->amount > 0 ? (int) ceil((float) $this->amount) : null;
        }

        return Plans::price($plan, $this->renewalCycle());
    }

    /** Days until the period (trial or paid) or the grace period ends. */
    public function daysLeft(?CarbonInterface $today = null): ?int
    {
        $today = Carbon::instance($today ?? Local::businessToday())->startOfDay();
        $until = match ($this->status) {
            'trial', 'active' => $this->current_period_end,
            'grace' => $this->grace_ends_at,
            default => null,
        };

        return $until ? (int) max(0, $today->diffInDays($until, false)) : null;
    }
}
