<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bangla digits (০১২৩) on receipts printed in Bangla: a store setting, off
 * by default, since many shops and customers read Latin digits on bills.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_settings', function (Blueprint $table) {
            $table->boolean('receipt_bangla_digits')->default(false)->after('receipt_locale');
        });
    }

    public function down(): void
    {
        Schema::table('store_settings', function (Blueprint $table) {
            $table->dropColumn('receipt_bangla_digits');
        });
    }
};
