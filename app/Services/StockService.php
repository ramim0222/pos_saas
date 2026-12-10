<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductVariant;
use App\Models\StockCount;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Support\LowStock;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only code that changes stock. Every change:
 *  - runs in a transaction and locks the stock row it touches, so two
 *    sales, refunds or receipts can't both apply to a stale quantity (B22);
 *  - refuses to take a branch below zero instead of quietly moving less (B21);
 *  - writes a stock movement, so a cell's quantity always equals the sum of
 *    its movements (checked by `php artisan stock:check`).
 *
 * Average cost (weighted) only changes when stock is received with a cost.
 */
class StockService
{
    /**
     * Add (positive) or remove (negative) stock in one branch.
     *
     * @param  array{reason?: ?string, notes?: ?string, related_branch_id?: ?int, unit_cost?: ?float, user_id?: ?int, error_key?: string}  $meta
     */
    public static function change(int $productId, ?int $variantId, int $branchId, int $delta, string $type, array $meta = []): ?StockMovement
    {
        if ($delta === 0) {
            return null;
        }

        return DB::transaction(function () use ($productId, $variantId, $branchId, $delta, $type, $meta) {
            $level = self::lockCell($productId, $variantId, $branchId);

            // Only an offline sale may go below zero: the goods already left the shop.
            if ($level->quantity + $delta < 0 && empty($meta['allow_negative'])) {
                throw self::shortage($meta['error_key'] ?? 'quantity', $productId, $variantId, $branchId, $level->quantity);
            }

            $level->update(['quantity' => $level->quantity + $delta]);

            if ($delta < 0) {
                self::consumeBatches($productId, $variantId, $branchId, -$delta);
            }

            return self::record($level, $delta, $type, $meta);
        });
    }

    /**
     * Move stock between two branches of the store. Moves all of it or none.
     *
     * @return array{0: StockMovement, 1: StockMovement}
     */
    public static function transfer(int $productId, ?int $variantId, int $fromBranchId, int $toBranchId, int $quantity, array $meta = []): array
    {
        if ($fromBranchId === $toBranchId) {
            throw ValidationException::withMessages([$meta['error_key'] ?? 'to_branch_id' => __('Pick two different branches.')]);
        }

        return DB::transaction(function () use ($productId, $variantId, $fromBranchId, $toBranchId, $quantity, $meta) {
            // Lock in a fixed order so two opposite transfers can't deadlock.
            $levels = collect([$fromBranchId, $toBranchId])->sort()
                ->mapWithKeys(fn ($branchId) => [$branchId => self::lockCell($productId, $variantId, $branchId)]);
            $from = $levels[$fromBranchId];
            $to = $levels[$toBranchId];

            if ($from->quantity < $quantity) {
                throw self::shortage($meta['error_key'] ?? 'quantity', $productId, $variantId, $fromBranchId, $from->quantity);
            }

            $from->update(['quantity' => $from->quantity - $quantity]);
            $to->update(['quantity' => $to->quantity + $quantity]);

            // Batches travel with the stock, keeping their numbers and expiry dates.
            foreach (self::consumeBatches($productId, $variantId, $fromBranchId, $quantity) as $taken) {
                self::addBatch($productId, $variantId, $toBranchId, $taken['batch_number'], $taken['expiry_date'], $taken['quantity']);
            }

            return [
                self::record($from, -$quantity, 'transfer_out', ['related_branch_id' => $toBranchId] + $meta),
                self::record($to, $quantity, 'transfer_in', ['related_branch_id' => $fromBranchId] + $meta),
            ];
        });
    }

