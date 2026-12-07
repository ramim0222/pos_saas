<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3: the sales engine. Shifts and cash movements for the drawer, partial
 * refunds and exchanges, customer dues (baki), held carts, loyalty settings,
 * idempotent checkout (client_ref) and a per-store sale number counter.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->unsignedInteger('sale_counter')->default(0);
        });

        Schema::table('store_settings', function (Blueprint $table) {
            $table->boolean('loyalty_enabled')->default(true);
            // One point for every this-much spent, and what a point is worth when redeemed.
            $table->decimal('loyalty_spend_per_point', 10, 2)->default(100);
            $table->decimal('loyalty_point_value', 10, 2)->default(1);
            $table->string('receipt_paper', 4)->default('80');
        });

        Schema::create('shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->decimal('opening_float', 12, 2)->default(0);
            // An explicit default stops MariaDB/MySQL adding ON UPDATE CURRENT_TIMESTAMP
            // to the first non-null timestamp, which would move the opening time on close.
            $table->timestamp('opened_at')->useCurrent();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('expected_cash', 12, 2)->nullable();
            $table->decimal('counted_cash', 12, 2)->nullable();
            $table->decimal('difference', 12, 2)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['store_id', 'user_id', 'closed_at']);
        });

        Schema::create('cash_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
            $table->foreignId('shift_id')->constrained('shifts')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 10); // in | out
            $table->decimal('amount', 12, 2);
            $table->string('reason');
            $table->timestamps();
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->foreignId('shift_id')->nullable()->after('cashier_id')->constrained('shifts')->nullOnDelete();
            // Set by the till for each checkout, so a double submit returns the first sale.
            $table->string('client_ref', 40)->nullable()->after('sale_number');
            $table->decimal('amount_tendered', 12, 2)->nullable()->after('total');
            $table->decimal('change_due', 12, 2)->default(0)->after('amount_tendered');
            $table->decimal('due_amount', 12, 2)->default(0)->after('change_due');
            $table->unsignedInteger('points_redeemed')->default(0)->after('due_amount');
            $table->decimal('points_value', 12, 2)->default(0)->after('points_redeemed');
            $table->unsignedInteger('points_earned')->default(0)->after('points_value');
            $table->decimal('refunded_total', 12, 2)->default(0)->after('points_earned');
            $table->string('notes')->nullable();
            $table->unique(['store_id', 'client_ref']);
        });

        Schema::table('sale_items', function (Blueprint $table) {
            $table->decimal('tax_rate', 5, 2)->default(0)->after('tax');
            $table->unsignedInteger('refunded_quantity')->default(0)->after('line_total');
            $table->decimal('refunded_amount', 12, 2)->default(0)->after('refunded_quantity');
        });

        Schema::create('sale_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
            $table->foreignId('sale_id')->constrained('sales')->restrictOnDelete();
            $table->foreignId('shift_id')->nullable()->constrained('shifts')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 10); // refund | void | exchange
            $table->string('reason');
            $table->decimal('amount', 12, 2);
            // How the money went back: [{method, amount}], e.g. cash out of the drawer.
            $table->json('payments');
            $table->unsignedInteger('points_returned')->default(0);
            $table->unsignedInteger('points_reversed')->default(0);
            $table->decimal('due_reduced', 12, 2)->default(0);
            $table->boolean('restocked')->default(true);
            $table->timestamps();
        });

        Schema::create('sale_refund_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
            $table->foreignId('sale_refund_id')->constrained('sale_refunds')->cascadeOnDelete();
            $table->foreignId('sale_item_id')->constrained('sale_items')->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->decimal('amount', 12, 2);
            $table->timestamps();
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->decimal('due_balance', 12, 2)->default(0)->after('loyalty_points');
        });

        Schema::create('customer_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('shift_id')->nullable()->constrained('shifts')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('method', 20);
            $table->string('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('held_carts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('label', 60)->nullable();
            $table->json('payload');
            $table->timestamps();
        });

        $this->fillExistingSales();
        $this->fillSaleCounters();
        $this->reconcileLoyalty();
    }

    public function down(): void
    {
        Schema::dropIfExists('held_carts');
        Schema::dropIfExists('customer_payments');
        Schema::table('customers', fn (Blueprint $table) => $table->dropColumn('due_balance'));
        Schema::dropIfExists('sale_refund_items');
        Schema::dropIfExists('sale_refunds');
        Schema::table('sale_items', fn (Blueprint $table) => $table->dropColumn(['tax_rate', 'refunded_quantity', 'refunded_amount']));
        Schema::table('sales', function (Blueprint $table) {
            $table->dropUnique(['store_id', 'client_ref']);
            $table->dropConstrainedForeignId('shift_id');
            $table->dropColumn([
                'client_ref', 'amount_tendered', 'change_due', 'due_amount', 'points_redeemed',
                'points_value', 'points_earned', 'refunded_total', 'notes',
            ]);
        });
        Schema::dropIfExists('cash_movements');
        Schema::dropIfExists('shifts');
        Schema::table('store_settings', fn (Blueprint $table) => $table->dropColumn([
            'loyalty_enabled', 'loyalty_spend_per_point', 'loyalty_point_value', 'receipt_paper',
        ]));
        Schema::table('stores', fn (Blueprint $table) => $table->dropColumn('sale_counter'));
        // Loyalty "balance brought forward" entries are kept: they record what the balance was.
    }

    /** Old refunds were always whole-sale; record them in the new columns. Derive each line's tax rate. */
    private function fillExistingSales(): void
    {
        DB::table('sales')->where('status', 'refunded')->update(['refunded_total' => DB::raw('total')]);

        DB::table('sale_items')
            ->whereIn('sale_id', DB::table('sales')->where('status', 'refunded')->select('id'))
            ->update(['refunded_quantity' => DB::raw('quantity'), 'refunded_amount' => DB::raw('line_total + tax')]);

        DB::table('sale_items')->where('line_total', '>', 0)
            ->update(['tax_rate' => DB::raw('round(tax / line_total * 100, 2)')]);
    }

    /** Continue each store's numbering after its highest existing INV- number. */
    private function fillSaleCounters(): void
    {
        $highest = [];
        DB::table('sales')->select('store_id', 'sale_number')->orderBy('id')->each(function ($sale) use (&$highest) {
            if (preg_match('/(\d+)\s*$/', (string) $sale->sale_number, $m)) {
                $highest[$sale->store_id] = max($highest[$sale->store_id] ?? 0, (int) $m[1]);
            }
        });

        foreach ($highest as $storeId => $number) {
            DB::table('stores')->where('id', $storeId)->update(['sale_counter' => $number]);
        }
    }

    /**
     * Points balances and ledgers could drift apart (B35). Where they differ,
     * add one ledger line so the ledger adds up to the balance customers see.
     */
    private function reconcileLoyalty(): void
    {
        $sums = DB::table('loyalty_ledger_entries')->select('customer_id', DB::raw('sum(points) as total'))
            ->groupBy('customer_id')->pluck('total', 'customer_id');
        $now = now();

        DB::table('customers')->select('id', 'store_id', 'loyalty_points')->orderBy('id')->each(function ($customer) use ($sums, $now) {
            $difference = (int) $customer->loyalty_points - (int) ($sums[$customer->id] ?? 0);
            if ($difference !== 0) {
                DB::table('loyalty_ledger_entries')->insert([
                    'store_id' => $customer->store_id,
                    'customer_id' => $customer->id,
                    'type' => 'adjusted',
                    'points' => $difference,
                    'reason' => 'Balance brought forward when points history checks began',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });
    }
};
