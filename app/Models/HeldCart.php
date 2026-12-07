<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A cart parked at the till to serve the next customer, resumed later. */
class HeldCart extends Model
{
    use BelongsToStore;

    protected $fillable = ['branch_id', 'user_id', 'customer_id', 'label', 'payload'];

    protected function casts(): array
    {
        return ['payload' => 'array'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