    /**
     * Receive stock bought at a known cost: updates the weighted average cost
     * across all branches, then adds the stock, optionally as a dated batch.
     */
    public static function receive(int $productId, ?int $variantId, int $branchId, int $quantity, float $unitCost, string $type, array $meta = [], ?array $batch = null): StockMovement
    {
        return DB::transaction(function () use ($productId, $variantId, $branchId, $quantity, $unitCost, $type, $meta, $batch) {
            $item = $variantId
                ? ProductVariant::whereKey($variantId)->lockForUpdate()->firstOrFail()
                : Product::withTrashed()->whereKey($productId)->lockForUpdate()->firstOrFail();

            $onHand = max(0, (int) StockLevel::where('product_id', $productId)->where('variant_key', $variantId ?? 0)->sum('quantity'));
            $current = $item->cost_price !== null ? (float) $item->cost_price : null;

            $average = ($current === null || $onHand === 0)
                ? $unitCost
                : (($onHand * $current) + ($quantity * $unitCost)) / ($onHand + $quantity);

            $item->update(['cost_price' => round($average, 4)]);

            $movement = self::change($productId, $variantId, $branchId, $quantity, $type, ['unit_cost' => $unitCost] + $meta);

            if ($batch && filled($batch['batch_number'] ?? null)) {
                self::addBatch($productId, $variantId, $branchId, $batch['batch_number'], $batch['expiry_date'] ?? null, $quantity, $batch['purchase_order_item_id'] ?? null);
            }

            return $movement;
        });
    }

    /**
     * Record a stock-take for one branch: each counted line becomes the new
     * quantity, and the difference is posted as a 'stock_count' movement.
     *
     * @param  array<int, array{product_id: int, variant_id: ?int, counted: int}>  $lines
     */
    public static function count(int $branchId, array $lines, ?string $notes = null): StockCount
    {
        return DB::transaction(function () use ($branchId, $lines, $notes) {
            $count = StockCount::create(['branch_id' => $branchId, 'user_id' => Auth::id(), 'notes' => $notes]);

            foreach ($lines as $line) {
                $variantId = $line['variant_id'] ?? null;
                $level = self::lockCell((int) $line['product_id'], $variantId, $branchId);
                $difference = (int) $line['counted'] - $level->quantity;

                $count->items()->create([
                    'product_id' => $line['product_id'],
                    'variant_id' => $variantId,
                    'expected' => $level->quantity,
                    'counted' => (int) $line['counted'],
                    'difference' => $difference,
                ]);

                self::change((int) $line['product_id'], $variantId, $branchId, $difference, 'stock_count', [
                    'reason' => 'stock_count',
                    'notes' => "Stock count #{$count->id}",
                ]);
            }

            return $count;
        });
    }

    /**
     * A product with variants keeps its stock per variant, so a variant is
     * required; and a variant must belong to the product it's used with (B36).
     */
    public static function requireMatchingVariant(int $productId, ?int $variantId, string $errorKey): void
    {
        if ($variantId) {
            if (! ProductVariant::where('product_id', $productId)->whereKey($variantId)->exists()) {
                throw ValidationException::withMessages([$errorKey => __('That variant belongs to a different product.')]);
            }

            return;
        }

        if (ProductVariant::where('product_id', $productId)->exists()) {
            throw ValidationException::withMessages([$errorKey => __('Pick a variant: this product keeps its stock per variant.')]);
        }
    }

    /** Current average cost for a product or one of its variants, or null if unknown. */
    public static function averageCost(Product $product, ?ProductVariant $variant = null): ?float
    {
        $cost = $variant?->cost_price ?? $product->cost_price;

        return $cost === null ? null : (float) $cost;
    }

