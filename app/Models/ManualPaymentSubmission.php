<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A bKash Send Money payment the owner reports by hand. The platform team
 * checks it against the bKash statement and approves or rejects it; an
 * approval records a BillingPayment and renews the subscription.
 */
class ManualPaymentSubmission extends Model
{
    use BelongsToStore;

    protected $fillable = [
        'user_id',
        'transaction_id',
        'amount',
        'plan',
        'billing_cycle',
        'screenshot_path',
        'notes',
        'status',
        'reviewed_at',
        'review_note',
        'billing_payment_id',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'reviewed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function billingPayment(): BelongsTo
    {
        return $this->belongsTo(BillingPayment::class);
    }
}
