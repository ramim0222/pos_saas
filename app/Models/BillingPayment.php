<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

/**
 * One payment towards the store's subscription. Online checkouts start as
 * 'pending' with a bKash paymentID and become 'paid' only after bKash
 * confirms the payment on a server-to-server call. Paid rows are invoices.
 */
class BillingPayment extends Model
{
    use BelongsToStore;

    protected $fillable = [
        'invoice_number',
        'plan',
        'purpose',
        'billing_cycle',
        'amount',
        'period_start',
        'period_end',
        'method',
        'transaction_id',
        'gateway_payment_id',
        'status',
        'failure_reason',
        'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'period_start' => 'date',
            'period_end' => 'date',
            'paid_at' => 'datetime',
        ];
    }

    public function methodLabel(): string
    {
        return match ($this->method) {
            'bkash' => 'bKash',
            'bkash_manual' => 'bKash (manual)',
            default => ucfirst((string) $this->method),
        };
    }
}
