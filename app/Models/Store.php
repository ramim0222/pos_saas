<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A tenant: one shop business. Every business record belongs to exactly one store.
 */
class Store extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'phone',
        'owner_id',
        'deletion_warned_days',
        'deletion_warned_at',
    ];

    protected function casts(): array
    {
        return ['deletion_warned_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        // Every store starts with the common units of sale; owners can add their own.
        static::created(function (Store $store) {
            $now = now();
            Unit::withoutGlobalScopes()->insertOrIgnore(array_map(
                fn ($name) => ['store_id' => $store->id, 'name' => $name, 'created_at' => $now, 'updated_at' => $now],
                Unit::DEFAULTS,
            ));
        });
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    public function subscription(): HasOne
    {
        return $this->hasOne(Subscription::class);
    }

    public function settings(): HasOne
    {
        return $this->hasOne(StoreSetting::class);
    }
}
