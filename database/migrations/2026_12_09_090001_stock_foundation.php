<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2: stock_levels becomes the only record of stock, every change is a
 * movement, products carry a weighted average cost, and stores get batches on
 * receiving, stock counts, and their own brand and unit lists.
 */
return new class extends Migration
{
    private const DEFAULT_UNITS = ['pcs', 'kg', 'litre', 'box', 'pack'];

    public function up(): void
    {
        $this->mergeDuplicateStockRows();

        // A NULL variant_id slipped past the old unique key (B23); key on a
        // generated column that turns NULL into 0 instead.
        Schema::table('stock_levels', function (Blueprint $table) {
            $table->unsignedBigInteger('variant_key')->virtualAs('coalesce(variant_id, 0)');
        });
        Schema::table('stock_levels', function (Blueprint $table) {
            $table->unique(['product_id', 'variant_key', 'branch_id'], 'stock_levels_cell_unique');
        });
        Schema::table('stock_levels', function (Blueprint $table) {
            $table->dropUnique('stock_levels_unique_cell');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->decimal('cost_price', 12, 4)->nullable()->after('price');
            $table->dropColumn('branch_stocks');
        });
        Schema::table('product_variants', function (Blueprint $table) {
            $table->decimal('cost_price', 12, 4)->nullable()->after('price');
            $table->dropColumn('stock');
        });
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->decimal('unit_cost', 12, 4)->nullable()->after('quantity_delta');
        });
        // The cost of goods on each sale line, so profit doesn't depend on a guess (B28).
        Schema::table('sale_items', function (Blueprint $table) {
            $table->decimal('unit_cost', 12, 4)->nullable()->after('unit_price');
        });

        Schema::table('product_batches', function (Blueprint $table) {
            $table->foreignId('variant_id')->nullable()->after('product_id')->constrained('product_variants')->nullOnDelete();
            $table->foreignId('purchase_order_item_id')->nullable()->after('branch_id')->constrained('purchase_order_items')->nullOnDelete();
        });

        Schema::create('stock_counts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
        Schema::create('stock_count_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
            $table->foreignId('stock_count_id')->constrained('stock_counts')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->integer('expected');
            $table->integer('counted');
            $table->integer('difference');
            $table->timestamps();
        });

        foreach (['brands', 'units'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
                $table->string('name', 60);
                $table->timestamps();
                $table->unique(['store_id', 'name']);
            });
        }

        $this->fillBrandsAndUnits();
        $this->fillCostsFromPurchases();
        $this->fillSaleCosts();
        $this->reconcileMovements();
    }

    public function down(): void
    {
        Schema::dropIfExists('units');
        Schema::dropIfExists('brands');
        Schema::dropIfExists('stock_count_items');
        Schema::dropIfExists('stock_counts');

        Schema::table('product_batches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('purchase_order_item_id');
            $table->dropConstrainedForeignId('variant_id');
        });

        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropColumn('unit_cost');
        });

        // Reconciliation movements are kept: they are a true record of what happened.
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropColumn('unit_cost');
        });
        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropColumn('cost_price');
            $table->unsignedInteger('stock')->default(0)->after('price');
        });
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('cost_price');
            $table->json('branch_stocks')->nullable()->after('price');
        });

        Schema::table('stock_levels', function (Blueprint $table) {
            $table->unique(['product_id', 'variant_id', 'branch_id'], 'stock_levels_unique_cell');
        });
        Schema::table('stock_levels', function (Blueprint $table) {
            $table->dropUnique('stock_levels_cell_unique');
        });
        Schema::table('stock_levels', function (Blueprint $table) {
            $table->dropColumn('variant_key');
        });
    }

    /** Fold rows for the same product, variant and branch into one, adding their quantities. */
    private function mergeDuplicateStockRows(): void
    {
        $groups = DB::table('stock_levels')
            ->selectRaw('product_id, variant_id, branch_id, min(id) as keep_id, sum(quantity) as total, count(*) as n')
            ->groupBy('product_id', 'variant_id', 'branch_id')
            ->havingRaw('count(*) > 1')
            ->get();

        foreach ($groups as $group) {
            DB::table('stock_levels')->where('id', $group->keep_id)->update(['quantity' => $group->total]);
            DB::table('stock_levels')
                ->where('product_id', $group->product_id)
                ->where('branch_id', $group->branch_id)
                ->where(fn ($q) => $group->variant_id === null ? $q->whereNull('variant_id') : $q->where('variant_id', $group->variant_id))
                ->where('id', '!=', $group->keep_id)
                ->delete();
        }
    }

    private function fillBrandsAndUnits(): void
    {
        $now = now();

        foreach (DB::table('stores')->pluck('id') as $storeId) {
            $brands = DB::table('products')->where('store_id', $storeId)->whereNotNull('brand')->where('brand', '!=', '')->distinct()->pluck('brand');
            $units = DB::table('products')->where('store_id', $storeId)->whereNotNull('unit_type')->distinct()->pluck('unit_type')
                ->merge(self::DEFAULT_UNITS)->unique();

            DB::table('brands')->insertOrIgnore($brands->map(fn ($name) => ['store_id' => $storeId, 'name' => $name, 'created_at' => $now, 'updated_at' => $now])->values()->all());
            DB::table('units')->insertOrIgnore($units->map(fn ($name) => ['store_id' => $storeId, 'name' => $name, 'created_at' => $now, 'updated_at' => $now])->values()->all());
        }
    }

    /** Start each product's average cost from what was actually paid on received purchase orders. */
    private function fillCostsFromPurchases(): void
    {
        $rows = DB::table('purchase_order_items')
            ->selectRaw('product_id, variant_id, sum(unit_cost * received_quantity) as spent, sum(received_quantity) as qty')
            ->where('received_quantity', '>', 0)
            ->groupBy('product_id', 'variant_id')
            ->get();

        foreach ($rows as $row) {
            $average = round((float) $row->spent / (int) $row->qty, 4);

            if ($row->variant_id) {
                DB::table('product_variants')->where('id', $row->variant_id)->update(['cost_price' => $average]);
            } else {
                DB::table('products')->where('id', $row->product_id)->update(['cost_price' => $average]);
            }
        }
    }

    /**
     * Past sale lines had no cost. Use today's average cost as the best
     * estimate; new sales record their own cost.
     */
    private function fillSaleCosts(): void
    {
        DB::table('sale_items')->whereNull('unit_cost')->update([
            'unit_cost' => DB::raw('coalesce((select cost_price from product_variants where product_variants.id = sale_items.variant_id), (select cost_price from products where products.id = sale_items.product_id))'),
        ]);
    }

    /**
     * From now on stock must equal the sum of its movements. Where old data
     * disagrees (stock set directly by seeders or older code), record one
     * balancing movement so the history explains the current figure.
     */
    private function reconcileMovements(): void
    {
        $moved = DB::table('stock_movements')
            ->selectRaw('store_id, product_id, variant_id, branch_id, sum(quantity_delta) as total')
            ->groupBy('store_id', 'product_id', 'variant_id', 'branch_id')
            ->get()
            ->keyBy(fn ($r) => "{$r->product_id}:".($r->variant_id ?? 0).":{$r->branch_id}");

        $levels = DB::table('stock_levels')->get(['store_id', 'product_id', 'variant_id', 'branch_id', 'quantity'])
            ->keyBy(fn ($r) => "{$r->product_id}:".($r->variant_id ?? 0).":{$r->branch_id}");

        $now = now();
        $inserts = [];

        foreach ($levels->keys()->merge($moved->keys())->unique() as $key) {
            $level = $levels->get($key);
            $history = $moved->get($key);
            $difference = (int) ($level->quantity ?? 0) - (int) ($history->total ?? 0);

            if ($difference === 0) {
                continue;
            }

            $cell = $level ?? $history;

            if (! $level) {
                DB::table('stock_levels')->insert([
                    'store_id' => $cell->store_id, 'product_id' => $cell->product_id, 'variant_id' => $cell->variant_id,
                    'branch_id' => $cell->branch_id, 'quantity' => 0, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            $inserts[] = [
                'store_id' => $cell->store_id,
                'product_id' => $cell->product_id,
                'variant_id' => $cell->variant_id,
                'branch_id' => $cell->branch_id,
                'type' => 'reconciliation',
                'quantity_delta' => $difference,
                'reason' => 'reconciliation',
                'notes' => 'Balance brought forward when stock history checks began',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($inserts, 500) as $chunk) {
            DB::table('stock_movements')->insert($chunk);
        }
    }
};
