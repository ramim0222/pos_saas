<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Sale extends Model
{
    use BelongsToStore;

    protected $fillable = [
        'sale_number',
        'client_ref',
        'offline',
        'synced_at',
        'branch_id',
        'cashier_id',
        'shift_id',
        'customer_id',
        'subtotal',
        'discount_total',
        'tax_total',
        'total',
        'amount_tendered',
        'change_due',
        'due_amount',
        'points_redeemed',
        'points_value',
        'points_earned',
        'refunded_total',
        'notes',
        'status',
        'void_reason',
        'refund_reason',
        'refunded_at',
        'voided_at',
        'sold_at',
    ];

    protected function casts(): array
    {
        return [
            'offline' => 'boolean',
            'synced_at' => 'datetime',
            'sync_issues' => 'array',
            'subtotal' => 'decimal:2',
            'discount_total' => 'decimal:2',
            'tax_total' => 'decimal:2',
            'total' => 'decimal:2',
            'amount_tendered' => 'decimal:2',
            'change_due' => 'decimal:2',
            'due_amount' => 'decimal:2',
            'points_value' => 'decimal:2',
            'refunded_total' => 'decimal:2',
            'sold_at' => 'datetime',
            'refunded_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SalePayment::class);
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(SaleRefund::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    /** Total less what has been refunded: what this sale still counts for. */
    public function netTotal(): float
    {
        return round((float) $this->total - (float) $this->refunded_total, 2);
    }

    public function isPartlyRefunded(): bool
    {
        return $this->status === 'completed' && (float) $this->refunded_total > 0;
    }
}
