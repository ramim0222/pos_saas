<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Customer extends Model
{
    use BelongsToStore;

    protected $fillable = [
        'customer_group_id',
        'name',
        'phone',
        'email',
        'address',
        'notes',
        'loyalty_points',
        'due_balance',
    ];

    protected function casts(): array
    {
        return ['due_balance' => 'decimal:2'];
    }

    public function payments(): HasMany
    {
        return $this->hasMany(CustomerPayment::class);
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(CustomerGroup::class, 'customer_group_id');
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LoyaltyLedgerEntry::class);
    }

    public function getTotalOrdersAttribute(): int
    {
        return $this->sales()->count();
    }

    public function getTotalSpendAttribute(): float
    {
        // What they actually spent: refunds come off, voided sales never count (B34).
        return (float) $this->sales()->where('status', 'completed')->sum(DB::raw('total - refunded_total'));
    }
}
