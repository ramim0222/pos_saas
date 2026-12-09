<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Phase 8 load test: every report, the dashboard and the sales list filter a
 * store's sales by date, and without this index each one read all of them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->index(['store_id', 'sold_at']);
        });
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->index(['store_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dropIndex(['store_id', 'sold_at']);
        });
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropIndex(['store_id', 'created_at']);
        });
    }
};
