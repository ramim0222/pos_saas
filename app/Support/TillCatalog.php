<?php

namespace App\Support;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockLevel;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The products a till sells, with stock at its branch. The till keeps them on
 * the device (IndexedDB) and asks only for what changed since its last copy:
 * products, variants or images edited, stock moved at the branch, products
 * made inactive or deleted.
 *
 * Built with plain queries rather than models: 30,000 products hydrated as
 * models take seconds.
 */
class TillCatalog
{
    /** A device copy older than this is replaced whole, which also catches any change a delta could miss. */
    public const FULL_AFTER_HOURS = 24;

    /** The cursor handed back overlaps by this much, so a change committed late in a slow transaction is still picked up. */
    public const OVERLAP_SECONDS = 60;

    private const MAX_DELTA = 2000;

    /**
     * @return array{branch_id: int, full: bool, cursor: string, products: array<int, array>, removed: array<int, int>}
     */
    public function feed(int $branchId, ?CarbonInterface $since): array
    {
        $startedAt = now();
        $full = ! $since || $since->lt(now()->subHours(self::FULL_AFTER_HOURS)) || $since->gt(now());

        $ids = $full ? null : $this->changedSince($branchId, $since);

        // After a bulk change it's quicker to send everything than a huge id list.
        if ($ids !== null && count($ids) > self::MAX_DELTA) {
            [$full, $ids] = [true, null];
        }

        $products = $ids === [] ? [] : $this->rows($branchId, $ids);

        return [
            'branch_id' => $branchId,
            'full' => $full,
            'cursor' => $startedAt->copy()->subSeconds(self::OVERLAP_SECONDS)->toIso8601String(),
            'products' => $products,
            // Changed but no longer sellable: inactive, deleted, or gone.
            'removed' => $ids === null ? [] : array_values(array_diff($ids, array_column($products, 'id'))),
        ];
    }

    /** @return array<int, int> ids of products that changed in any way since $since */
    private function changedSince(int $branchId, CarbonInterface $since): array
    {
        $since = Carbon::instance($since);
        $storeProducts = Product::withTrashed()->toBase()->select('id');

        return collect()
            ->merge(Product::withTrashed()->toBase()->where('updated_at', '>=', $since)->pluck('id'))
            ->merge(ProductVariant::query()->toBase()->where('updated_at', '>=', $since)->pluck('product_id'))
            ->merge(DB::table('product_images')->whereIn('product_id', $storeProducts)->where('updated_at', '>=', $since)->pluck('product_id'))
            ->merge(StockLevel::query()->toBase()->where('branch_id', $branchId)->where('updated_at', '>=', $since)->pluck('product_id'))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  array<int, int>|null  $ids  null for every active product
     * @return array<int, array>
     */
    private function rows(int $branchId, ?array $ids): array
    {
        $products = Product::query()->toBase()
            ->where('status', 'active')
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
            ->orderBy('name')
            ->get(['id', 'name', 'sku', 'barcode', 'price', 'tax_class', 'category_id']);

        if ($products->isEmpty()) {
            return [];
        }

        $productIds = $ids === null ? null : $products->pluck('id')->all();
        $inSet = fn ($query, string $column) => $productIds === null ? $query : $query->whereIn($column, $productIds);

        $stock = $inSet(StockLevel::query()->toBase()->where('branch_id', $branchId), 'product_id')
            ->get(['product_id', 'variant_id', 'quantity'])
            ->mapWithKeys(fn ($l) => [$l->product_id.':'.($l->variant_id ?? 0) => (int) $l->quantity]);

        $variants = $inSet(ProductVariant::query()->toBase(), 'product_id')
            ->orderBy('id')
            ->get(['id', 'product_id', 'name', 'sku', 'price'])
            ->groupBy('product_id');

        // The first image of each product (lowest sort order, then id).
        $images = $inSet(DB::table('product_images')->whereIn('product_id', Product::query()->toBase()->select('id')), 'product_id')
            ->orderBy('sort_order')->orderBy('id')
            ->get(['product_id', 'path'])
            ->unique('product_id')
            ->mapWithKeys(fn ($i) => [$i->product_id => Storage::disk('public')->url($i->path)]);

        return $products->map(fn ($p) => [
            'id' => (int) $p->id,
            'name' => $p->name,
            'sku' => $p->sku,
            'barcode' => $p->barcode,
            'price' => (float) $p->price,
            'tax_class' => $p->tax_class,
            'category_id' => $p->category_id !== null ? (int) $p->category_id : null,
            'image' => $images[$p->id] ?? null,
            'stock' => $stock[$p->id.':0'] ?? 0,
            'variants' => ($variants[$p->id] ?? collect())->map(fn ($v) => [
                'id' => (int) $v->id,
                'name' => $v->name,
                'sku' => $v->sku,
                'price' => (float) ($v->price ?? $p->price),
                'stock' => $stock[$p->id.':'.$v->id] ?? 0,
            ])->values()->all(),
        ])->all();
    }
}
