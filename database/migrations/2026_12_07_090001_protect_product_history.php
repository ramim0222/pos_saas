<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Products become soft-deletable, and the history tables stop cascading a
 * product delete into sales, purchase and stock records.
 */
return new class extends Migration
{
    private const HISTORY_TABLES = ['sale_items', 'purchase_order_items', 'stock_movements'];

    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->softDeletes();
        });

        foreach (self::HISTORY_TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropForeign(['product_id']);
                $table->foreign('product_id')->references('id')->on('products')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (self::HISTORY_TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropForeign(['product_id']);
                $table->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
            });
        }

        Schema::table('products', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }
};
