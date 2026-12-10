<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The language receipts print in: a store setting, separate from each
 * person's own language, so every till prints the same receipt (Phase 12).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_settings', function (Blueprint $table) {
            $table->string('receipt_locale', 5)->default('en')->after('receipt_paper');
        });
    }

    public function down(): void
    {
        Schema::table('store_settings', function (Blueprint $table) {
            $table->dropColumn('receipt_locale');
        });
    }
};
