<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\StockService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Demo stock, recorded through StockService like real stock, so every level
 * equals the sum of its movements (`php artisan stock:check` passes).
 */
class InventorySeeder extends Seeder
{
    public function run(): void
    {
        $branchNames = ['Gulshan', 'Uttara', 'Mirpur', 'Chattogram'];
        $branches = collect($branchNames)->mapWithKeys(fn ($name) => [
            $name => Branch::firstOrCreate(['name' => $name], ['is_active' => true]),
        ]);

        if (StockMovement::count() > 0) {
            return;
        }

        $user = User::first();
        $openedAt = Carbon::now()->subDays(30);

        foreach (ProductCatalogSeeder::OPENING_STOCK as $key => $perBranch) {
            $variant = ProductVariant::where('sku', $key)->first();
            $product = $variant?->product ?? Product::where('name', $key)->first();
            if (! $product) {
                continue;
            }

            foreach ($perBranch as $branchName => $qty) {
                $movement = StockService::change($product->id, $variant?->id, $branches[$branchName]->id, $qty, 'opening_stock', [
                    'reason' => 'opening_stock',
                    'notes' => 'Opening stock',
                    'user_id' => $user?->id,
                ]);
                $this->backdate($movement, $openedAt);
            }
        }

        $this->seedBatches($branches);
        $this->seedMovementHistory($branches, $user);
    }

    private function seedBatches($branches): void
    {
        $rice = Product::where('name', 'Chinigura Rice, 5kg')->first();
        $dal = Product::where('name', 'Lentils (Moshur Dal), 1kg')->first();
        $tea = Product::where('name', 'Ispahani Tea, 400g')->first();

        // Batch quantities stay within the stock seeded above for that branch.
        $batches = array_filter([
            $rice ? [$rice, 'Gulshan', 'RICE-2601', 12, -5] : null,
            $rice ? [$rice, 'Mirpur', 'RICE-2602', 18, 4] : null,
            $rice ? [$rice, 'Gulshan', 'RICE-2603', 30, 90] : null,
            $dal ? [$dal, 'Uttara', 'DAL-1140', 20, 6] : null,
            $dal ? [$dal, 'Chattogram', 'DAL-1141', 15, 60] : null,
            $tea ? [$tea, 'Gulshan', 'TEA-0087', 8, 10] : null,
        ]);

        foreach ($batches as [$product, $branch, $number, $qty, $days]) {
            ProductBatch::create([
                'product_id' => $product->id,
                'branch_id' => $branches[$branch]->id,
                'batch_number' => $number,
                'quantity' => $qty,
                'expiry_date' => Carbon::today()->addDays($days),
            ]);
        }
    }

    private function seedMovementHistory($branches, ?User $user): void
    {
        $events = [
            ['Chinigura Rice, 5kg', 'Gulshan', -3, 'damage', 'Torn bag found during shelf check', 6],
            ['Cooking Oil, 5L', 'Mirpur', 12, 'correction', 'Recount after supplier delivery', 5],
            ['Mineral Water, 1.5L', 'Uttara', -2, 'return', 'Customer return, damaged seal', 3],
            ['Detergent Powder, 1kg', 'Chattogram', 5, 'other', 'Manual stock top-up', 2],
        ];

        foreach ($events as [$name, $branch, $delta, $reason, $notes, $daysAgo]) {
            $product = Product::where('name', $name)->first();
            if (! $product) {
                continue;
            }
            $movement = StockService::change($product->id, null, $branches[$branch]->id, $delta, 'adjustment', [
                'reason' => $reason, 'notes' => $notes, 'user_id' => $user?->id,
            ]);
            $this->backdate($movement, Carbon::now()->subDays($daysAgo));
        }

        if ($rice = Product::where('name', 'Chinigura Rice, 5kg')->first()) {
            $moves = StockService::transfer($rice->id, null, $branches['Mirpur']->id, $branches['Gulshan']->id, 8, [
                'reason' => 'transfer', 'notes' => 'Balancing stock ahead of the weekend', 'user_id' => $user?->id,
            ]);
            foreach ($moves as $movement) {
                $this->backdate($movement, Carbon::now()->subDay());
            }
        }
    }

    private function backdate(?StockMovement $movement, Carbon $when): void
    {
        $movement?->forceFill(['created_at' => $when, 'updated_at' => $when])->saveQuietly();
    }
}
