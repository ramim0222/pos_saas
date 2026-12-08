<?php

namespace App\Models\Concerns;

use App\Models\Scopes\StoreScope;
use App\Models\Store;
use App\Support\CurrentStore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Scopes every query to the current store and stamps store_id on create.
 * Cross-store access needs an explicit withoutGlobalScope(StoreScope::class).
 */
trait BelongsToStore
{
    public static function bootBelongsToStore(): void
    {
        static::addGlobalScope(new StoreScope);

        static::creating(function ($model) {
            if (empty($model->store_id) && CurrentStore::id()) {
                $model->store_id = CurrentStore::id();
            }
        });
    }

    /** Every store's rows: for the platform admin, which acts for no store. */
    public static function acrossStores(): Builder
    {
        return static::withoutGlobalScope(StoreScope::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
