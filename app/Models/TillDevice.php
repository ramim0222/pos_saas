<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A browser used as a till, and the offline sales it last said it was
 * holding (waiting to be sent, or refused and needing the cashier).
 */
class TillDevice extends Model
{
    use BelongsToStore;

    /** A device holding sales that hasn't reported for this long is flagged to owners. */
    public const QUIET_AFTER_HOURS = 12;

    protected $fillable = [
        'device_id', 'label', 'user_id', 'branch_id', 'waiting', 'problems',
        'waiting_total', 'oldest_waiting_at', 'reported_at', 'alerted_at',
    ];

    protected function casts(): array
    {
        return [
            'waiting' => 'integer',
            'problems' => 'integer',
            'waiting_total' => 'decimal:2',
            'oldest_waiting_at' => 'datetime',
            'reported_at' => 'datetime',
            'alerted_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function isQuiet(): bool
    {
        return $this->reported_at === null || $this->reported_at->lt(now()->subHours(self::QUIET_AFTER_HOURS));
    }
}
