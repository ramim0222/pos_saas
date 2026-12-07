<?php

namespace App\Support;

use App\Models\Store;
use Closure;
use Illuminate\Support\Facades\Auth;

/**
 * Resolves which store the current code is acting for.
 *
 * - An explicit store set with set()/run() wins (seeders, jobs, console).
 * - Otherwise the signed-in user's store is used.
 * - A signed-in user without a store resolves to 0, which matches no rows:
 *   store data fails closed rather than leaking across stores.
 * - With nobody signed in and nothing set, id() is null and queries are not scoped
 *   (migrations, seeders before set(), the public site).
 */
class CurrentStore
{
    private static ?int $override = null;

    public static function id(): ?int
    {
        if (self::$override !== null) {
            return self::$override;
        }

        if (Auth::hasUser()) {
            return (int) (Auth::user()->store_id ?? 0);
        }

        return null;
    }

    public static function store(): ?Store
    {
        $id = self::id();

        return $id ? Store::find($id) : null;
    }

    public static function set(Store|int|null $store): void
    {
        self::$override = $store instanceof Store ? $store->id : $store;
    }

    public static function forget(): void
    {
        self::$override = null;
    }

    /**
     * Run a callback as the given store, then restore the previous context.
     */
    public static function run(Store|int $store, Closure $callback): mixed
    {
        $previous = self::$override;
        self::set($store);

        try {
            return $callback();
        } finally {
            self::$override = $previous;
        }
    }
}