    /** The stock row for one product/variant in one branch, created if missing and locked for this transaction. */
    private static function lockCell(int $productId, ?int $variantId, int $branchId): StockLevel
    {
        $query = fn () => StockLevel::query()
            ->where('product_id', $productId)
            ->where('variant_key', $variantId ?? 0)
            ->where('branch_id', $branchId);

        $level = $query()->lockForUpdate()->first();

        if (! $level) {
            // insertOrIgnore lets two first-time writers race safely on the unique key.
            StockLevel::query()->insertOrIgnore([
                'store_id' => Branch::withoutGlobalScopes()->whereKey($branchId)->value('store_id'),
                'product_id' => $productId,
                'variant_id' => $variantId,
                'branch_id' => $branchId,
                'quantity' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $level = $query()->lockForUpdate()->firstOrFail();
        }

        return $level;
    }

    private static function record(StockLevel $level, int $delta, string $type, array $meta): StockMovement
    {
        $unitCost = $meta['unit_cost'] ?? null;
        if ($unitCost === null) {
            $product = Product::withTrashed()->find($level->product_id);
            $unitCost = $product ? self::averageCost($product, $level->variant_id ? ProductVariant::find($level->variant_id) : null) : null;
        }

        $movement = new StockMovement([
            'product_id' => $level->product_id,
            'variant_id' => $level->variant_id,
            'branch_id' => $level->branch_id,
            'related_branch_id' => $meta['related_branch_id'] ?? null,
            'type' => $type,
            'quantity_delta' => $delta,
            'unit_cost' => $unitCost,
            'reason' => $meta['reason'] ?? $type,
            'notes' => $meta['notes'] ?? null,
            'user_id' => $meta['user_id'] ?? Auth::id(),
        ]);
        // store_id isn't mass-assignable; take it from the stock row (also right in seeders and jobs).
        $movement->forceFill(['store_id' => $level->store_id])->save();
        LowStock::watch($level->product_id, $level->store_id);

        return $movement;
    }

    /**
     * Take stock out of batches, earliest expiry first (undated batches last).
     * Stock that was never received as a batch simply leaves no batch trail.
     *
     * @return array<int, array{batch_number: string, expiry_date: ?string, quantity: int}>
     */
    private static function consumeBatches(int $productId, ?int $variantId, int $branchId, int $quantity): array
    {
        $batches = ProductBatch::query()
            ->where('product_id', $productId)
            ->where('branch_id', $branchId)
            ->when($variantId, fn ($q) => $q->where('variant_id', $variantId), fn ($q) => $q->whereNull('variant_id'))
            ->where('quantity', '>', 0)
            ->orderByRaw('expiry_date is null')
            ->orderBy('expiry_date')
            ->orderBy('id')
            ->get();

        $taken = [];
        foreach ($batches as $batch) {
            if ($quantity <= 0) {
                break;
            }
            $take = min($quantity, $batch->quantity);
            $batch->decrement('quantity', $take);
            $quantity -= $take;
            $taken[] = ['batch_number' => $batch->batch_number, 'expiry_date' => $batch->expiry_date?->toDateString(), 'quantity' => $take];
        }

        return $taken;
    }

    private static function addBatch(int $productId, ?int $variantId, int $branchId, string $number, ?string $expiry, int $quantity, ?int $poItemId = null): void
    {
        $batch = ProductBatch::query()
            ->where('product_id', $productId)
            ->where('branch_id', $branchId)
            ->where('batch_number', $number)
            ->when($variantId, fn ($q) => $q->where('variant_id', $variantId), fn ($q) => $q->whereNull('variant_id'))
            ->first();

        if ($batch) {
            $batch->increment('quantity', $quantity);

            return;
        }

        (new ProductBatch([
            'product_id' => $productId,
            'variant_id' => $variantId,
            'branch_id' => $branchId,
            'purchase_order_item_id' => $poItemId,
            'batch_number' => $number,
            'expiry_date' => $expiry,
            'quantity' => $quantity,
        ]))->forceFill(['store_id' => Branch::withoutGlobalScopes()->whereKey($branchId)->value('store_id')])->save();
    }

    private static function shortage(string $key, int $productId, ?int $variantId, int $branchId, int $available): ValidationException
    {
        $product = Product::withTrashed()->find($productId)?->name ?? 'This product';
        $variant = $variantId ? ProductVariant::find($variantId)?->name : null;
        $branch = Branch::withoutGlobalScopes()->find($branchId)?->name ?? __('this branch');
        $label = $variant ? "{$product} ({$variant})" : $product;

        return ValidationException::withMessages([
            $key => __('Only :count of :item in stock at :branch.', ['count' => $available, 'item' => $label, 'branch' => $branch]),
        ]);
    }
}
