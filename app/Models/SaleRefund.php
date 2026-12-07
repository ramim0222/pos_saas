<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Money and items going back to a customer: a refund, a void (everything) or
 * the returned half of an exchange. `payments` says how the money went back.
 */
class SaleRefund extends Model
{
    use BelongsToStore;

    protected $fillable = ['sale_id', 'shift_id', 'user_id', 'type', 'reason', 'amount', 'payments', 'points_returned', 'points_reversed', 'due_reduced', 'restocked'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'due_reduced' => 'decimal:2',
            'payments' => 'array',
            'restocked' => 'boolean',
        ];
    }

    /** Amount paid back by one method, e.g. cash out of the drawer. */
    public function paidBy(string $method): float
    {
        return (float) collect($this->payments)->where('method', $method)->sum('amount');
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleRefundItem::class);
    }
}
