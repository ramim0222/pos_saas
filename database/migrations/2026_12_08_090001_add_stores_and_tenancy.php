<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1 tenancy: every business row belongs to a store.
 *
 * Existing data predates tenancy and cannot be told apart, so all of it moves
 * into one default store owned by the first owner account. Subscription,
 * billing and settings move from the user to the store (B10, B39).
 */
return new class extends Migration
{
    /** Tables whose rows belong to a store. */
    private const SCOPED = [
        'branches',
        'product_categories',
        'products',
        'product_variants',
        'product_batches',
        'stock_levels',
        'stock_movements',
        'suppliers',
        'purchase_orders',
        'purchase_order_items',
        'supplier_payments',
        'customer_groups',
        'customers',
        'loyalty_ledger_entries',
        'sales',
        'sale_items',
        'transfer_requests',
        'activity_logs',
        'subscriptions',
        'billing_payments',
        'manual_payment_submissions',
        'store_settings',
    ];

    /** Global unique keys that become unique per store: [table, column, old index]. */
    private const PER_STORE_UNIQUE = [
        ['products', 'sku', 'products_sku_unique'],
        ['products', 'barcode', 'products_barcode_unique'],
        ['product_variants', 'sku', 'product_variants_sku_unique'],
        ['product_categories', 'slug', 'product_categories_slug_unique'],
        ['purchase_orders', 'po_number', 'purchase_orders_po_number_unique'],
        ['sales', 'sale_number', 'sales_sale_number_unique'],
    ];

    /** Tables that move from user_id to store_id. */
    private const USER_OWNED = ['subscriptions', 'billing_payments', 'store_settings'];

    public function up(): void
    {
        Schema::create('stores', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('phone')->nullable();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('store_id')->nullable()->after('id')->constrained('stores')->restrictOnDelete();
        });

        // Add the column first without a constraint, fill it, then tighten it.
        foreach (self::SCOPED as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->unsignedBigInteger('store_id')->nullable()->after('id');
            });
        }

        $storeId = $this->moveExistingDataIntoDefaultStore();

        if ($storeId) {
            $this->keepOneRowPerStore('subscriptions', $storeId);
            $this->keepOneRowPerStore('store_settings', $storeId);
        }

        foreach (self::USER_OWNED as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId('user_id');
            });
        }

        foreach (self::SCOPED as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->unsignedBigInteger('store_id')->nullable(false)->change();
                $table->foreign('store_id')->references('id')->on('stores')->restrictOnDelete();
                $table->index('store_id', "{$name}_store_id_index");
            });
        }

        foreach (self::PER_STORE_UNIQUE as [$name, $column, $index]) {
            Schema::table($name, function (Blueprint $table) use ($name, $column, $index) {
                $table->dropUnique($index);
                $table->unique(['store_id', $column], "{$name}_store_{$column}_unique");
            });
        }

        Schema::table('subscriptions', fn (Blueprint $table) => $table->unique('store_id'));
        Schema::table('store_settings', fn (Blueprint $table) => $table->unique('store_id'));

        // Removing a staff member keeps their activity history.
        Schema::table('activity_logs', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
        });
        Schema::table('activity_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->change();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });

        // The store name now lives on the store.
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('store_name');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('store_name')->nullable()->after('name');
        });
        DB::table('users')->whereNotNull('store_id')->update([
            'store_name' => DB::raw('(select name from stores where stores.id = users.store_id)'),
        ]);

        Schema::table('activity_logs', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
        });
        DB::table('activity_logs')->whereNull('user_id')->delete();
        Schema::table('activity_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::table('subscriptions', fn (Blueprint $table) => $table->dropUnique(['store_id']));
        Schema::table('store_settings', fn (Blueprint $table) => $table->dropUnique(['store_id']));

        foreach (self::PER_STORE_UNIQUE as [$name, $column, $index]) {
            Schema::table($name, function (Blueprint $table) use ($name, $column, $index) {
                $table->dropUnique("{$name}_store_{$column}_unique");
                $table->unique($column, $index);
            });
        }

        foreach (self::USER_OWNED as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('user_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
            });
            DB::table($name)->update([
                'user_id' => DB::raw('(select owner_id from stores where stores.id = '.$name.'.store_id)'),
            ]);
        }

        foreach (self::SCOPED as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->dropForeign(['store_id']);
                $table->dropIndex("{$name}_store_id_index");
                $table->dropColumn('store_id');
            });
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('store_id');
        });

        Schema::dropIfExists('stores');
    }

    /**
     * Put every existing row and user into one store. Returns its ID, or null on an empty database.
     */
    private function moveExistingDataIntoDefaultStore(): ?int
    {
        $hasData = DB::table('users')->exists()
            || collect(self::SCOPED)->contains(fn ($name) => DB::table($name)->exists());

        if (! $hasData) {
            return null;
        }

        $owner = DB::table('users')->where('role', 'owner')->orderBy('id')->first()
            ?? DB::table('users')->where('role', '!=', 'platform_admin')->orderBy('id')->first();

        $settingsName = $owner
            ? DB::table('store_settings')->where('user_id', $owner->id)->value('store_name')
            : null;

        $storeId = DB::table('stores')->insertGetId([
            'name' => $settingsName ?: ($owner->store_name ?? null) ?: 'My store',
            'phone' => $owner->phone ?? null,
            'owner_id' => $owner->id ?? null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('users')->where('role', '!=', 'platform_admin')->update(['store_id' => $storeId]);

        foreach (self::SCOPED as $name) {
            DB::table($name)->whereNull('store_id')->update(['store_id' => $storeId]);
        }

        return $storeId;
    }

    /**
     * Subscriptions and settings were per user; a store has one. Keep the owner's row,
     * or the oldest one, and drop the rest.
     */
    private function keepOneRowPerStore(string $table, int $storeId): void
    {
        $ownerId = DB::table('stores')->where('id', $storeId)->value('owner_id');

        $keep = DB::table($table)->where('store_id', $storeId)->where('user_id', $ownerId)->orderBy('id')->value('id')
            ?? DB::table($table)->where('store_id', $storeId)->orderBy('id')->value('id');

        if ($keep) {
            DB::table($table)->where('store_id', $storeId)->where('id', '!=', $keep)->delete();
        }
    }
};
