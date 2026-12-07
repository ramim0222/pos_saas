<?php

namespace App\Support;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;

/**
 * Validation rules limited to the current store, so an ID or SKU from
 * another store is treated as if it did not exist.
 */
class StoreRule
{
    public static function exists(string $table, string $column = 'id'): Exists
    {
        return Rule::exists($table, $column)->where('store_id', CurrentStore::id() ?? 0);
    }

    public static function unique(string $table, string $column): Unique
    {
        return Rule::unique($table, $column)->where('store_id', CurrentStore::id() ?? 0);
    }
}
