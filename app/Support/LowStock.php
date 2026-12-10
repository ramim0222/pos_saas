<?php

namespace App\Support;

use App\Models\Product;
use App\Models\StockLevel;
use App\Models\StoreSetting;
use App\Models\User;
use App\Notifications\StoreAlert;
use Illuminate\Support\Facades\DB;

/**
 * Low-stock alerts. StockService calls watch() for every stock change; once
 * the change is committed, each product touched is checked once.
 *
 * A product alerts when its stock across all branches falls to its reorder
 * point or below, then stays quiet until it has been restocked above it.
 */
class LowStock
{
    /** Seeders turn alerts off so demo data doesn't fill the bell. */
    public static bool $paused = false;

    /** @var array<string, array{0: int, 1: int}> product checks waiting for the commit */
    private static array $pending = [];

    public static function watch(int $productId, int $storeId): void
    {
        if (self::$paused) {
            return;
        }

        self::$pending["{$storeId}:{$productId}"] = [$storeId, $productId];

        // Every change asks for a flush; the first one to run does them all.
        // (Asking only once could strand checks after a rolled-back transaction.)
        DB::afterCommit(fn () => self::flush());
    }

    public static function flush(): void
    {
        $pending = self::$pending;
        self::$pending = [];

        foreach ($pending as [$storeId, $productId]) {
            CurrentStore::run($storeId, fn () => self::check($productId));
        }
    }

    /** Alert or re-arm one product in the current store. */
    public static function check(int $productId): void
    {
        $product = Product::find($productId, ['id', 'name', 'sku', 'reorder_point', 'low_stock_alerted_at']);
        if (! $product) {
            return;
        }

        $stock = (int) StockLevel::where('product_id', $productId)->sum('quantity');
        $low = $stock <= (int) $product->reorder_point;

        if (! $low) {
            if ($product->low_stock_alerted_at) {
                Product::whereKey($productId)->toBase()->update(['low_stock_alerted_at' => null]);
            }

            return;
        }

        if ($product->low_stock_alerted_at) {
            return;
        }

        Product::whereKey($productId)->toBase()->update(['low_stock_alerted_at' => now()]);

        $settings = StoreSetting::current();
        if (! $settings->notify_low_stock) {
            return;
        }

        $recipients = User::inCurrentStore()
            ->whereIn('role', ['owner', 'manager', 'inventory_staff'])
            ->where('staff_status', 'active')
            ->get();

        foreach ($recipients as $user) {
            $user->notify(new StoreAlert(
                kind: 'low_stock',
                title: [$stock <= 0 ? 'Out of stock: :name' : 'Low stock: :name', ['name' => $product->name]],
                body: $stock <= 0
                    ? [':name (:sku) has run out across all branches.', ['name' => $product->name, 'sku' => $product->sku]]
                    : [':name (:sku) is down to :stock across all branches; it reorders at :reorder.', ['name' => $product->name, 'sku' => $product->sku, 'stock' => $stock, 'reorder' => $product->reorder_point]],
                url: route('admin.inventory.index'),
                email: $user->isOwner(),
            ));
        }
    }
}
